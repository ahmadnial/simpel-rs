<?php

namespace Tests\Unit;

use App\Exceptions\DocumentConversionException;
use App\Services\WordDocumentNormalizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WordFixtures;
use Tests\TestCase;
use ZipArchive;

class WordDocumentNormalizerTest extends TestCase
{
    use WordFixtures;

    public function test_docx_is_accepted_without_conversion(): void
    {
        $upload = $this->validDocxUpload('hasil-google-docs.docx');

        try {
            $result = (new WordDocumentNormalizer)->normalize($upload);

            $this->assertSame($upload, $result['file']);
            $this->assertSame('hasil-google-docs.docx', $result['stored_name']);
            $this->assertNull($result['cleanup_dir']);
        } finally {
            @unlink($upload->getRealPath());
        }
    }

    public function test_legacy_doc_is_converted_and_stored_with_docx_extension(): void
    {
        $normalizer = new class extends WordDocumentNormalizer
        {
            protected function convertDocToDocx(string $sourcePath, string $outputDir, string $profileDir): bool
            {
                $zip = new ZipArchive;
                $zip->open($outputDir.'/source.docx', ZipArchive::CREATE | ZipArchive::OVERWRITE);
                $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
                $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p/></w:body></w:document>');
                $zip->close();

                return true;
            }
        };
        $upload = UploadedFile::fake()->createWithContent('surat-ms-word.doc', hex2bin('d0cf11e0a1b11ae1').'legacy-word-content');

        $result = $normalizer->normalize($upload);

        try {
            $this->assertSame('docx', $result['file']->getClientOriginalExtension());
            $this->assertSame('surat-ms-word.docx', $result['stored_name']);
            $this->assertFileExists($result['file']->getRealPath());
        } finally {
            $cleanupDir = $result['cleanup_dir'];
            $normalizer->cleanup($cleanupDir);
        }

        $this->assertDirectoryDoesNotExist($cleanupDir);
    }

    public function test_non_word_extension_is_rejected(): void
    {
        $upload = UploadedFile::fake()->create('surat.pdf', 12, 'application/pdf');

        try {
            (new WordDocumentNormalizer)->normalize($upload);
            $this->fail('PDF seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file_dokumen', $exception->errors());
        }
    }

    public function test_corrupt_docx_is_rejected_before_entering_workflow(): void
    {
        $upload = UploadedFile::fake()->createWithContent('rusak.docx', 'not-a-zip-document');

        $this->expectException(ValidationException::class);

        (new WordDocumentNormalizer)->normalize($upload);
    }

    public function test_uppercase_extension_and_generic_mime_are_accepted_for_valid_docx(): void
    {
        $upload = $this->validDocxUpload('NASKAH.DOCX');
        try {
            $result = (new WordDocumentNormalizer)->normalize($upload);
            $this->assertSame($upload, $result['file']);
        } finally {
            @unlink($upload->getRealPath());
        }
    }

    public function test_unavailable_converter_is_not_reported_as_corrupt_doc(): void
    {
        config(['documents.libreoffice_path' => '/missing/soffice']);
        $upload = UploadedFile::fake()->createWithContent('surat.doc', hex2bin('d0cf11e0a1b11ae1').'content');
        $this->expectException(DocumentConversionException::class);
        $this->expectExceptionMessage('LibreOffice belum tersedia');
        (new WordDocumentNormalizer)->normalize($upload);
    }

    public function test_renaming_a_pdf_to_doc_does_not_bypass_content_validation(): void
    {
        $upload = UploadedFile::fake()->createWithContent('surat.doc', '%PDF-1.4');
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('bukan format Word DOC biner');
        (new WordDocumentNormalizer)->normalize($upload);
    }

