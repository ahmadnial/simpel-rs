<?php

namespace App\Services;

use App\Exceptions\DocumentConversionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class WordDocumentNormalizer
{
    private const SPREADSHEET_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const CONTENT_TYPES_NS = 'http://schemas.openxmlformats.org/package/2006/content-types';

    private const RELATIONSHIPS_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /**
     * Ubah format Word lama (.doc) menjadi DOCX agar seluruh pipeline internal
     * (preview, OnlyOffice, penyisipan QR, dan PDF final) memakai satu format.
     *
     * @return array{file: UploadedFile, stored_name: string, cleanup_dir: ?string, objects_flattened?: bool}
     */
    public function normalize(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['doc', 'docx'], true)) {
            throw ValidationException::withMessages([
                'file_dokumen' => 'Berkas harus berupa dokumen Microsoft Word berformat .doc atau .docx.',
            ]);
        }

        $header = file_get_contents($file->getRealPath(), false, null, 0, 8);
        $isCompound = $header === hex2bin('d0cf11e0a1b11ae1');
        if ($extension === 'docx' && $isCompound) {
            throw ValidationException::withMessages([
                'file_dokumen' => 'Berkas DOCX terenkripsi atau berisi format DOC lama. Buka di Word, hapus password jika ada, lalu simpan sebagai DOCX.',
            ]);
        }
        if ($extension === 'doc' && ! $isCompound) {
            throw ValidationException::withMessages([
                'file_dokumen' => 'Ekstensi berkas .doc, tetapi isinya bukan format Word DOC biner. Simpan ulang melalui Word sebagai .doc atau .docx; jangan hanya mengganti nama ekstensi.',
            ]);
        }

        if ($extension === 'docx') {
            $legacyObjects = $this->inspectDocx($file->getRealPath(), allowPreviewObjects: true);
            if ($legacyObjects !== []) {
                $tempDir = storage_path('app/private/word_import_'.bin2hex(random_bytes(8)));
                mkdir($tempDir, 0755, true);
                $normalizedPath = $tempDir.'/source.docx';
                try {
                    if (! copy($file->getRealPath(), $normalizedPath)) {
                        throw new \RuntimeException('Salinan dokumen tidak dapat dibuat.');
                    }
                    (new DocxOlePreviewNormalizer)->flatten($normalizedPath, $legacyObjects);
                    $this->assertProcessableDocx($normalizedPath);
                } catch (\Throwable $exception) {
                    $this->removeDirectory($tempDir);
                    throw $exception;
                }

                return [
                    'file' => new UploadedFile($normalizedPath, $file->getClientOriginalName(), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true),
                    'stored_name' => $file->getClientOriginalName(),
                    'cleanup_dir' => $tempDir,
                    'objects_flattened' => true,
                ];
            }

            return [
                'file' => $file,
                'stored_name' => $file->getClientOriginalName(),
                'cleanup_dir' => null,
            ];
        }

        $tempDir = storage_path('app/private/word_import_'.bin2hex(random_bytes(8)));
        $profileDir = $tempDir.'/profile';
        $outputDir = $tempDir.'/output';
        mkdir($profileDir, 0755, true);
        mkdir($outputDir, 0755, true);

        $sourcePath = $tempDir.'/source.doc';
        if (! copy($file->getRealPath(), $sourcePath)) {
            $this->removeDirectory($tempDir);
            throw ValidationException::withMessages([
                'file_dokumen' => 'Berkas .doc tidak dapat dibaca. Silakan unduh atau simpan ulang dokumen lalu coba lagi.',
            ]);
        }

        try {
            $converted = $this->convertDocToDocx($sourcePath, $outputDir, $profileDir);
        } catch (DocumentConversionException $exception) {
            $this->removeDirectory($tempDir);
            throw $exception;
        } catch (\Throwable $exception) {
            $this->removeDirectory($tempDir);
            report($exception);
            throw new DocumentConversionException('Layanan konversi DOC belum berhasil menyelesaikan proses. Coba lagi atau hubungi administrator.', $exception);
        }

        $convertedPath = $outputDir.'/source.docx';
        if (! $converted || ! is_file($convertedPath) || filesize($convertedPath) === 0) {
            $this->removeDirectory($tempDir);
            throw ValidationException::withMessages([
                'file_dokumen' => 'Berkas DOC belum dapat dikonversi. Penyebab belum dapat dipastikan. Coba buka dan simpan ulang di Word; hapus password jika ada.',
            ]);
        }

        try {
            $legacyObjects = $this->inspectDocx($convertedPath, allowPreviewObjects: true);
            if ($legacyObjects !== []) {
                (new DocxOlePreviewNormalizer)->flatten($convertedPath, $legacyObjects);
                $this->assertProcessableDocx($convertedPath);
            }
        } catch (ValidationException $exception) {
            $this->removeDirectory($tempDir);
            throw ValidationException::withMessages([
                'file_dokumen' => 'Hasil konversi DOC belum dapat diproses: '.implode(' ', $exception->errors()['file_dokumen'] ?? []),
            ]);
        } catch (\Throwable $exception) {
            $this->removeDirectory($tempDir);
            throw $exception;
        }

        $storedName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME).'.docx';

        return [
            'file' => new UploadedFile(
                $convertedPath,
                $storedName,
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                null,
                true,
            ),
            'stored_name' => $storedName,
            'cleanup_dir' => $tempDir,
            'objects_flattened' => $legacyObjects !== [],
        ];
    }

    public function cleanup(?string $directory): void
    {
        if ($directory !== null) {
            $this->removeDirectory($directory);
        }
    }

    public function assertProcessableDocx(string $path): void
    {
        $this->inspectDocx($path);
    }

    /** @return list<string> */
    private function inspectDocx(string $path, bool $allowPreviewObjects = false): array
    {
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::CHECKCONS);
        if ($opened !== true) {
            throw ValidationException::withMessages([
                'file_dokumen' => 'Isi berkas tidak dapat dibaca sebagai paket DOCX. Buka dan simpan ulang sebagai DOCX melalui Word atau Google Docs.',
            ]);
        }

        try {
            if ($zip->numFiles > 5000) {
                throw ValidationException::withMessages(['file_dokumen' => 'Dokumen memuat lebih dari 5.000 bagian internal. Sederhanakan dokumen sebelum mengunggah.']);
            }
            if ($zip->locateName('[Content_Types].xml') === false
                || $zip->locateName('word/document.xml') === false) {
                throw ValidationException::withMessages([
                    'file_dokumen' => 'Struktur berkas DOCX tidak valid atau tidak lengkap.',
                ]);
            }

            $totalUncompressed = 0;
            $totalParts = $zip->numFiles;
            $workbooks = [];
            $legacyObjects = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $name = $this->assertPackageEntry($stat, $totalUncompressed);
                $lowerName = strtolower($name);
                $unsupported = match (true) {
                    $lowerName === 'encryptedpackage' => 'Dokumen menggunakan enkripsi. Hapus password sebelum mengunggah.',
                    $lowerName === 'word/vbaproject.bin' => 'Dokumen memuat macro. Simpan sebagai DOCX tanpa macro sebelum mengunggah.',
                    default => null,
                };
                if ($unsupported !== null) {
                    throw ValidationException::withMessages(['file_dokumen' => $unsupported]);
                }
                if (! str_starts_with($lowerName, 'word/embeddings/')) {
                    continue;
                }
                // Some ZIP writers include a directory entry even after all objects are removed.
                if (str_ends_with($name, '/') && $stat['size'] === 0) {
                    continue;
                }
                if ($allowPreviewObjects && str_ends_with($lowerName, '.bin')) {
                    $legacyObjects[] = $name;

                    continue;
                }
                if (! str_ends_with($lowerName, '.xlsx')) {
                    throw ValidationException::withMessages([
                        'file_dokumen' => 'Dokumen memuat lampiran atau objek tertanam yang belum didukung ('.basename($name).'). Jika berasal dari Excel, salin ulang sebagai tabel Word, gambar, atau workbook Excel .xlsx tanpa macro.',
                    ]);
                }
                $workbooks[$index] = $name;
            }

            if ($workbooks !== []) {
                $types = $this->readPackageXml($zip, '[Content_Types].xml');
                foreach ($workbooks as $index => $name) {
                    if ($this->partContentType($types, $name) !== self::SPREADSHEET_CONTENT_TYPE) {
                        throw ValidationException::withMessages([
                            'file_dokumen' => 'Tipe objek Excel tertanam tidak sesuai dengan format XLSX. Simpan ulang tabel atau grafik menggunakan Excel tanpa macro.',
                        ]);
                    }
                    $this->assertEmbeddedWorkbook($zip->getFromIndex($index), $totalParts, $totalUncompressed);
                }
            }

            $documentXml = $zip->getFromName('word/document.xml');
            if (! is_string($documentXml) || $documentXml === '') {
                throw ValidationException::withMessages([
                    'file_dokumen' => 'Isi utama berkas DOCX tidak dapat dibaca.',
                ]);
            }

            $dom = new \DOMDocument;
            $previous = libxml_use_internal_errors(true);
            try {
                $validXml = $dom->loadXML($documentXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            if (! $validXml || $dom->doctype !== null || $dom->documentElement?->localName !== 'document'
                || ! in_array($dom->documentElement?->namespaceURI, ['http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main'], true)) {
                throw ValidationException::withMessages([
                    'file_dokumen' => 'Isi utama berkas DOCX tidak valid.',
                ]);
            }

            return $legacyObjects;
        } finally {
            $zip->close();
        }
    }

    private function assertPackageEntry(array|false $stat, int &$totalUncompressed): string
    {
        $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
        $size = (int) ($stat['size'] ?? 0);
        $totalUncompressed += $size;

        if ($name === ''
            || str_starts_with($name, '/')
            || preg_match('#(^|/)\.\.(/|$)#', $name)) {
            throw ValidationException::withMessages([
                'file_dokumen' => 'Struktur jalur internal DOCX tidak valid. Buka dan simpan ulang berkas melalui Word.',
            ]);
        }
        if ($size > 25 * 1024 * 1024 || $totalUncompressed > 100 * 1024 * 1024) {
            throw ValidationException::withMessages([
                'file_dokumen' => 'Isi DOCX setelah dibuka melebihi batas pemrosesan (25 MB per bagian atau 100 MB total). Kurangi ukuran gambar atau objek dalam dokumen.',
            ]);
        }
        if (($stat['encryption_method'] ?? 0) !== 0) {
            throw ValidationException::withMessages(['file_dokumen' => 'Paket DOCX menggunakan enkripsi. Hapus password sebelum mengunggah.']);
        }

        return $name;
    }

    private function assertEmbeddedWorkbook(string|false $bytes, int &$totalParts, int &$totalUncompressed): void
    {
        $invalidWorkbook = 'Data Excel tertanam tidak dapat dibaca sebagai workbook XLSX. Simpan ulang tabel atau grafik Excel lalu coba lagi.';
        $unsupportedWorkbook = 'Data Excel tertanam memuat macro, lampiran, kontrol aktif, atau koneksi data yang tidak didukung. Salin ulang sebagai tabel Word atau gambar, atau gunakan workbook XLSX tanpa fitur tersebut.';

        $temporary = tempnam(sys_get_temp_dir(), 'word_xlsx_');
        if ($temporary === false) {
            throw new \RuntimeException('Berkas sementara workbook Excel tidak dapat dibuat.');
        }

        $workbook = new ZipArchive;
        $opened = false;
        try {
            if ($bytes === false) {
                throw ValidationException::withMessages(['file_dokumen' => $invalidWorkbook]);
            }
            if (file_put_contents($temporary, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Berkas sementara workbook Excel tidak dapat disimpan.');
            }
            $opened = $workbook->open($temporary, ZipArchive::CHECKCONS) === true;
            if (! $opened) {
                throw ValidationException::withMessages(['file_dokumen' => $invalidWorkbook]);
            }

            // Embedded XLSX files are ZIP packages too. Account for decompressed
            // data and part counts across the entire uploaded document.
            $totalParts += $workbook->numFiles;
            if ($totalParts > 5000) {
                throw ValidationException::withMessages(['file_dokumen' => 'Dokumen memuat lebih dari 5.000 bagian internal. Sederhanakan dokumen sebelum mengunggah.']);
            }
            for ($index = 0; $index < $workbook->numFiles; $index++) {
                $stat = $workbook->statIndex($index);
                $name = strtolower($this->assertPackageEntry($stat, $totalUncompressed));
                if (str_ends_with($name, '/') && $stat['size'] === 0) {
                    continue;
                }
                // Normal worksheets may contain drawings, images and printer
                // settings. Reject nested packages and other binary payloads.
                if (preg_match('#(^|/)(embeddings|activex|macrosheets|intlmacrosheets|externallinks|querytables)(/|$)|(^|/)vba[^/]*$|^xl/connections\.xml$#', $name)
                    || (! preg_match('/\.(xml|rels|vml|png|jpe?g|gif|bmp|tiff?|emf|wmf|svg)$/', $name)
                        && ! preg_match('#^xl/printersettings/printersettings[0-9]+\.bin$#', $name))) {
                    throw ValidationException::withMessages(['file_dokumen' => $unsupportedWorkbook]);
                }
            }

            $types = $this->readPackageXml($workbook, '[Content_Types].xml');
            if ($types?->documentElement?->namespaceURI !== self::CONTENT_TYPES_NS
                || $types->documentElement->localName !== 'Types') {
                throw ValidationException::withMessages(['file_dokumen' => $invalidWorkbook]);
            }

            foreach ($types->documentElement->childNodes as $type) {
                if ($type instanceof \DOMElement
                    && preg_match('/macroenabled|macrosheet|vba|oleobject|activex|externallink|querytable|connections|embeddedpackage/i', $type->getAttribute('ContentType'))) {
                    throw ValidationException::withMessages(['file_dokumen' => $unsupportedWorkbook]);
                }
            }

            $main = $this->readPackageXml($workbook, 'xl/workbook.xml');
            if ($this->partContentType($types, 'xl/workbook.xml') !== 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'
                || $main?->documentElement?->localName !== 'workbook'
                || ! in_array($main->documentElement->namespaceURI, ['http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'http://purl.oclc.org/ooxml/spreadsheetml/main'], true)) {
                throw ValidationException::withMessages(['file_dokumen' => $invalidWorkbook]);
            }
            for ($index = 0; $index < $workbook->numFiles; $index++) {
                $name = $workbook->getNameIndex($index);
                if (! str_ends_with(strtolower($name), '.rels')) {
                    continue;
                }
                $relationships = $this->readPackageXml($workbook, $name);
                if ($relationships?->documentElement?->namespaceURI !== self::RELATIONSHIPS_NS
                    || $relationships->documentElement->localName !== 'Relationships') {
                    throw ValidationException::withMessages(['file_dokumen' => $invalidWorkbook]);
                }
                foreach ($relationships->getElementsByTagNameNS(self::RELATIONSHIPS_NS, 'Relationship') as $relationship) {
                    $kind = strtolower(basename($relationship->getAttribute('Type')));
                    if (in_array($kind, ['oleobject', 'package', 'control', 'activexcontrolbinary', 'vbaproject', 'externallink', 'externallinkpath', 'connections', 'querytable'], true)
                        || (strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0 && $kind !== 'hyperlink')) {
                        throw ValidationException::withMessages(['file_dokumen' => $unsupportedWorkbook]);
                    }
                }
            }
        } finally {
            if ($opened) {
                $workbook->close();
            }
            @unlink($temporary);
        }
    }

    private function readPackageXml(ZipArchive $zip, string $name): ?\DOMDocument
    {
        $xml = $zip->getFromName($name);
        if (! is_string($xml) || $xml === '') {
            return null;
        }

        $dom = new \DOMDocument;
        if (! $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $dom->doctype !== null) {
            return null;
        }

        return $dom;
    }

    private function partContentType(?\DOMDocument $types, string $name): ?string
    {
        if ($types?->documentElement?->namespaceURI !== self::CONTENT_TYPES_NS
            || $types->documentElement->localName !== 'Types') {
            return null;
        }
        foreach ($types->getElementsByTagNameNS(self::CONTENT_TYPES_NS, 'Override') as $type) {
            if (strcasecmp(rawurldecode($type->getAttribute('PartName')), '/'.$name) === 0) {
                return $type->getAttribute('ContentType');
            }
        }
        foreach ($types->getElementsByTagNameNS(self::CONTENT_TYPES_NS, 'Default') as $type) {
            if (strcasecmp($type->getAttribute('Extension'), pathinfo($name, PATHINFO_EXTENSION)) === 0) {
                return $type->getAttribute('ContentType');
            }
        }

        return null;
    }

    protected function convertDocToDocx(string $sourcePath, string $outputDir, string $profileDir): bool
    {
        $process = app(DocumentPdfService::class)->officeProcess($profileDir, [
            '--headless',
            '--convert-to',
            'docx',
            '--outdir',
            $outputDir,
            $sourcePath,
        ]);
        $process->run();

        return $process->isSuccessful();
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
