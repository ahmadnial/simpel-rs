<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVerification;
use App\Models\DocumentVersion;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class OnlyOfficeTextEditorTest extends TestCase
{
    use RefreshDatabase;

    private string $jwtSecret = 'onlyoffice-test-secret-with-at-least-32-bytes';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'onlyoffice.enabled' => true,
            'onlyoffice.url' => 'https://office.example.test',
            'onlyoffice.jwt_secret' => $this->jwtSecret,
            'onlyoffice.allowed_hosts' => ['office.example.test'],
            'onlyoffice.download_url_ttl_minutes' => 60,
            'onlyoffice.callback_url_ttl_minutes' => 1440,
            'onlyoffice.callback_timeout_seconds' => 30,
            'onlyoffice.max_document_kilobytes' => 10240,
        ]);
    }

    public function test_proposer_can_open_editor_from_document_actions(): void
    {
        [$user, $document] = $this->fixture();
        Role::findOrCreate('asesor_internal', 'web');

        $this->actingAs($user)->get(route('dokumen.show', $document))
            ->assertOk()
            ->assertSee('Edit naskah')
            ->assertSee(route('onlyoffice.editor', $document))
            ->assertDontSee('Text Editor belum aktif.');
        $response = $this->get(route('onlyoffice.editor', $document));

        $response->assertOk()
            ->assertSee('Text Editor')
            ->assertDontSee('Edit Web (OnlyOffice)');
    }

    public function test_internal_archive_editor_remains_editable_without_submission_instruction(): void
    {
        [$user, $document] = $this->fixture();
        $document->update(['status' => Document::STATUS_ARSIP_INTERNAL]);

        $this->actingAs($user)->get(route('onlyoffice.editor', $document))
            ->assertOk()
            ->assertSee('kembali ke detail arsip')
            ->assertDontSee('sebelum mengajukan dokumen');
    }

    public function test_edit_action_stays_visible_when_the_editor_is_disabled(): void
    {
        [$user, $document] = $this->fixture();
        config(['onlyoffice.enabled' => false]);
        Role::findOrCreate('asesor_internal', 'web');

        $this->actingAs($user)->get(route('dokumen.show', $document))
            ->assertOk()
            ->assertSee('Edit naskah')
            ->assertSee('class="btn btn-secondary btn-sm" disabled', false)
            ->assertDontSee('Text Editor belum aktif.')
            ->assertDontSee(route('onlyoffice.editor', $document));
    }

    public function test_signed_jwt_callback_replaces_unsubmitted_draft_file(): void
    {
        [$user, $document] = $this->fixture();
        $config = $this->editorConfig($user, $document);
        $statusUrl = route('onlyoffice.save-status', [$document, $config['document']['key']]);
        $this->getJson($statusUrl)->assertOk()->assertExactJson(['receipt' => null]);
        $editedBytes = $this->validDocxBytes('Isi hasil penyuntingan');
        Http::fake([
            'https://office.example.test/*' => Http::response($editedBytes, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ]),
        ]);
        $this->postEditorCallback($config, 2)->assertOk()->assertExactJson(['error' => 0]);
        $this->assertNotEmpty($this->getJson($statusUrl)->assertOk()->json('receipt'));

        $this->assertSame(1, $document->versions()->count());
        $latest = $document->currentVersion()->firstOrFail();
        $this->assertSame(1, $latest->versi);
        $this->assertSame('Disunting melalui Text Editor', $latest->catatan);
        $this->assertTrue(Storage::disk('local')->exists($latest->file_path));
        $this->assertSame([], Storage::disk('local')->allFiles('temp'));
    }

    public function test_callback_without_signed_url_is_rejected(): void
    {
        [, $document] = $this->fixture();

        $this->postJson(route('onlyoffice.callback', $document), [
            'status' => 2,
            'url' => 'https://office.example.test/cache/edited.docx',
            'token' => $this->jwt(['status' => 2]),
        ])->assertForbidden();

        $this->assertSame(1, $document->versions()->count());
    }

    public function test_force_saves_replace_draft_content_without_increasing_version(): void
    {
        [$user, $document] = $this->fixture();
        $firstBytes = $this->validDocxBytes('Perubahan pertama');
        $secondBytes = $this->validDocxBytes('Perubahan kedua');
        Http::fake([
            'https://office.example.test/*' => Http::sequence()
                ->push($firstBytes)
                ->push($secondBytes)
                ->push($secondBytes),
        ]);
        $config = $this->editorConfig($user, $document);
        $this->postEditorCallback($config, 6)->assertOk()->assertJsonPath('error', 0);

        $secondTab = $this->editorConfig($user, $document);
        $this->assertSame($config['document']['key'], $secondTab['document']['key']);
        $this->get($secondTab['document']['url'])->assertOk();

        $this->postEditorCallback($secondTab, 6, inHeader: true)->assertOk()->assertJsonPath('error', 0);
        $this->postEditorCallback($config, 6)->assertOk()->assertJsonPath('error', 0);

        $this->assertSame(1, $document->versions()->count());
        $this->assertSame(1, $document->currentVersion()->firstOrFail()->versi);
        $this->assertSame($secondBytes, Storage::disk('local')->get($document->currentVersion()->firstOrFail()->file_path));
    }

    public function test_final_save_retires_key_even_when_the_file_has_not_changed(): void
    {
        [$user, $document] = $this->fixture();
        $firstTab = $this->editorConfig($user, $document);
        $editedBytes = $this->validDocxBytes('Perubahan yang sudah disimpan');
        Http::fake(['https://office.example.test/*' => Http::response($editedBytes)]);

        $this->postEditorCallback($firstTab, 6)->assertOk()->assertJsonPath('error', 0);
        $saved = $document->currentVersion()->firstOrFail();
        $this->postEditorCallback($firstTab, 2)->assertOk()->assertJsonPath('error', 0);
        $this->postEditorCallback($firstTab, 2)->assertOk()->assertJsonPath('error', 0);
        $this->postEditorCallback($firstTab, 6)->assertOk()->assertJsonPath('error', 1);

        $reopened = $this->editorConfig($user, $document);
        $this->assertNotSame($firstTab['document']['key'], $reopened['document']['key']);
        $this->get($reopened['document']['url'])->assertOk();
        $this->postEditorCallback($firstTab, 2)->assertOk()->assertJsonPath('error', 1);

        Http::assertSentCount(2);
        $this->assertSame($saved->file_path, $document->currentVersion()->firstOrFail()->file_path);
        $this->assertSame($editedBytes, Storage::disk('local')->get($saved->file_path));
    }

    public function test_callback_does_not_use_unsigned_download_url(): void
    {
        [$user, $document] = $this->fixture();
        $config = $this->editorConfig($user, $document);
        $payload = ['key' => $config['document']['key'], 'status' => 6];
        Http::fake();

        $this->postJson($config['editorConfig']['callbackUrl'], $payload + [
            'url' => 'https://office.example.test/cache/edited.docx',
            'token' => $this->jwt($payload),
        ])->assertOk()->assertJsonPath('error', 1);

        Http::assertNothingSent();
    }

    public function test_callback_cannot_save_after_document_is_locked(): void
    {
        [$user, $document] = $this->fixture();
        $config = $this->editorConfig($user, $document);
        $document->update(['status' => Document::STATUS_DIAJUKAN]);
        $this->getJson(route('onlyoffice.save-status', [$document, $config['document']['key']]))->assertConflict();

        $this->postEditorCallback($config, 2)->assertOk()->assertExactJson([
            'error' => 1,
            'message' => 'Dokumen terkunci, tidak dapat disimpan.',
        ]);

        $this->assertSame(1, $document->versions()->count());
    }

    public function test_old_editor_cannot_overwrite_manual_upload_replacing_the_same_version(): void
    {
        [$user, $document] = $this->fixture();
        $config = $this->editorConfig($user, $document);
        $uploadedBytes = $this->validDocxBytes('Unggahan terbaru');
        $file = UploadedFile::fake()->createWithContent('pengganti.docx', $uploadedBytes);
        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $file])
            ->assertRedirect(route('dokumen.show', $document))->assertSessionHasNoErrors();

        $this->get($config['document']['url'])->assertConflict();
        $this->getJson(route('onlyoffice.save-status', [$document, $config['document']['key']]))->assertConflict();
        $this->saveFromEditor($config, $this->validDocxBytes('Suntingan tab lama'))->assertJsonPath('error', 1);

        $current = $document->currentVersion()->firstOrFail();
        $this->assertSame(1, $current->versi);
        $this->assertSame($uploadedBytes, Storage::disk('local')->get($current->file_path));
    }

    public function test_direct_edit_of_returned_document_preserves_reviewed_version(): void
    {
        [$user, $document] = $this->fixture();
        $reviewed = $document->currentVersion;
        $reviewedBytes = Storage::disk('local')->get($reviewed->file_path);
        DocumentVerification::create([
            'document_id' => $document->id,
            'document_version_id' => $reviewed->id,
            'verifikator_id' => $user->id,
            'level' => 1,
            'status' => DocumentVerification::STATUS_REVISI,
        ]);
        $document->update(['status' => Document::STATUS_REVISI, 'diajukan_at' => now()]);
        $editedBytes = $this->validDocxBytes('Perbaikan format revisi');
        $this->saveFromEditor($this->editorConfig($user, $document), $editedBytes)->assertJsonPath('error', 0);

        $current = $document->currentVersion()->firstOrFail();
        $this->assertSame(2, $current->versi);
        $this->assertSame(Document::STATUS_REVISI, $document->fresh()->status);
        $this->assertSame($reviewedBytes, Storage::disk('local')->get($reviewed->file_path));
        $this->assertSame($editedBytes, Storage::disk('local')->get($current->file_path));
    }

    private function saveFromEditor(array $config, string $bytes): \Illuminate\Testing\TestResponse
    {
        Http::fake(['https://office.example.test/cache/edited.docx' => Http::response($bytes)]);

        return $this->postEditorCallback($config, 6)->assertOk();
    }

    private function postEditorCallback(array $config, int $status, bool $inHeader = false): \Illuminate\Testing\TestResponse
    {
        $payload = [
            'key' => $config['document']['key'],
            'status' => $status,
            'url' => 'https://office.example.test/cache/edited.docx',
        ];
        $callbackUrl = $config['editorConfig']['callbackUrl'];

        if ($inHeader) {
            return $this->postJson($callbackUrl, $payload, [
                'Authorization' => 'Bearer '.$this->jwt(['payload' => $payload, 'operation' => 'callback']),
            ]);
        }

        return $this->postJson($callbackUrl, ['token' => $this->jwt($payload)]);
    }

    private function editorConfig(User $user, Document $document): array
    {
        return $this->actingAs($user)->get(route('onlyoffice.editor', $document))
            ->assertOk()->viewData('onlyofficeConfig');
    }

    /** @return array{User, Document} */
    private function fixture(): array
    {
        $unit = Unit::create(['nama' => 'Sekretariat', 'kode' => 'SEK', 'urutan' => 1]);
        $user = User::create([
            'name' => 'Pengusul', 'email' => 'pengusul@example.test', 'password' => bcrypt('password'),
            'unit_id' => $unit->id, 'is_active' => true,
        ]);
        $type = DocumentType::create([
            'nama' => 'Surat', 'kode' => 'ST', 'singkatan' => 'ST',
            'format_nomor' => '{urut}/ST/{tahun}', 'is_active' => true, 'urutan' => 1,
        ]);
        $document = Document::create([
            'judul' => 'Surat Pengujian Text Editor', 'document_type_id' => $type->id,
            'unit_id' => $unit->id, 'pengusul_id' => $user->id,
            'status' => Document::STATUS_DRAFT, 'visibility_scope' => 'terbatas',
        ]);
        $path = "documents/{$document->id}/source.docx";
        Storage::disk('local')->put($path, $this->validDocxBytes('Isi awal'));
        DocumentVersion::create([
            'document_id' => $document->id, 'versi' => 1, 'file_path' => $path,
            'file_name' => 'source.docx', 'file_size' => Storage::disk('local')->size($path),
            'uploaded_by' => $user->id, 'is_current' => true,
        ]);

        return [$user, $document->fresh('currentVersion')];
    }

    private function validDocxBytes(string $text): string
    {
        $path = tempnam(sys_get_temp_dir(), 'onlyoffice_docx_');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function jwt(array $payload): string
    {
        $header = $this->base64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $body = $this->base64Url(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = $this->base64Url(hash_hmac('sha256', "{$header}.{$body}", $this->jwtSecret, true));

        return "{$header}.{$body}.{$signature}";
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
