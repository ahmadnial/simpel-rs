<?php

namespace Tests\Feature;

use App\Exceptions\DocumentConversionException;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use App\Services\DocumentQrOverlay;
use App\Services\DocumentService;
use App\Services\WordDocumentNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\WordFixtures;
use Tests\TestCase;

class DocumentUploadPreviewTest extends TestCase
{
    use RefreshDatabase;
    use WordFixtures;

    private int $conversionStatus = 200;

    private User $proposer;

    private User $verifier;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['documents.renderer' => 'gotenberg']);
        Http::fake(fn () => Http::response('%PDF-1.4 reviewed document', $this->conversionStatus));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'dokumen.buat', 'guard_name' => 'web']);
        Role::create(['name' => 'pengusul', 'guard_name' => 'web'])->givePermissionTo('dokumen.buat');
        Role::create(['name' => 'asesor_internal', 'guard_name' => 'web']);
        Role::create(['name' => 'penandatangan', 'guard_name' => 'web']);
        $unit = Unit::create(['nama' => 'Pelayanan', 'kode' => 'PEL', 'urutan' => 1]);
        $this->proposer = User::factory()->create(['unit_id' => $unit->id, 'is_active' => true]);
        $this->proposer->assignRole('pengusul');
        $this->verifier = User::factory()->create(['unit_id' => $unit->id, 'is_active' => true]);
        $this->verifier->assignRole('asesor_internal');
        User::factory()->create(['unit_id' => $unit->id, 'is_active' => true])->assignRole('penandatangan');
        $this->type = DocumentType::create(['nama' => 'Surat', 'kode' => 'SRT', 'singkatan' => 'SRT', 'format_nomor' => '{urut}/SRT/{tahun}', 'is_active' => true, 'urutan' => 1]);
        $workflow = WorkflowTemplate::create(['nama' => 'Surat', 'document_type_id' => $this->type->id, 'is_active' => true, 'is_default' => true]);
        WorkflowStep::create(['workflow_template_id' => $workflow->id, 'urutan' => 1, 'nama_tahap' => 'Verifikasi', 'tipe' => 'verifikasi', 'mode_verifikasi' => 'serial', 'min_approval' => 1, 'sla_hari_kerja' => 2]);
        WorkflowStep::create(['workflow_template_id' => $workflow->id, 'urutan' => 2, 'nama_tahap' => 'Pengesahan', 'tipe' => 'penandatangan', 'role_nama' => 'penandatangan', 'mode_verifikasi' => 'serial', 'min_approval' => 1, 'sla_hari_kerja' => 2]);
        $this->actingAs($this->proposer);
    }

    private function upload(?UploadedFile $file = null): Document
    {
        $response = $this->post(route('dokumen.store'), [
            'judul' => 'Surat pengujian', 'document_type_id' => $this->type->id,
            'perihal' => 'Data tetap tersimpan', 'submit_mode' => 'ajukan',
            'verifikator_ids' => [$this->verifier->id],
            'file_dokumen' => $file ?? $this->wordUpload(),
        ]);
        $response->assertSessionHasNoErrors();
        $document = Document::latest('id')->firstOrFail();
        $response->assertRedirect(route('dokumen.show', $document));

        return $document;
    }

    private function review(Document $document): string
    {
        $response = $this->getJson(route('dokumen.preview-pdf', [$document, $document->fresh()->currentVersion->id]));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotEmpty($response->headers->get('X-Document-Review'));

        return $response->headers->get('X-Document-Review');
    }

    public function test_upload_stays_draft_until_reviewed_version_is_submitted(): void
    {
        $document = $this->upload();
        $this->assertSame(Document::STATUS_DRAFT, $document->status);
        $this->assertSame(0, $document->verifications()->count());
        $this->get(route('dokumen.show', $document))->assertOk()->assertSee('data-document-submit disabled', false);
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('review_token');
        $token = $this->review($document);
        $submit = $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $token]);
        $submit->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_DIAJUKAN, $document->fresh()->status);
        $this->assertSame('%PDF-1.4 reviewed document', Storage::disk('local')->get($document->fresh()->currentVersion->file_pdf_path));
        $this->getJson(route('dokumen.preview-pdf', [$document, $document->fresh()->currentVersion->id]))->assertOk();
        Http::assertSentCount(1);
    }

    public function test_selected_file_has_a_pdf_preview_before_any_document_is_saved(): void
    {
        $this->get(route('dokumen.create'))->assertOk()
            ->assertSee(route('dokumen.preview-upload'))
            ->assertSee('data-upload-form="#document-create-form"', false);
        $file = $this->wordUpload('<w:p><w:r><w:t>${judul}</w:t></w:r></w:p>');

        $response = $this->postJson(route('dokumen.preview-upload'), [
            'file_dokumen' => $file,
            'submit_mode' => 'ajukan',
            'judul' => 'Judul sebelum disimpan',
        ]);
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('X-Document-Review');
        $this->assertStringContainsString('Variabel QR belum ditemukan', rawurldecode($response->headers->get('X-Preview-Warnings')));
        $this->assertSame(0, Document::count());
        $this->assertSame(0, DocumentVersion::count());
        $processed = Storage::disk('local')->allFiles('temp_processed');
        $this->assertCount(1, $processed);
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($processed[0]));
        try {
            $this->assertStringContainsString('Judul sebelum disimpan', $zip->getFromName('word/document.xml'));
        } finally {
            $zip->close();
        }
    }

    public function test_upload_preview_uses_archive_mode_and_handles_conversion_failure_and_retry(): void
    {
        $file = $this->wordUpload('<w:p><w:r><w:t>${qr_code}</w:t></w:r></w:p>');
        $payload = ['file_dokumen' => $file, 'submit_mode' => 'internal'];
        $this->conversionStatus = 503;
        $this->postJson(route('dokumen.preview-upload'), $payload)->assertStatus(503);
        $this->assertSame([], Storage::disk('local')->allFiles('pdf_cache'));
        $this->conversionStatus = 200;
        $this->postJson(route('dokumen.preview-upload'), $payload)
            ->assertOk()->assertHeaderMissing('X-Document-Review')->assertHeader('X-Preview-Warnings', '');
        $this->assertSame(0, Document::count());
        $processed = Storage::disk('local')->allFiles('temp_processed');
        $zip = new \ZipArchive;
        foreach ($processed as $path) {
            $zip->open(Storage::disk('local')->path($path));
            $this->assertFalse($zip->locateName('simpel/qr-overlay.json'));
            $this->assertStringContainsString('${qr_code}', $zip->getFromName('word/document.xml'));
            $zip->close();
        }
    }

    public function test_upload_preview_validates_file_and_permission_without_creating_records(): void
    {
        $this->postJson(route('dokumen.preview-upload'), [
            'file_dokumen' => UploadedFile::fake()->createWithContent('rusak.docx', 'not a document'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file_dokumen');
        Http::assertNothingSent();
        $this->actingAs($this->verifier)->postJson(route('dokumen.preview-upload'), [
            'file_dokumen' => $this->wordUpload(),
        ])->assertForbidden();
        $this->assertSame(0, Document::count());
    }

    public function test_legacy_doc_upload_preview_cleans_conversion_workspace_without_saving_version(): void
    {
        $converted = $this->wordUpload();
        $temporaryDirectory = null;
        $normalizer = \Mockery::mock(WordDocumentNormalizer::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $normalizer->shouldReceive('convertDocToDocx')->once()->andReturnUsing(function ($source, $output, $profile) use ($converted, &$temporaryDirectory) {
            $temporaryDirectory = dirname($output);

            return copy($converted->getRealPath(), $output.'/source.docx');
        });
        app()->instance(WordDocumentNormalizer::class, $normalizer);
        $this->postJson(route('dokumen.preview-upload'), [
            'submit_mode' => 'internal',
            'file_dokumen' => UploadedFile::fake()->createWithContent('lama.DOC', hex2bin('d0cf11e0a1b11ae1').'legacy'),
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull($temporaryDirectory);
        $this->assertDirectoryDoesNotExist($temporaryDirectory);
        $this->assertSame(0, DocumentVersion::count());
    }

    public function test_internal_archive_is_persisted_without_submission_controls_or_review_receipt(): void
    {
        $this->post(route('dokumen.store'), [
            'judul' => 'Arsip rapat unit', 'document_type_id' => $this->type->id,
            'submit_mode' => 'internal', 'verifikator_ids' => [999999],
            'ajukan_langsung' => 1,
            'file_dokumen' => $this->wordUpload('<w:p><w:r><w:t>${qr_code} ${nomor_surat}</w:t></w:r></w:p>'),
        ])->assertSessionHasNoErrors();
        $document = Document::latest('id')->firstOrFail();
        $this->assertSame(Document::STATUS_ARSIP_INTERNAL, $document->status);
        $this->assertNull($document->workflow_template_id);
        $this->assertSame(0, $document->verifications()->count());

        $this->get(route('dokumen.show', $document))->assertOk()
            ->assertSee('Arsip Internal Unit')
            ->assertDontSee('Ajukan ke Verifikator')
            ->assertDontSee('FORMAT NOMOR TEMPLATE')
            ->assertDontSee('Alur &amp; Timeline Status')
            ->assertDontSee('Tandai variabel')
            ->assertDontSee('Status Dokumen: Draft / Dalam Proses');
        $this->getJson(route('dokumen.preview-pdf', $document))->assertOk()
            ->assertHeaderMissing('X-Document-Review')->assertHeader('X-Preview-Warnings', '');
        $processed = Storage::disk('local')->allFiles('temp_processed');
        $this->assertCount(1, $processed);
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($processed[0]));
        try {
            $this->assertFalse($zip->locateName('simpel/qr-overlay.json'));
            $this->assertStringContainsString('${qr_code} ${nomor_surat}', $zip->getFromName('word/document.xml'));
        } finally {
            $zip->close();
        }
        $this->postJson(route('dokumen.ajukan', $document), ['ajukan_langsung' => 1])->assertForbidden();
        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $this->wordUpload()])
            ->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_ARSIP_INTERNAL, $document->fresh()->status);

        $this->actingAs($this->verifier)->get(route('dokumen.index', ['folder' => $this->type->id]))
            ->assertOk()->assertSee('Arsip rapat unit')->assertSee('Arsip Internal Unit');
        $this->get(route('arsip.index', ['tahun' => now()->year]))
            ->assertOk()->assertSee('Arsip rapat unit')->assertSee('Arsip Internal Unit')
            ->assertDontSee('Bukti pengesahan belum tercatat')->assertDontSee('Belum bernomor');
        $this->get(route('arsip.show', $document))->assertRedirect(route('dokumen.show', $document));
        $otherUnit = Unit::create(['nama' => 'Unit lain', 'kode' => 'LAIN', 'urutan' => 2]);
        $outsider = User::factory()->create(['unit_id' => $otherUnit->id, 'is_active' => true]);
        $this->actingAs($outsider)->get(route('dokumen.show', $document))->assertForbidden();
        $this->get(route('arsip.index'))->assertOk()->assertDontSee('Arsip rapat unit');
        $this->get(route('arsip.show', $document))->assertForbidden();
    }

    public function test_previous_internal_choice_in_session_recovers_archive_status_permanently(): void
    {
        $document = $this->upload();
        $this->withSession(['document_submission.'.$document->id => ['submit_mode' => 'internal']])
            ->get(route('dokumen.show', $document))->assertOk()->assertDontSee('Ajukan ke Verifikator');
        $this->assertSame(Document::STATUS_ARSIP_INTERNAL, $document->fresh()->status);
        $this->get(route('dokumen.show', $document))->assertOk()->assertSee('Arsip Internal Unit');
    }

    public function test_excel_object_can_be_uploaded_and_replaced_without_losing_document_contents(): void
    {
        $upload = $this->excelObjectUpload();
        $document = $this->upload($upload);
        $original = $document->currentVersion;
        $this->assertSame(file_get_contents($upload->getRealPath()), Storage::disk('local')->get($original->file_path));
        $this->review($document);

        $replacement = $this->excelObjectUpload($this->excelWorkbookBytes([
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><v>456</v></c></row></sheetData></worksheet>',
        ]));
        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $replacement])->assertSessionHasNoErrors();
        $version = $document->fresh()->currentVersion;
        $this->assertSame($original->id, $version->id);
        $this->assertSame(file_get_contents($replacement->getRealPath()), Storage::disk('local')->get($version->file_path));
        $this->review($document);
    }

    public function test_legacy_picture_object_is_normalized_and_original_is_retained_until_replacement(): void
    {
        $upload = $this->legacyObjectUpload();
        $originalBytes = file_get_contents($upload->getRealPath());
        $document = $this->upload($upload);
        $version = $document->currentVersion;
        $this->assertSame($originalBytes, Storage::disk('local')->get($version->file_path.'.original.docx'));
        $this->assertNotSame($originalBytes, Storage::disk('local')->get($version->file_path));
        $this->assertStringNotContainsString(DocumentVersion::OLE_PREVIEW_NOTICE, $version->getRawOriginal('catatan') ?? '');
        $version->update(['catatan' => 'Catatan user '.DocumentVersion::OLE_PREVIEW_NOTICE]);
        $this->get(route('dokumen.show', $document))->assertOk()->assertSee('Catatan user')->assertDontSee(DocumentVersion::OLE_PREVIEW_NOTICE);
        $this->review($document);

        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $this->wordUpload()])->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($version->file_path.'.original.docx');
        $this->get(route('dokumen.show', $document))->assertOk()->assertDontSee(DocumentVersion::OLE_PREVIEW_NOTICE);
    }

    public function test_only_the_proposer_can_rename_a_draft_or_revision_from_the_preview(): void
    {
        $document = $this->upload();
        $version = $document->currentVersion;
        $showUrl = route('dokumen.show', $document);
        $titleUrl = route('dokumen.update-title', $document);

        $this->get($showUrl)->assertOk()->assertSee('Edit judul');
        $this->patchJson($titleUrl, ['judul' => ''])->assertUnprocessable()->assertJsonValidationErrors('judul');
        $this->patch($titleUrl, ['judul' => 'Judul draf diperbarui'])->assertRedirect($showUrl);
        $this->assertSame('Judul draf diperbarui', $document->fresh()->judul);

        $document->update(['status' => Document::STATUS_REVISI]);
        $this->actingAs($this->verifier)->patch($titleUrl, ['judul' => 'Judul dari verifikator'])->assertForbidden();
        $this->actingAs($this->proposer)->get($showUrl)->assertOk()->assertSee('Edit judul');
        $this->patch($titleUrl, ['judul' => 'Judul hasil revisi'])->assertRedirect($showUrl);
        $this->assertSame('Judul hasil revisi', $document->fresh()->judul);
        $this->assertSame(Document::STATUS_REVISI, $document->fresh()->status);
        $this->assertSame($version->id, $document->fresh()->currentVersion->id);
        $this->assertSame($version->file_path, $document->fresh()->currentVersion->file_path);
        $this->assertSame(1, $document->versions()->count());

        $document->update(['status' => Document::STATUS_DIAJUKAN]);
        $this->get($showUrl)->assertOk()->assertDontSee('Edit judul');
        $this->patch($titleUrl, ['judul' => 'Judul setelah diajukan'])->assertForbidden();
        $this->assertSame('Judul hasil revisi', $document->fresh()->judul);
    }

    public function test_uploading_a_replacement_invalidates_old_review_without_losing_metadata(): void
    {
        $document = $this->upload();
        $original = $document->currentVersion;
        $token = $this->review($document);
        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $this->wordUpload(name: 'revisi.DOCX')])->assertSessionHasNoErrors();
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $token])->assertUnprocessable()->assertJsonValidationErrors('review_token');
        $this->assertSame('Data tetap tersimpan', $document->fresh()->perihal);
        $this->assertSame(1, $document->fresh()->currentVersion->versi);
        $this->assertSame($original->id, $document->fresh()->currentVersion->id);
        $this->assertSame(1, $document->versions()->count());
        $this->assertNotSame($original->file_path, $document->fresh()->currentVersion->file_path);
        Storage::disk('local')->assertMissing($original->file_path);
        $this->assertSame(Document::STATUS_DRAFT, $document->fresh()->status);
        $this->review($document);
    }

    public function test_qr_overlap_warning_survives_cache_and_reviewed_copy_without_blocking_submission(): void
    {
        $document = $this->upload($this->wordUpload('<w:p><w:r><w:t>Direktur ${qr_code} nama</w:t></w:r></w:p>'));
        $version = $document->currentVersion;
        $sourceHash = hash('sha256', Storage::disk('local')->get($version->file_path));
        $this->mock(DocumentQrOverlay::class)->shouldReceive('apply')->once()->andReturnUsing(function ($source, $pdf) {
            file_put_contents($pdf, "\n/SimpelQrWarnings (".base64_encode('[1]').")\n", FILE_APPEND);
        });
        $url = route('dokumen.preview-pdf', [$document, $version->id]);
        $response = $this->getJson($url)->assertOk();
        $warning = $response->headers->get('X-Preview-Warnings');
        $this->assertStringContainsString('bertumpang tindih', rawurldecode($warning));
        $this->assertNotEmpty($response->headers->get('X-Document-Review'));
        $this->getJson($url)->assertOk()->assertHeader('X-Preview-Warnings', $warning);
        $this->assertNull($version->fresh()->file_pdf_path);
        $this->assertSame($sourceHash, hash('sha256', Storage::disk('local')->get($version->file_path)));
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $response->headers->get('X-Document-Review')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_DIAJUKAN, $document->fresh()->status);
        $this->getJson($url)->assertOk()->assertHeader('X-Preview-Warnings', $warning);
        Http::assertSentCount(1);
    }

    public function test_ambiguous_qr_position_does_not_issue_a_review_token(): void
    {
        $document = $this->upload($this->wordUpload('<w:p><w:r><w:t>${qr_code}</w:t></w:r></w:p>'));
        $this->mock(DocumentQrOverlay::class)->shouldReceive('apply')->once()
            ->andThrow(new DocumentConversionException('Posisi QR tidak dapat ditentukan.', statusCode: 422));
        $this->getJson(route('dokumen.preview-pdf', [$document, $document->currentVersion->id]))
            ->assertUnprocessable()->assertHeaderMissing('X-Document-Review');
        $this->assertSame([], Storage::disk('local')->allFiles('pdf_cache'));
        $this->assertSame(Document::STATUS_DRAFT, $document->fresh()->status);
        $this->assertSame(0, $document->verifications()->count());
    }

    public function test_even_reuploading_identical_bytes_requires_review_of_the_replacement(): void
    {
        $file = $this->wordUpload();
        $document = $this->upload($file);
        $token = $this->review($document);
        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $file])->assertSessionHasNoErrors();
        $this->assertSame(1, $document->versions()->count());
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $token])
            ->assertUnprocessable()->assertJsonValidationErrors('review_token');
        $this->review($document);
    }

    public function test_revision_creates_one_version_per_return_and_preserves_submitted_sources(): void
    {
        $document = $this->upload();
        $original = $document->currentVersion;
        $originalBytes = Storage::disk('local')->get($original->file_path);
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $this->review($document)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $snapshot = $original->fresh()->file_pdf_path;
        $this->actingAs($this->verifier);
        app(DocumentService::class)->mintaRevisi($document->verifications()->firstOrFail(), 'Perbaiki isi dokumen');
        $this->actingAs($this->proposer);

        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $this->wordUpload('<w:p><w:r><w:t>Perbaikan pertama</w:t></w:r></w:p>')])
            ->assertSessionHasNoErrors();
        $revision = $document->fresh()->currentVersion;
        $this->assertSame(2, $revision->versi);
        $token = $this->review($document);
        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $this->wordUpload('<w:p><w:r><w:t>Perbaikan kedua</w:t></w:r></w:p>')])
            ->assertSessionHasNoErrors();
        $this->assertSame($revision->id, $document->fresh()->currentVersion->id);
        $this->assertSame(2, $document->versions()->count());
        $this->assertSame($originalBytes, Storage::disk('local')->get($original->file_path));
        Storage::disk('local')->assertExists($snapshot);
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $token])
            ->assertUnprocessable()->assertJsonValidationErrors('review_token');
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $this->review($document)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $document->fresh()->currentVersion->versi);
        $this->assertSame(Document::STATUS_DIAJUKAN, $document->fresh()->status);

        $this->actingAs($this->verifier);
        app(DocumentService::class)->mintaRevisi($document->verifications()->where('status', 'menunggu')->firstOrFail(), 'Perbaikan lanjutan');
        $this->actingAs($this->proposer);
        $this->post(route('dokumen.upload-versi', $document), ['file_dokumen' => $this->wordUpload(name: 'revisi-ketiga.docx')])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $document->fresh()->currentVersion->versi);
        $this->assertSame(3, $document->versions()->count());
    }

    public function test_reupload_is_forbidden_while_verification_is_in_progress(): void
    {
        $document = $this->upload();
        $original = $document->currentVersion;
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $this->review($document)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(route('dokumen.upload-versi', $document), ['file_dokumen' => $this->wordUpload()])->assertForbidden();
        $this->assertSame($original->file_path, $document->fresh()->currentVersion->file_path);
        $this->assertSame(1, $document->versions()->count());
    }

    public function test_unknown_variable_blocks_submission_receipt_but_still_allows_preview(): void
    {
        $document = $this->upload($this->wordUpload('<w:p><w:r><w:t>${tanggl_ttd}</w:t></w:r></w:p>'));
        $response = $this->getJson(route('dokumen.preview-pdf', [$document, $document->currentVersion->id]));
        $response->assertOk()->assertHeaderMissing('X-Document-Review');
        $this->assertStringContainsString('tanggl_ttd', rawurldecode($response->headers->get('X-Preview-Warnings')));
    }

    public function test_conversion_failure_preserves_source_and_provides_no_review_receipt(): void
    {
        $document = $this->upload();
        $this->conversionStatus = 503;
        $this->getJson(route('dokumen.preview-pdf', [$document, $document->currentVersion->id]))->assertStatus(503)->assertHeaderMissing('X-Document-Review');
        Storage::disk('local')->assertExists($document->currentVersion->file_path);
        $this->assertSame(Document::STATUS_DRAFT, $document->fresh()->status);
    }

    public function test_invalid_replacement_does_not_change_current_version(): void
    {
        $document = $this->upload();
        $id = $document->currentVersion->id;
        $this->postJson(route('dokumen.upload-versi', $document), ['file_dokumen' => UploadedFile::fake()->createWithContent('surat.pdf', '%PDF-1.4')])
            ->assertUnprocessable()->assertJsonValidationErrors('file_dokumen');
        $this->assertSame($id, $document->fresh()->currentVersion->id);
    }

    public function test_doc_original_is_retained_and_conversion_precedes_database_transaction(): void
    {
        $converted = $this->wordUpload();
        $normalizer = \Mockery::mock(WordDocumentNormalizer::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $normalizer->shouldReceive('convertDocToDocx')->once()->andReturnUsing(function ($source, $output, $profile) use ($converted) {
            $this->assertSame(0, DB::transactionLevel() - 1, 'Only the test isolation transaction should be open.');
            copy($converted->getRealPath(), $output.'/source.docx');

            return true;
        });
        app()->instance(WordDocumentNormalizer::class, $normalizer);
        $bytes = hex2bin('d0cf11e0a1b11ae1').'original DOC bytes';
        $document = $this->upload(UploadedFile::fake()->createWithContent('original.DOC', $bytes));
        $this->assertSame($bytes, Storage::disk('local')->get($document->currentVersion->file_path.'.original.doc'));
        $this->assertSame('original.docx', $document->currentVersion->file_name);
    }

    public function test_other_user_cannot_view_private_preview_or_submit_owners_review(): void
    {
        $document = $this->upload();
        $token = $this->review($document);
        $otherUnit = Unit::create(['nama' => 'Unit lain', 'kode' => 'OTH', 'urutan' => 2]);
        $other = User::factory()->create(['unit_id' => $otherUnit->id, 'is_active' => true]);
        $other->assignRole('pengusul');
        $this->actingAs($other)->getJson(route('dokumen.preview-pdf', [$document, $document->currentVersion->id]))->assertForbidden();
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $token])->assertForbidden();
    }

    public function test_preview_pruning_keeps_reviewed_and_recent_files(): void
    {
        Storage::disk('local')->put('pdf_cache/old.pdf', '%PDF-1.4');
        Storage::disk('local')->put('pdf_cache/recent.pdf', '%PDF-1.4');
        Storage::disk('local')->put('documents/1/reviewed/1.pdf', '%PDF-1.4');
        touch(Storage::disk('local')->path('pdf_cache/old.pdf'), now()->subDays(8)->timestamp);
        touch(Storage::disk('local')->path('documents/1/reviewed/1.pdf'), now()->subDays(8)->timestamp);
        $this->artisan('documents:prune-previews')->assertSuccessful();
        Storage::disk('local')->assertMissing('pdf_cache/old.pdf');
        Storage::disk('local')->assertExists('pdf_cache/recent.pdf');
        Storage::disk('local')->assertExists('documents/1/reviewed/1.pdf');
    }

    public function test_changed_source_cannot_use_an_old_review_receipt(): void
    {
        $document = $this->upload();
        $token = $this->review($document);
        Storage::disk('local')->put($document->currentVersion->file_path, 'changed source');
        $this->postJson(route('dokumen.ajukan', $document), ['verifikator_ids' => [$this->verifier->id], 'review_token' => $token])
            ->assertUnprocessable()->assertJsonValidationErrors('review_token');
        $this->assertSame(Document::STATUS_DRAFT, $document->fresh()->status);
    }

    public function test_doc_conversion_service_error_keeps_form_values_and_explains_the_problem(): void
    {
        config(['documents.libreoffice_path' => '/missing/soffice']);
        $this->from(route('dokumen.create'))->post(route('dokumen.store'), [
            'judul' => 'Judul tetap ada', 'document_type_id' => $this->type->id, 'submit_mode' => 'internal',
            'file_dokumen' => UploadedFile::fake()->createWithContent('surat.doc', hex2bin('d0cf11e0a1b11ae1').'content'),
        ])->assertRedirect(route('dokumen.create'))->assertSessionHasErrors('file_dokumen')->assertSessionHasInput('judul', 'Judul tetap ada');
        $this->assertSame(0, Document::count());
    }

    public function test_review_cannot_be_reused_for_another_document_or_after_expiry(): void
    {
        $first = $this->upload();
        $token = $this->review($first);
        $second = $this->upload();
        $payload = ['verifikator_ids' => [$this->verifier->id], 'review_token' => $token];
        $this->postJson(route('dokumen.ajukan', $second), $payload)->assertUnprocessable();
        $this->travel(2)->days();
        $this->postJson(route('dokumen.ajukan', $first), $payload)->assertUnprocessable();
    }
}