    public function test_empty_embeddings_directory_does_not_block_word_with_tables_and_images(): void
    {
        $upload = $this->wordUpload('<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Tabel</w:t></w:r></w:p></w:tc></w:tr></w:tbl>', parts: [
            'word/embeddings/' => '',
            'word/media/image1.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X6XQAAAAASUVORK5CYII='),
        ]);
        $this->assertSame($upload, (new WordDocumentNormalizer)->normalize($upload)['file']);
    }

    public function test_pasted_excel_object_with_a_standard_embedded_workbook_keeps_original_bytes(): void
    {
        $upload = $this->excelObjectUpload();
        $bytes = file_get_contents($upload->getRealPath());

        $result = (new WordDocumentNormalizer)->normalize($upload);

        $this->assertSame($upload, $result['file']);
        $this->assertNull($result['cleanup_dir']);
        $this->assertSame($bytes, file_get_contents($result['file']->getRealPath()));
    }

    public function test_word_chart_can_contain_a_workbook_declared_with_an_override(): void
    {
        $upload = $this->wordUpload(parts: [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/charts/chart1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawingml.chart+xml"/><Override PartName="/word/embeddings/oleObject1.xlsx" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"/></Types>',
            'word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdChart" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="charts/chart1.xml"/></Relationships>',
            'word/charts/chart1.xml' => '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><c:externalData r:id="rIdExcel"/></c:chartSpace>',
            'word/charts/_rels/chart1.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdExcel" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/package" Target="../embeddings/oleObject1.xlsx"/></Relationships>',
            'word/embeddings/oleObject1.xlsx' => $this->excelWorkbookBytes(),
        ]);

        $this->assertSame($upload, (new WordDocumentNormalizer)->normalize($upload)['file']);
    }

    public function test_unrecognized_embedded_attachment_is_still_rejected(): void
    {
        $upload = $this->wordUpload(parts: ['word/embeddings/oleObject1.bin' => 'binary object']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('tidak memiliki gambar isi yang dapat digunakan');
        (new WordDocumentNormalizer)->normalize($upload);
    }

    public function test_legacy_object_with_cached_image_is_flattened_on_a_copy(): void
    {
        $upload = $this->legacyObjectUpload();
        $sourceHash = hash_file('sha256', $upload->getRealPath());
        $normalizer = new WordDocumentNormalizer;
        $result = $normalizer->normalize($upload);
        try {
            $this->assertTrue($result['objects_flattened']);
            $this->assertNotSame($upload->getRealPath(), $result['file']->getRealPath());
            $this->assertSame($sourceHash, hash_file('sha256', $upload->getRealPath()));
            $zip = new ZipArchive;
            $zip->open($result['file']->getRealPath());
            try {
                $this->assertFalse($zip->locateName('word/embeddings/oleObject1.bin'));
                $this->assertNotFalse($zip->locateName('word/media/image1.png'));
                $document = $zip->getFromName('word/document.xml');
                $this->assertStringContainsString('<w:pict', $document);
                $this->assertStringContainsString('width:120pt;height:40pt', $document);
                $this->assertStringContainsString('rIdImage', $document);
                $this->assertStringNotContainsString('OLEObject', $document);
                $this->assertStringNotContainsString('rIdExcel', $zip->getFromName('word/_rels/document.xml.rels'));
            } finally {
                $zip->close();
            }
            $normalizer->assertProcessableDocx($result['file']->getRealPath());
        } finally {
            $normalizer->cleanup($result['cleanup_dir']);
        }
        $this->assertDirectoryDoesNotExist($result['cleanup_dir']);
    }

    public function test_shared_legacy_object_in_document_and_header_is_replaced_in_both_parts(): void
    {
        $upload = $this->legacyObjectUpload();
        $zip = new ZipArchive;
        $zip->open($upload->getRealPath());
        $document = $zip->getFromName('word/document.xml');
        $header = str_replace(['<w:document', '</w:document>', '<w:body>', '</w:body>'], ['<w:hdr', '</w:hdr>', '', ''], $document);
        $zip->addFromString('word/header1.xml', $header);
        $zip->addFromString('word/_rels/header1.xml.rels', $zip->getFromName('word/_rels/document.xml.rels'));
        $zip->close();

        $normalizer = new WordDocumentNormalizer;
        $result = $normalizer->normalize($upload);
        try {
            $zip = new ZipArchive;
            $zip->open($result['file']->getRealPath());
            try {
                $this->assertFalse($zip->locateName('word/embeddings/oleObject1.bin'));
                $this->assertStringContainsString('<w:pict', $zip->getFromName('word/document.xml'));
                $this->assertStringContainsString('<w:pict', $zip->getFromName('word/header1.xml'));
                $this->assertStringNotContainsString('rIdExcel', $zip->getFromName('word/_rels/header1.xml.rels'));
            } finally {
                $zip->close();
            }
        } finally {
            $normalizer->cleanup($result['cleanup_dir']);
        }
    }

    public function test_embedded_attachment_displayed_as_an_icon_is_not_flattened(): void
    {
        $this->expectException(ValidationException::class);
        (new WordDocumentNormalizer)->normalize($this->legacyObjectUpload(drawAspect: 'Icon'));
    }

    public function test_legacy_object_with_missing_preview_image_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new WordDocumentNormalizer)->normalize($this->legacyObjectUpload(withPreview: false));
    }

    public function test_renamed_non_workbook_attachment_is_rejected(): void
    {
        $upload = $this->excelObjectUpload('not an XLSX');
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('tidak dapat dibaca sebagai workbook XLSX');
        (new WordDocumentNormalizer)->normalize($upload);
    }

    #[DataProvider('unsupportedWorkbookParts')]
    public function test_excel_workbooks_with_unsupported_content_are_rejected(string $part, string $content): void
    {
        $upload = $this->excelObjectUpload($this->excelWorkbookBytes([$part => $content]));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Data Excel tertanam memuat macro, lampiran, kontrol aktif, atau koneksi data');
        (new WordDocumentNormalizer)->normalize($upload);
    }

    public static function unsupportedWorkbookParts(): array
    {
        return [
            'VBA macro' => ['xl/vbaProject.bin', 'macro payload'],
            'embedded attachment' => ['xl/embeddings/oleObject1.bin', 'binary object'],
            'external workbook' => ['xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/externalLink" Target="https://example.invalid/workbook.xlsx" TargetMode="External"/></Relationships>'],
        ];
    }

    public function test_embedded_workbook_decompression_limits_are_enforced(): void
    {
        $workbook = $this->excelWorkbookBytes(['xl/sharedStrings.xml' => str_repeat('x', 25 * 1024 * 1024 + 1)]);
        $upload = $this->excelObjectUpload($workbook);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('melebihi batas pemrosesan');
        (new WordDocumentNormalizer)->normalize($upload);
    }

    private function validDocxUpload(string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'valid_docx_');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p/></w:body></w:document>');
        $zip->close();

        return new UploadedFile(
            $path,
            $name,
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            null,
            true,
        );
    }
}
