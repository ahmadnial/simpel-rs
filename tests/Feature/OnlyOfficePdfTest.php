<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Services\DocumentPdfService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\WordFixtures;
use Tests\TestCase;

class OnlyOfficePdfTest extends TestCase
{
    use WordFixtures;

    public function test_converter_fetches_exact_processed_copy_and_preview_reuses_export(): void
    {
        Storage::fake('local');
        config([
            'documents.renderer' => 'onlyoffice',
            'onlyoffice.url' => 'https://office.test',
            'onlyoffice.allowed_hosts' => ['office.test'],
            'onlyoffice.jwt_secret' => 'test-secret',
        ]);
        $file = $this->wordUpload('<w:p><w:r><w:t>Menimbang</w:t></w:r></w:p>');
        $name = hash_file('sha256', $file->getRealPath());
        $relative = 'temp_processed/'.$name.'.docx';
        Storage::disk('local')->put($relative, file_get_contents($file->getRealPath()));
        $source = Storage::disk('local')->path($relative);
        Http::fake([
            'office.test/converter' => Http::response(['endConvert' => true, 'fileUrl' => 'https://office.test/export.pdf']),
            'office.test/export.pdf' => Http::response('%PDF-test'),
        ]);
        $renderer = app(DocumentPdfService::class);
        $path = $renderer->render($source, new Document, new DocumentVersion);
        $this->assertSame('%PDF-test', file_get_contents($path));
        $this->assertSame($path, $renderer->render($source, new Document, new DocumentVersion));
        Http::assertSentCount(2);
        $payload = Http::recorded()->first()[0]->data();
        $download = $this->get($payload['url'])->assertOk();
        $this->assertSame(hash_file('sha256', $source), hash_file('sha256', $download->baseResponse->getFile()->getPathname()));
        $this->get(strtok($payload['url'], '?'))->assertForbidden();
    }
}
