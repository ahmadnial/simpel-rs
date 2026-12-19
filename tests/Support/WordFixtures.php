<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

trait WordFixtures
{
    private function storeWordFixture(string $relativePath): void
    {
        Storage::disk('local')->put(
            $relativePath,
            file_get_contents($this->wordUpload()->getRealPath())
        );
    }

    private function wordUpload(string $body = '<w:p><w:r><w:t>Naskah</w:t></w:r></w:p>', string $name = 'naskah.docx', array $parts = []): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'simpel_word_');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'<w:sectPr><w:pgSz w:w="18720" w:h="12240" w:orient="landscape"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720"/></w:sectPr></w:body></w:document>');
        foreach ($parts as $part => $xml) {
            $zip->addFromString($part, $xml);
        }
        $zip->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, 'application/octet-stream', null, true);
    }

    private function excelWorkbookBytes(array $parts = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'simpel_xlsx_');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $defaults = [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Contoh tabel</t></is></c><c r="B1"><v>123</v></c></row></sheetData></worksheet>',
        ];
        foreach (array_replace($defaults, $parts) as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        try {
            return file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function excelObjectUpload(?string $workbook = null): UploadedFile
    {
        $body = '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Tabel Word</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            .'<w:p><w:r><w:object xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><v:shape id="_x0000_i1025" style="width:120pt;height:40pt" o:ole=""><v:imagedata r:id="rIdImage"/></v:shape><o:OLEObject Type="Embed" ProgID="Excel.Sheet.12" ShapeID="_x0000_i1025" DrawAspect="Content" r:id="rIdExcel"/></w:object></w:r></w:p>';

        return $this->wordUpload($body, parts: [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Default Extension="xlsx" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            'word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdImage" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/><Relationship Id="rIdExcel" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/package" Target="embeddings/Microsoft_Excel_Worksheet.xlsx"/></Relationships>',
            'word/media/image1.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X6XQAAAAASUVORK5CYII='),
            'word/embeddings/Microsoft_Excel_Worksheet.xlsx' => $workbook ?? $this->excelWorkbookBytes(),
        ]);
    }

    private function legacyObjectUpload(string $drawAspect = 'Content', bool $withPreview = true): UploadedFile
    {
        $upload = $this->excelObjectUpload();
        $zip = new ZipArchive;
        $zip->open($upload->getRealPath());
        $document = str_replace(['Excel.Sheet.12', 'DrawAspect="Content"'], ['Unknown', 'DrawAspect="'.$drawAspect.'"'], $zip->getFromName('word/document.xml'));
        $relationships = str_replace(
            ['relationships/package', 'Microsoft_Excel_Worksheet.xlsx'],
            ['relationships/oleObject', 'oleObject1.bin'],
            $zip->getFromName('word/_rels/document.xml.rels'),
        );
        $types = str_replace(
            ['Extension="xlsx"', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            ['Extension="bin"', 'application/vnd.openxmlformats-officedocument.oleObject'],
            $zip->getFromName('[Content_Types].xml'),
        );
        $zip->addFromString('word/document.xml', $document);
        $zip->addFromString('word/_rels/document.xml.rels', $relationships);
        $zip->addFromString('[Content_Types].xml', $types);
        $zip->addFromString('word/embeddings/oleObject1.bin', hex2bin('d0cf11e0a1b11ae1').'legacy drawing');
        $zip->deleteName('word/embeddings/Microsoft_Excel_Worksheet.xlsx');
        if (! $withPreview) {
            $zip->deleteName('word/media/image1.png');
        }
        $zip->close();

        return $upload;
    }
}
