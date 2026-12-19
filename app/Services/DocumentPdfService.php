<?php

namespace App\Services;

use App\Exceptions\DocumentConversionException;
use App\Models\Document;
use App\Models\DocumentVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class DocumentPdfService
{
    use \App\Support\OnlyOfficeRequests;

    public function render(string $docxPath, Document $document, DocumentVersion $version): string
    {
        $key = hash('sha256', 'pdf-qr-v2|'.hash_file('sha256', $docxPath).'|'.config('documents.renderer').'|'.config('documents.render_revision'));
        $directory = Storage::disk('local')->path('pdf_cache');
        if (! is_dir($directory) && ! File::makeDirectory($directory, 0755, true, true) && ! is_dir($directory)) {
            throw new DocumentConversionException('Direktori cache PDF tidak dapat dibuat. Hubungi administrator.');
        }
        $pdfPath = $directory.'/office_'.$key.'.pdf';
        if (is_file($pdfPath) && filesize($pdfPath) > 0) {
            return $pdfPath;
        }

        // Concurrent viewers share one conversion. Partial output is never served.
        $lock = Cache::lock('document-pdf:'.$key, 2 * (int) config('documents.conversion_timeout') + 15);
        if (! $lock->get()) {
            $exception = new DocumentConversionException('PDF sedang diproses. Tunggu sebentar lalu muat ulang pratinjau.');
            $exception->setHeaders(['Retry-After' => '2', 'X-Preview-State' => 'processing']);
            throw $exception;
        }
        $temporary = $pdfPath.'.'.bin2hex(random_bytes(8)).'.tmp';
        try {
            if (is_file($pdfPath) && filesize($pdfPath) > 0) {
                return $pdfPath;
            }
            $this->convert($docxPath, $temporary);
            if (! is_file($temporary) || file_get_contents($temporary, false, null, 0, 5) !== '%PDF-') {
                throw new DocumentConversionException('Layanan konversi tidak menghasilkan PDF yang valid. Coba lagi atau hubungi administrator.');
            }
            app(DocumentQrOverlay::class)->apply($docxPath, $temporary);
            if (! rename($temporary, $pdfPath)) {
                throw new DocumentConversionException('PDF belum dapat disimpan. Hubungi administrator.');
            }

            return $pdfPath;
        } catch (DocumentConversionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            throw new DocumentConversionException(previous: $exception);
        } finally {
            File::delete($temporary);
            $lock->release();
        }
    }

    /** Read our bounded ASCII metadata, including on a cached or copied PDF. */
    public function warnings(string $pdf): array
    {
        $stream = fopen($pdf, 'rb');
        if ($stream === false) {
            return [];
        }
        try {
            $buffer = '';
            while (! feof($stream)) {
                $buffer = substr($buffer, -1024).fread($stream, 65536);
                if (! preg_match('#/SimpelQrWarnings\s*\(([A-Za-z0-9+/=]{0,1024})\)#', $buffer, $match)) {
                    continue;
                }
                $pages = json_decode(base64_decode($match[1], true) ?: '', true);
                if (! is_array($pages) || ! $pages || count($pages) > 30) {
                    return [];
                }
                foreach ($pages as $page) {
                    if (! is_int($page) || $page < 1) {
                        return [];
                    }
                }

                return ['QR pada halaman '.implode(', ', $pages).' berisiko bertumpang tindih dengan isi dokumen. Periksa seluruh PDF sebelum mengajukan; sesuaikan ruang QR pada template bila diperlukan.'];
            }
        } finally {
            fclose($stream);
        }

        return [];
    }

    protected function convert(string $source, string $destination): void
    {
        if (config('documents.renderer') === 'onlyoffice') {
            $secret = config('onlyoffice.jwt_secret');
            if (! $secret) {
                throw new DocumentConversionException('JWT untuk ekspor PDF OnlyOffice belum dikonfigurasi.');
            }
            $payload = [
                'async' => false,
                'filetype' => 'docx',
                'outputtype' => 'pdf',
                'key' => hash('sha256', 'pdf|'.config('documents.render_revision').'|'.hash_file('sha256', $source)),
                'url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                    'onlyoffice.conversion-source', now()->addMinutes(5), ['key' => pathinfo($source, PATHINFO_FILENAME)]
                ),
            ];
            $http = Http::withoutRedirecting()->acceptJson()->connectTimeout(5)->timeout((int) config('documents.conversion_timeout'));
            $response = $http->post(rtrim(config('onlyoffice.url'), '/').'/converter', $payload + [
                'token' => $this->signOnlyOfficeConfig($payload, $secret),
            ]);
            $url = $response->json('fileUrl');
            if (! $response->successful() || $response->json('endConvert') !== true || ! is_string($url) || ! $this->isAllowedOnlyOfficeUrl($url)) {
                throw new DocumentConversionException('OnlyOffice belum menghasilkan PDF. Periksa layanan konversi dan aksesnya ke berkas pratinjau.');
            }
            $result = $http->get($url);
            if (! $result->successful()) {
                throw new DocumentConversionException('PDF hasil ekspor OnlyOffice belum dapat diunduh.');
            }
            File::put($destination, $result->body());

            return;
        }
        if (config('documents.renderer') === 'gotenberg') {
            $response = Http::connectTimeout(5)->timeout((int) config('documents.conversion_timeout'))
                ->attach('files', file_get_contents($source), basename($source))
                ->post(rtrim(config('documents.gotenberg_url'), '/').'/forms/libreoffice/convert');
            if (! $response->successful()) {
                logger()->warning('Office PDF conversion failed.', ['renderer' => 'gotenberg', 'status' => $response->status()]);
                throw new DocumentConversionException('Layanan konversi gagal memproses dokumen. Penyebab belum dapat dipastikan; coba lagi atau hubungi administrator.');
            }
            File::put($destination, $response->body());

            return;
        }
        if (config('documents.renderer') !== 'libreoffice') {
            throw new DocumentConversionException('Konfigurasi layanan konversi belum benar. Hubungi administrator.');
        }

        $directory = dirname($destination).'/work_'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($directory);
        try {
            $process = $this->officeProcess($directory.'/profile', [
                '--headless', '--convert-to', 'pdf:writer_pdf_Export', '--outdir', $directory, $source,
            ]);
            $process->run();
            $output = $directory.'/'.pathinfo($source, PATHINFO_FILENAME).'.pdf';
            // Windows STATUS_STACK_BUFFER_OVERRUN (0xC0000409). Start a fresh
            // profile in safe mode and discard any PDF left by the crashed process.
            if (PHP_OS_FAMILY === 'Windows' && in_array($process->getExitCode(), [-1073740791, 3221226505], true)) {
                logger()->warning('LibreOffice crashed during PDF export; retrying in safe mode.');
                File::delete($output);
                $process = $this->officeProcess($directory.'/recovery-profile', [
                    '--safe-mode', '--headless', '--convert-to', 'pdf:writer_pdf_Export', '--outdir', $directory, $source,
                ]);
                $process->run();
            }
            if (! $process->isSuccessful() || ! is_file($output)) {
                logger()->warning('Office PDF conversion failed.', ['renderer' => 'libreoffice', 'exit_code' => $process->getExitCode()]);
                throw new DocumentConversionException('Konversi dokumen belum berhasil. Penyebab belum dapat dipastikan; coba simpan ulang melalui Word atau hubungi administrator.');
            }
            File::copy($output, $destination);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function officeProcess(string $profile, array $arguments): Process
    {
        $process = new Process([$this->libreOfficeBinary(), self::profileArgument($profile), ...$arguments]);
        if (PHP_OS_FAMILY === 'Windows') {
            // Artisan's development server may omit TEMP and TMP from its
            // child environment. LibreOffice needs a writable temp directory
            // even when an isolated user profile has been supplied.
            $temporaryDirectory = dirname($profile);
            File::ensureDirectoryExists($temporaryDirectory);
            $process->setEnv([
                'SAL_DISABLESKIA' => '1',
                'MAX_CONCURRENCY' => '1',
                'TEMP' => $temporaryDirectory,
                'TMP' => $temporaryDirectory,
            ]);
        }
        $process->setTimeout((int) config('documents.conversion_timeout'));

        return $process;
    }

    public static function profileArgument(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $segments = array_map('rawurlencode', explode('/', $path));
        if (preg_match('/^[A-Za-z]:\//', $path)) {
            $segments[0] = '/'.substr($path, 0, 2);
        } elseif (str_starts_with($path, '//')) {
            $segments = array_slice($segments, 2);
        }

        return '-env:UserInstallation=file://'.implode('/', $segments);
    }

    public function libreOfficeBinary(): string
    {
        $configured = config('documents.libreoffice_path');
        $candidates = $configured ? [$configured] : ['/Applications/LibreOffice.app/Contents/MacOS/soffice', '/usr/bin/soffice', '/usr/bin/libreoffice'];
        if (! $configured && PHP_OS_FAMILY === 'Windows') {
            $candidates = [getenv('ProgramFiles').'/LibreOffice/program/soffice.com'];
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        throw new DocumentConversionException('Layanan LibreOffice belum tersedia. Administrator perlu mengatur layanan konversi; berkas Anda belum dinyatakan rusak.');
    }

    public function persistOfficial(Document $document, DocumentVersion $version, string $renderedPdfPath, string $token): array
    {
        abort_unless(is_file($renderedPdfPath) && filesize($renderedPdfPath) > 0, 500, 'PDF final tidak tersedia.');
        $relativePath = "documents/{$document->id}/signed/{$token}.pdf";
        Storage::disk('local')->put($relativePath, file_get_contents($renderedPdfPath));
        $officialPath = Storage::disk('local')->path($relativePath);

        return ['path' => $relativePath, 'hash' => hash_file('sha256', $officialPath), 'size' => filesize($officialPath)];
    }
}
