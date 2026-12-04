<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Services\DocumentService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class OnlyOfficeController extends Controller
{
    protected DocumentService $documentService;

    public function __construct(DocumentService $documentService)
    {
        $this->documentService = $documentService;
    }

    public function editor(Request $request, Document $document)
    {
        Gate::authorize('view', $document);
        abort_unless(config('onlyoffice.enabled'), 503, 'Layanan Text Editor belum diaktifkan.');
        $jwtSecret = config('onlyoffice.jwt_secret');
        abort_unless($jwtSecret, 503, 'Text Editor belum aman digunakan. Administrator harus mengatur JWT secret terlebih dahulu.');

        $mode = $request->get('mode') === 'view' ? 'view' : 'edit';
        $user = auth()->user();
        if ($mode === 'edit') {
            [$version, $documentKey] = DB::transaction(function () use ($document) {
                $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
                Gate::authorize('update', $locked);
                $version = $locked->currentVersion()->firstOrFail();
                $sourceKey = $this->sourceKey($locked, $version);

                if (! $locked->onlyoffice_edit_key || $locked->onlyoffice_edit_finalized
                    || $locked->onlyoffice_edit_source !== $sourceKey) {
                    $this->saveEditingSession($locked, bin2hex(random_bytes(32)), $sourceKey, false);
                }

                return [$version, $locked->onlyoffice_edit_key];
            });
        } else {
            $version = $document->currentVersion()->firstOrFail();
            $documentKey = 'view-'.$this->sourceKey($document, $version);
        }

        // Signed URL: route 'download' & 'callback' TIDAK memakai middleware 'auth' (Document Server
        // memanggilnya server-to-server tanpa cookie sesi), jadi 'download' diamankan lewat signature
        // sementara ini, bukan lewat sesi login.
        $downloadUrl = URL::temporarySignedRoute(
            'onlyoffice.download',
            now()->addMinutes((int) config('onlyoffice.download_url_ttl_minutes')),
            ['document' => $document->id, 'version' => $version->id, 'source' => hash('sha256', $version->file_path)]
        );
        $onlyofficeConfig = [
            'documentType' => 'word',
            'document' => [
                'fileType' => 'docx',
                'key' => $documentKey,
                'title' => $document->judul.'.docx',
                'url' => $downloadUrl,
                'permissions' => [
                    'edit' => $mode === 'edit',
                    'download' => true,
                    'print' => true,
                ],
            ],
            'editorConfig' => [
                'mode' => $mode,
                'lang' => 'id',
                'user' => [
                    'id' => (string) $user->id,
                    'name' => $user->name,
                ],
                'customization' => [
                    'forcesave' => true,
                    'autosave' => true,
                    'goback' => [
                        'url' => route('dokumen.show', $document),
                    ],
                ],
            ],
        ];

        if ($mode === 'edit') {
            $onlyofficeConfig['editorConfig']['callbackUrl'] = URL::temporarySignedRoute(
                'onlyoffice.callback',
                now()->addMinutes((int) config('onlyoffice.callback_url_ttl_minutes')),
                ['document' => $document->id, 'editor_key' => $documentKey]
            );
        }

        $onlyofficeConfig['token'] = $this->signOnlyOfficeConfig($onlyofficeConfig, $jwtSecret);

        return view('onlyoffice.editor', compact('document', 'version', 'onlyofficeConfig'));
    }

    public function download(Request $request, Document $document, $versionId)
    {
        $version = $document->versions()->findOrFail($versionId);
        abort_if(
            $request->query('source') !== null && $request->query('source') !== hash('sha256', $version->file_path),
            409,
            'Berkas telah berubah. Buka kembali Text Editor dari detail dokumen.'
        );
        $path = $this->documentService->ensureDocxFileExists($document, $version);

        return response()->file($path, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'inline; filename="'.$version->file_name.'"',
        ]);
    }

    public function callback(Request $request, Document $document)
    {
        // Route ini tidak dilindungi sesi login (dipanggil server-to-server oleh OnlyOffice
        // Document Server). Route memakai signed URL per sesi editor, lalu request callback
        // diverifikasi lagi dengan JWT Document Server sebelum hasil suntingan diproses.
        $payload = $this->verifiedCallbackPayload($request);
        abort_unless($payload, 403, 'Invalid OnlyOffice JWT signature.');

        $status = $payload['status'];
        if (! in_array($status, [2, 6], true)) {
            return response()->json(['error' => 0]);
        }

        // Tolak penyimpanan setelah dokumen masuk alur verifikasi atau TTE.
        if ($document->isLocked()) {
            logger()->warning('OnlyOffice callback ditolak: dokumen terkunci.', [
                'document_id' => $document->id,
                'status' => $document->status,
            ]);

            return response()->json(['error' => 1, 'message' => 'Dokumen terkunci, tidak dapat disimpan.']);
        }

        $editorKey = $payload['key'];
        if ($editorKey !== $request->query('editor_key') || $editorKey !== $document->onlyoffice_edit_key) {
            return response()->json(['error' => 1, 'message' => 'Sesi Text Editor sudah tidak berlaku.']);
        }
        if ($document->onlyoffice_edit_finalized) {
            return response()->json(['error' => $status === 2 ? 0 : 1]);
        }

        $fileUrl = $payload['url'] ?? null;
        if (! is_string($fileUrl) || ! $this->isAllowedOnlyOfficeUrl($fileUrl)) {
            return response()->json(['error' => 1, 'message' => 'URL sumber OnlyOffice tidak diizinkan.']);
        }

        // Status 2 = final save, status 6 = force save.
        $tempPath = null;
        try {
            $response = Http::connectTimeout(5)
                ->timeout((int) config('onlyoffice.callback_timeout_seconds'))
                ->withOptions(['allow_redirects' => false])
                ->get($fileUrl);
            abort_unless($response->successful(), 502, 'Text Editor belum dapat mengirim hasil penyuntingan.');
            $body = $response->body();
            abort_unless(strlen($body) <= (int) config('onlyoffice.max_document_kilobytes') * 1024, 422, 'Berkas hasil penyuntingan melebihi batas ukuran.');
            abort_unless(str_starts_with($body, 'PK'), 422, 'Berkas hasil penyuntingan bukan DOCX yang valid.');

            $fileName = 'text_editor_'.Str::uuid().'.docx';
            Storage::disk('local')->makeDirectory('temp');
            $tempPath = Storage::disk('local')->path('temp/'.$fileName);
            abort_unless(file_put_contents($tempPath, $body) !== false, 500, 'Berkas hasil penyuntingan gagal disimpan sementara.');

            $file = new UploadedFile(
                $tempPath,
                $document->judul.'.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                null,
                true
            );

            return DB::transaction(function () use ($document, $file, $editorKey, $status, $body) {
                $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
                $current = $locked->currentVersion()->first();
                if ($locked->isLocked() || ! $this->matchesEditingSession($locked, $current, $editorKey)) {
                    return response()->json(['error' => 1, 'message' => 'Berkas telah berubah. Buka kembali Text Editor dari detail dokumen.']);
                }
                if ($locked->onlyoffice_edit_finalized) {
                    return response()->json(['error' => $status === 2 ? 0 : 1]);
                }

                $source = $this->documentService->ensureDocxFileExists($locked, $current);
                if (hash_file('sha256', $source) !== hash('sha256', $body)) {
                    $current = $this->documentService->simpanVersi(
                        $locked,
                        $file,
                        'Disunting melalui Text Editor',
                        $locked->pengusul_id,
                        fromOnlyOffice: true
                    );
                }

                // Keep the key for tabs joining after a force save, and retire it on final save.
                $this->saveEditingSession($locked, $editorKey, $this->sourceKey($locked, $current), $status === 2);

                return response()->json(['error' => 0]);
            });
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['error' => 1, 'message' => 'Hasil penyuntingan belum dapat disimpan.']);
        } finally {
            if ($tempPath && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function matchesEditingSession(Document $document, ?DocumentVersion $version, string $key): bool
    {
        return $version !== null
            && $document->onlyoffice_edit_key === $key
            && $document->onlyoffice_edit_source === $this->sourceKey($document, $version);
    }

    private function saveEditingSession(Document $document, string $key, string $source, bool $finalized): void
    {
        Document::withoutTimestamps(fn () => $document->forceFill([
            'onlyoffice_edit_key' => $key,
            'onlyoffice_edit_source' => $source,
            'onlyoffice_edit_finalized' => $finalized,
        ])->saveQuietly());
    }

    private function sourceKey(Document $document, DocumentVersion $version): string
    {
        return hash('sha256', implode('|', [
            $document->id,
            $document->status,
            $document->diajukan_at?->format('Y-m-d H:i:s.u'),
            $version->id,
            $version->file_path,
        ]));
    }

    /**
     * Verifikasi JWT yang dikirim OnlyOffice Document Server pada request callback.
     * OnlyOffice mengirim token via header Authorization: Bearer, atau field 'token' di body,
     * tergantung konfigurasi. Konfigurasi tanpa secret ditolak (fail closed).
     */
    private function verifiedCallbackPayload(Request $request): ?array
    {
        $secret = config('onlyoffice.jwt_secret');
        if (! $secret) {
            return null;
        }

        $token = $request->bearerToken() ?? $request->input('token');
        if (! is_string($token) || substr_count($token, '.') !== 2) {
            return null;
        }

        [$header, $body, $signature] = explode('.', $token);
        $expected = $this->base64UrlEncode(hash_hmac('sha256', "{$header}.{$body}", $secret, true));
        if (! hash_equals($expected, $signature)) {
            return null;
        }

        $headerData = json_decode($this->base64UrlDecode($header), true);
        $bodyData = json_decode($this->base64UrlDecode($body), true);
        if (($headerData['alg'] ?? null) !== 'HS256' || ! is_array($bodyData)
            || ($bodyData['operation'] ?? 'callback') !== 'callback'
            || (isset($bodyData['exp']) && (int) $bodyData['exp'] < now()->timestamp)) {
            return null;
        }

        $payload = $bodyData['payload'] ?? $bodyData;

        return is_array($payload) && is_string($payload['key'] ?? null) && is_int($payload['status'] ?? null)
            ? $payload
            : null;
    }

    private function isAllowedOnlyOfficeUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowedHosts = collect(config('onlyoffice.allowed_hosts', []))
            ->map(fn ($item) => strtolower(trim($item)))
            ->filter();

        return in_array($scheme, ['http', 'https'], true)
            && $host !== ''
            && $allowedHosts->contains($host);
    }

    /**
     * Tanda-tangani payload konfigurasi editor dengan HS256 supaya Document Server mempercayai
     * config yang dikirim front-end (wajib bila JWT diaktifkan di sisi OnlyOffice).
     */
    private function signOnlyOfficeConfig(array $payload, string $secret): string
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $this->base64UrlEncode(json_encode($payload));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', "{$header}.{$body}", $secret, true));

        return "{$header}.{$body}.{$signature}";
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }
}
