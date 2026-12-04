<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVerification;
use App\Models\DocumentVersion;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerificationFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_queue_combines_duplicate_units_and_sorts_by_submission_date_before_pagination(): void
    {
        [$unit, $alias, $owner, $verifier, $step] = $this->fixture();
        $otherUnit = Unit::create(['nama' => 'Radiologi', 'kode' => 'RAD']);
        $otherVerifier = User::factory()->create();

        for ($day = 12; $day >= 1; $day--) {
            $this->ticket($step, $owner, $day % 2 ? $unit : $alias, $verifier, sprintf('Pengajuan %02d', $day), $day);
        }
        $this->ticket($step, $owner, $otherUnit, $verifier, 'Pengajuan Radiologi', 15);
        $this->ticket($step, $owner, $unit, $otherVerifier, 'Pengajuan Pemeriksa Lain', 16);

        $parameters = ['unit_id' => $alias->id, 'riwayat_search' => 'Catatan'];
        $headers = ['X-Verification-Fragment' => 'queue'];
        $this->actingAs($verifier)->get(route('verifikasi.index', $parameters), $headers)
            ->assertOk()
            ->assertViewIs('verifikasi.queue-results')
            ->assertViewHas('antrian', fn ($tickets) => $tickets->total() === 12)
            ->assertSeeInOrder(['Pengajuan 12', 'Pengajuan 11'])
            ->assertSee('data-unit-id="'.$unit->id.'"', false)
            ->assertSee('riwayat_search=Catatan')
            ->assertDontSee('Pengajuan 01')
            ->assertDontSee('Pengajuan Radiologi')
            ->assertDontSee('Pengajuan Pemeriksa Lain');

        $this->get(route('verifikasi.index', $parameters + ['sort' => 'terdahulu']), $headers)
            ->assertOk()
            ->assertSeeInOrder(['Pengajuan 01', 'Pengajuan 02'])
            ->assertDontSee('Pengajuan 12')
            ->assertSee('sort=terdahulu');

        $this->get(route('verifikasi.index', $parameters + ['sort' => 'terdahulu', 'page' => 2]), $headers)
            ->assertOk()
            ->assertSeeInOrder(['Pengajuan 11', 'Pengajuan 12'])
            ->assertDontSee('Pengajuan 01');
    }

    public function test_history_filters_independently_and_paginates_only_the_users_decisions(): void
    {
        [$unit, $alias, $owner, $verifier, $step] = $this->fixture();
        $otherVerifier = User::factory()->create();
        $this->ticket($step, $owner, $unit, $verifier, 'Sedang Menunggu', 2);
        for ($day = 1; $day <= 11; $day++) {
            $this->ticket($step, $owner, $day % 2 ? $unit : $alias, $verifier, sprintf('Panduan %02d', $day), $day, DocumentVerification::STATUS_DISETUJUI);
        }
        $this->ticket($step, $owner, $unit, $verifier, 'Panduan Revisi', 13, DocumentVerification::STATUS_REVISI);
        $this->ticket($step, $owner, $unit, $otherVerifier, 'Panduan Pemeriksa Lain', 14, DocumentVerification::STATUS_DISETUJUI);

        $params = [
            'search' => 'Sedang Menunggu',
            'riwayat_search' => 'Panduan',
            'riwayat_status' => DocumentVerification::STATUS_DISETUJUI,
            'riwayat_document_type_id' => $step->template->document_type_id,
            'riwayat_unit_id' => $alias->id,
        ];
        $this->actingAs($verifier)->get(route('verifikasi.index', $params))
            ->assertOk()
            ->assertSee('Sedang Menunggu')
            ->assertSee('Cari di riwayat')
            ->assertSee('name="sort"', false)
            ->assertViewHas('units', fn ($units) => $units->count() === 1);

        $headers = ['X-Verification-Fragment' => 'history'];
        $this->get(route('verifikasi.index', $params), $headers)
            ->assertOk()
            ->assertViewIs('verifikasi.history-results')
            ->assertViewHas('riwayat', fn ($tickets) => $tickets->total() === 11)
            ->assertSee('riwayat_page=2')
            ->assertSee('Panduan 11')
            ->assertDontSee('Panduan 01')
            ->assertDontSee('Panduan Revisi')
            ->assertDontSee('Panduan Pemeriksa Lain')
            ->assertDontSee('Sedang Menunggu');

        $this->get(route('verifikasi.index', $params + ['riwayat_page' => 2]), $headers)
            ->assertOk()
            ->assertSee('Panduan 01')
            ->assertDontSee('Panduan 11');
    }

    public function test_queue_shows_when_the_document_entered_the_current_level_in_wib(): void
    {
        [$unit, , $owner, $verifier, $firstStep] = $this->fixture();
        $nextStep = WorkflowStep::create([
            'workflow_template_id' => $firstStep->workflow_template_id,
            'urutan' => 2,
            'nama_tahap' => 'Pemeriksaan Lanjutan',
            'tipe' => 'verifikasi',
        ]);
        $ticket = $this->ticket($nextStep, $owner, $unit, $verifier, 'Diteruskan untuk diperiksa', 10);
        $ticket->forceFill([
            'activation_reason' => DocumentVerification::REASON_ADVANCED,
            'created_at' => '2026-11-11 06:25:00',
        ])->save();

        $this->actingAs($verifier)->get(route('verifikasi.index'), ['X-Verification-Fragment' => 'queue'])
            ->assertOk()
            ->assertSee('Masuk ke Level Ini')
            ->assertSee('11/11/2026 13:25 WIB')
            ->assertSee('Dari level sebelumnya')
            ->assertDontSee('10/11/2026 17:00 WIB');
        $this->get(route('verifikasi.index'), ['X-Verification-Fragment' => 'history'])
            ->assertOk()->assertDontSee('Masuk ke Level Ini');
    }

    private function fixture(): array
    {
        $unit = Unit::create(['nama' => 'Instalasi Gizi', 'kode' => 'GZ']);
        $alias = Unit::create(['nama' => ' INSTALASI  GIZI ', 'kode' => 'IG', 'is_active' => false]);
        $owner = User::factory()->create(['unit_id' => $unit->id]);
        $verifier = User::factory()->create(['is_active' => true]);
        $type = DocumentType::create([
            'nama' => 'Panduan', 'kode' => 'PAD', 'singkatan' => 'PAD',
            'format_nomor' => '{urut}/PAD/{tahun}', 'urutan' => 1,
        ]);
        $workflow = WorkflowTemplate::create(['nama' => 'Verifikasi', 'document_type_id' => $type->id]);
        $step = WorkflowStep::create([
            'workflow_template_id' => $workflow->id, 'urutan' => 1, 'nama_tahap' => 'Pemeriksaan', 'tipe' => 'verifikasi',
        ]);

        return [$unit, $alias, $owner, $verifier, $step];
    }

    private function ticket(
        WorkflowStep $step,
        User $owner,
        Unit $unit,
        User $verifier,
        string $title,
        int $day,
        string $decision = DocumentVerification::STATUS_MENUNGGU,
    ): DocumentVerification {
        $document = Document::create([
            'judul' => $title,
            'document_type_id' => $step->template->document_type_id,
            'workflow_template_id' => $step->workflow_template_id,
            'unit_id' => $unit->id,
            'pengusul_id' => $owner->id,
            'current_step' => $step->urutan,
            'status' => Document::STATUS_VERIFIKASI,
            'diajukan_at' => sprintf('2026-11-%02d 10:00:00', $day),
        ]);
        $version = DocumentVersion::create([
            'document_id' => $document->id, 'versi' => 1, 'file_path' => 'dokumen/panduan.docx',
            'file_name' => 'panduan.docx', 'uploaded_by' => $owner->id, 'is_current' => true,
        ]);
        return DocumentVerification::create([
            'document_id' => $document->id, 'document_version_id' => $version->id,
            'workflow_step_id' => $step->id, 'verifikator_id' => $verifier->id, 'level' => $step->urutan,
            'status' => $decision,
            'direspon_at' => $decision === DocumentVerification::STATUS_MENUNGGU ? null : sprintf('2026-11-%02d 14:00:00', $day),
        ]);
    }
}
