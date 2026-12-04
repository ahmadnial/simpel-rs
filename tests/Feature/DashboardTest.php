<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\DocumentType;
use App\Models\DocumentVerification;
use App\Models\DocumentVersion;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Create permissions and roles
        Permission::create(['name' => 'dokumen.verifikasi', 'guard_name' => 'web']);
        Permission::create(['name' => 'dokumen.tanda_tangan', 'guard_name' => 'web']);

        $roleVerifikator = Role::create(['name' => 'verifikator', 'guard_name' => 'web']);
        $roleVerifikator->givePermissionTo('dokumen.verifikasi');

        $rolePenandatangan = Role::create(['name' => 'penandatangan', 'guard_name' => 'web']);
        $rolePenandatangan->givePermissionTo('dokumen.tanda_tangan');
    }

    public function test_signer_report_counts_unique_documents_per_action_and_exports_the_same_scope(): void
    {
        $this->freezeTime();
        $unit = Unit::create(['nama' => 'Farmasi', 'kode' => 'FAR', 'singkatan' => 'FAR', 'urutan' => 1]);
        $otherUnit = Unit::create(['nama' => 'Keperawatan', 'kode' => 'KEP', 'singkatan' => 'KEP', 'urutan' => 2]);
        $outsideUnit = Unit::create(['nama' => 'Radiologi', 'kode' => 'RAD', 'singkatan' => 'RAD', 'urutan' => 3]);
        $inactiveUnit = Unit::create(['nama' => 'Gizi', 'kode' => 'GIZ', 'singkatan' => 'GIZ', 'urutan' => 4, 'is_active' => false]);
        $type = DocumentType::create([
            'nama' => 'Pedoman', 'kode' => 'PED', 'singkatan' => 'PED',
            'format_nomor' => '{urut}/PED/{tahun}', 'urutan' => 1,
        ]);
        $signer = User::factory()->create(['name' => 'Direktur Utama', 'unit_id' => $unit->id]);
        $signer->assignRole('penandatangan');
        $otherSigner = User::factory()->create(['unit_id' => $outsideUnit->id]);
        $otherSigner->assignRole('penandatangan');
        $proposer = User::factory()->create(['unit_id' => $unit->id]);

        $signed = Document::create([
            'judul' => 'Pedoman Pelayanan Farmasi',
            'document_type_id' => $type->id,
            'unit_id' => $unit->id,
            'pengusul_id' => $proposer->id,
            'status' => Document::STATUS_DIPUBLIKASIKAN,
        ]);
        $version = DocumentVersion::create([
            'document_id' => $signed->id, 'versi' => 1, 'file_path' => 'dokumen/pedoman.docx',
            'file_name' => 'pedoman.docx', 'uploaded_by' => $proposer->id, 'is_current' => true,
        ]);
        DocumentSignature::create([
            'document_id' => $signed->id, 'document_version_id' => $version->id,
            'penandatangan_id' => $signer->id, 'hash_dokumen' => str_repeat('b', 64),
            'qr_token' => 'dashboard-signature-token', 'ditandatangani_at' => now()->subDay(),
        ]);

        $returned = Document::create([
            'judul' => 'Pedoman Keperawatan',
            'document_type_id' => $type->id,
            'unit_id' => $otherUnit->id,
            'pengusul_id' => $proposer->id,
            'status' => Document::STATUS_MENUNGGU_TTD,
        ]);
        $outside = Document::create([
            'judul' => 'Pedoman Penandatangan Lain',
            'document_type_id' => $type->id,
            'unit_id' => $outsideUnit->id,
            'pengusul_id' => $proposer->id,
            'status' => Document::STATUS_DITOLAK_TTD,
        ]);

        foreach ([[$signed, $signer, 5], [$signed, $signer, 3], [$returned, $signer, 2], [$outside, $otherSigner, 1]] as [$document, $actor, $daysAgo]) {
            AuditLog::create([
                'user_id' => $actor->id, 'aksi' => 'tolak_ttd', 'model_type' => Document::class,
                'model_id' => $document->id, 'deskripsi' => 'Catatan pengembalian internal.',
            ])->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        }

        $response = $this->actingAs($signer)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Rekap Pengesahan per Unit')
            ->assertSee($inactiveUnit->nama)
            ->assertSee($outsideUnit->nama)
            ->assertSee('Nonaktif')
            ->assertSee($signed->judul)
            ->assertSee($returned->judul)
            ->assertDontSee($outside->judul)
            ->assertDontSee('Catatan pengembalian internal.');

        $report = $response->viewData('signingReport');
        $this->assertCount(4, $report['units']);
        $emptyUnit = $report['units']->firstWhere('unit_id', $inactiveUnit->id);
        $this->assertSame(0, (int) $emptyUnit->signed);
        $this->assertSame(0, (int) $emptyUnit->returned);
        $this->assertEquals(1, $report['units']->sum('signed'));
        $this->assertEquals(2, $report['units']->sum('returned'));
        $this->assertEquals(3, $report['documents']->total());

        $filtered = $this->get(route('dashboard', ['rekap_unit' => $unit->id, 'rekap_tindakan' => 'returned']))
            ->assertOk()
            ->assertSee($signed->judul)
            ->assertDontSee($returned->judul);
        $results = $filtered->viewData('signingReport')['documents'];
        $this->assertEquals(1, $results->total());
        $this->assertEquals(now()->subDays(3)->toDateTimeString(), $results->first()->event_at);

        $this->get(route('dashboard', ['rekap_unit' => $inactiveUnit->id]), ['X-Dashboard-Fragment' => 'signing-documents'])
            ->assertOk()
            ->assertSee('Gizi')
            ->assertSee('Belum ada dokumen pada pilihan ini.')
            ->assertDontSee($signed->judul)
            ->assertDontSee('Total unit kerja');

        $export = $this->get(route('dashboard.signing-report.export'))
            ->assertOk()
            ->assertDownload('rekap-pengesahan-'.now()->toDateString().'.xlsx');
        $file = $export->baseResponse->getFile()->getPathname();
        $reader = new Reader;
        $sheets = [];
        try {
            $reader->open($file);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $sheets[$sheet->getName()][] = $row->toArray();
                }
            }
        } finally {
            $reader->close();
            unlink($file);
        }

        $this->assertSame([$signer->name, 'Gizi', 0, 0], $sheets['Rekap per Unit'][2]);
        $this->assertSame([$signer->name, 'Radiologi', 0, 0], $sheets['Rekap per Unit'][4]);
        $this->assertSame([$signer->name, 'Total semua unit', 1, 2], $sheets['Rekap per Unit'][5]);
        $this->assertCount(4, $sheets['Daftar Dokumen']);
        $this->assertSame(
            [$unit->nama, $signed->judul, 'Dikembalikan', now()->subDays(3)->format('d/m/Y')],
            $sheets['Daftar Dokumen'][2],
        );

        $this->actingAs($proposer)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('<span class="card-title">Dokumen Saya</span>', false)
            ->assertDontSee('Rekap Pengesahan per Unit');
        $this->get(route('dashboard.signing-report.export'))->assertForbidden();
        $this->get(route('dashboard'), ['X-Dashboard-Fragment' => 'signing-documents'])->assertForbidden();
    }

    public function test_dashboard_returns_only_the_requested_fragment_and_paginates_filtered_documents(): void
    {
        $unit = Unit::create(['nama' => 'Farmasi', 'kode' => 'FAR', 'singkatan' => 'FAR', 'urutan' => 1]);
        $type = DocumentType::create([
            'nama' => 'Pedoman', 'kode' => 'PED', 'singkatan' => 'PED',
            'format_nomor' => '{urut}/PED/{tahun}', 'urutan' => 1,
        ]);
        $signer = User::factory()->create(['unit_id' => $unit->id]);
        $signer->assignRole('penandatangan');
        $proposer = User::factory()->create(['unit_id' => $unit->id]);

        foreach (range(1, 7) as $number) {
            $document = Document::create([
                'judul' => 'Pedoman Farmasi '.$number,
                'document_type_id' => $type->id,
                'unit_id' => $unit->id,
                'pengusul_id' => $proposer->id,
                'status' => Document::STATUS_REVISI,
            ]);
            AuditLog::create([
                'user_id' => $signer->id, 'aksi' => 'tolak_ttd',
                'model_type' => Document::class, 'model_id' => $document->id,
            ])->forceFill(['created_at' => now()->subMinutes($number)])->save();
        }

        $filters = ['rekap_unit' => $unit->id, 'rekap_tindakan' => 'returned'];

        $this->actingAs($signer)
            ->get(route('dashboard', $filters), ['X-Dashboard-Fragment' => 'content'])
            ->assertOk()
            ->assertViewIs('dashboard.content')
            ->assertSee('Perbarui Data')
            ->assertSee('Perlu Tindakan Saya')
            ->assertSee('Rekap Pengesahan per Unit')
            ->assertSee('rekap_halaman=2')
            ->assertDontSee('<html', false);

        DB::enableQueryLog();
        try {
            $this->get(route('dashboard', $filters + ['rekap_halaman' => 2]), ['X-Dashboard-Fragment' => 'signing-documents'])
                ->assertOk()
                ->assertViewIs('dashboard.signing-documents')
                ->assertSee('Pedoman Farmasi 7')
                ->assertSee('rekap_tindakan=returned')
                ->assertDontSee('Pedoman Farmasi 1')
                ->assertDontSee('Perlu Tindakan Saya')
                ->assertDontSee('<html', false);

            $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
            $this->assertStringNotContainsString('unit_decisions', $queries);
            $this->assertStringNotContainsString('document_verifications', $queries);
            $this->assertStringNotContainsString('workflow_steps', $queries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_dashboard_displays_accurate_menunggu_tindakan_for_verifier_and_signer(): void
    {
        $unit = Unit::create(['nama' => 'Direktorat', 'kode' => 'DIR', 'singkatan' => 'DIR', 'urutan' => 1]);

        $pengusul = User::create([
            'is_active' => true,
            'name' => 'Pengusul User',
            'email' => 'pengusul@test.com',
            'password' => bcrypt('password'),
            'unit_id' => $unit->id,
        ]);

        $signerUser = User::create([
            'is_active' => true,
            'name' => 'Direktur User',
            'email' => 'direktur@test.com',
            'password' => bcrypt('password'),
            'unit_id' => $unit->id,
        ]);
        $signerUser->assignRole('penandatangan');

        $docType = DocumentType::create([
            'nama' => 'Kebijakan',
            'kode' => 'KBJ',
            'singkatan' => 'SK',
            'deskripsi' => 'SK Dir',
            'format_nomor' => '{urut}/SK/{tahun}',
            'level_verifikasi' => 1,
            'urutan' => 1,
        ]);

        $wf = WorkflowTemplate::create([
            'nama' => 'WF Kebijakan',
            'document_type_id' => $docType->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        WorkflowStep::create([
            'workflow_template_id' => $wf->id,
            'urutan' => 1,
            'nama_tahap' => 'TTD Direktur',
            'tipe' => 'penandatangan',
            'role_nama' => 'penandatangan',
            'sla_hari_kerja' => 2,
        ]);

        // Create 2 documents waiting for signature
        Document::create([
            'judul' => 'Dokumen TTD 1',
            'document_type_id' => $docType->id,
            'unit_id' => $unit->id,
            'pengusul_id' => $pengusul->id,
            'workflow_template_id' => $wf->id,
            'status' => Document::STATUS_MENUNGGU_TTD,
        ]);

        Document::create([
            'judul' => 'Dokumen TTD 2',
            'document_type_id' => $docType->id,
            'unit_id' => $unit->id,
            'pengusul_id' => $pengusul->id,
            'workflow_template_id' => $wf->id,
            'status' => Document::STATUS_MENUNGGU_TTD,
        ]);

        $response = $this->actingAs($signerUser)->get('/');

        $response->assertStatus(200);
        $response->assertSee('Perlu Tindakan Saya');
        $response->assertSee('Dokumen TTD 1');
        $response->assertSee('Dokumen TTD 2');

        $stats = $response->viewData('stats');
        $this->assertEquals(2, $stats['menunggu_tindakan']);
        $this->assertEquals(2, $stats['menunggu_ttd']);
        $this->assertEquals(0, $stats['menunggu_verifikasi']);
    }

    public function test_dashboard_combines_verification_and_ttd_for_user_with_both_roles(): void
    {
        $unit = Unit::create(['nama' => 'Direktorat', 'kode' => 'DIR', 'singkatan' => 'DIR', 'urutan' => 1]);

        $pengusul = User::create([
            'is_active' => true,
            'name' => 'Pengusul User',
            'email' => 'pengusul2@test.com',
            'password' => bcrypt('password'),
            'unit_id' => $unit->id,
        ]);

        $multiRoleUser = User::create([
            'is_active' => true,
            'name' => 'Pejabat Multi Role',
            'email' => 'pejabat@test.com',
            'password' => bcrypt('password'),
            'unit_id' => $unit->id,
        ]);
        $multiRoleUser->assignRole('verifikator', 'penandatangan');

        $docType = DocumentType::create([
            'nama' => 'Pedoman',
            'kode' => 'PED',
            'singkatan' => 'PED',
            'deskripsi' => 'Pedoman Pelayanan',
            'format_nomor' => '{urut}/PED/{tahun}',
            'level_verifikasi' => 1,
            'urutan' => 1,
        ]);

        $wf = WorkflowTemplate::create([
            'nama' => 'WF Pedoman',
            'document_type_id' => $docType->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $verificationStep = WorkflowStep::create([
            'workflow_template_id' => $wf->id,
            'urutan' => 1,
            'nama_tahap' => 'Verifikasi',
            'tipe' => 'verifikasi',
            'role_nama' => 'verifikator',
            'sla_hari_kerja' => 2,
        ]);

        WorkflowStep::create([
            'workflow_template_id' => $wf->id,
            'urutan' => 2,
            'nama_tahap' => 'TTD',
            'tipe' => 'penandatangan',
            'role_nama' => 'penandatangan',
            'sla_hari_kerja' => 2,
        ]);

        // 1 Document in verification assigned to multiRoleUser
        $docVerif = Document::create([
            'judul' => 'Dokumen Perlu Verifikasi',
            'document_type_id' => $docType->id,
            'unit_id' => $unit->id,
            'pengusul_id' => $pengusul->id,
            'workflow_template_id' => $wf->id,
            'status' => Document::STATUS_VERIFIKASI,
            'current_step' => 1,
        ]);

        $version = DocumentVersion::create([
            'document_id' => $docVerif->id,
            'versi' => 1,
            'file_path' => 'documents/test.docx',
            'file_name' => 'test.docx',
            'uploaded_by' => $pengusul->id,
            'is_current' => true,
        ]);

        DocumentVerification::create([
            'document_id' => $docVerif->id,
            'document_version_id' => $version->id,
            'workflow_step_id' => $verificationStep->id,
            'verifikator_id' => $multiRoleUser->id,
            'level' => 1,
            'status' => DocumentVerification::STATUS_MENUNGGU,
            'batas_waktu' => now()->addDays(2),
        ]);

        // 1 Document in signature
        Document::create([
            'judul' => 'Dokumen Perlu TTD',
            'document_type_id' => $docType->id,
            'unit_id' => $unit->id,
            'pengusul_id' => $pengusul->id,
            'workflow_template_id' => $wf->id,
            'status' => Document::STATUS_MENUNGGU_TTD,
        ]);

        $response = $this->actingAs($multiRoleUser)->get('/');

        $response->assertStatus(200);
        $stats = $response->viewData('stats');

        $this->assertEquals(2, $stats['menunggu_tindakan']);
        $this->assertEquals(1, $stats['menunggu_verifikasi']);
        $this->assertEquals(1, $stats['menunggu_ttd']);
    }

    public function test_unauthorized_user_cannot_access_ttd_document_for_other_roles(): void
    {
        $unit = Unit::create(['nama' => 'Direktorat', 'kode' => 'DIR', 'singkatan' => 'DIR', 'urutan' => 1]);

        $pengusul = User::create([
            'is_active' => true,
            'name' => 'Pengusul User',
            'email' => 'pengusul3@test.com',
            'password' => bcrypt('password'),
            'unit_id' => $unit->id,
        ]);

        // Create a custom role 'wadir' that also has ttd permission
        $roleWadir = Role::create(['name' => 'wadir', 'guard_name' => 'web']);
        $roleWadir->givePermissionTo('dokumen.tanda_tangan');

        $wadirUser = User::create([
            'is_active' => true,
            'name' => 'Wadir User',
            'email' => 'wadir@test.com',
            'password' => bcrypt('password'),
            'unit_id' => $unit->id,
        ]);
        $wadirUser->assignRole('wadir');

        $docType = DocumentType::create([
            'nama' => 'SK',
            'kode' => 'SK',
            'singkatan' => 'SK',
            'deskripsi' => 'SK Direktur',
            'format_nomor' => '{urut}/SK/{tahun}',
            'level_verifikasi' => 1,
            'urutan' => 1,
        ]);

        $wf = WorkflowTemplate::create([
            'nama' => 'WF SK Direktur',
            'document_type_id' => $docType->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        WorkflowStep::create([
            'workflow_template_id' => $wf->id,
            'urutan' => 1,
            'nama_tahap' => 'TTD Direktur Saja',
            'tipe' => 'penandatangan',
            'role_nama' => 'penandatangan', // Requires 'penandatangan' role, NOT 'wadir'
            'sla_hari_kerja' => 2,
        ]);

        $docTtd = Document::create([
            'judul' => 'Dokumen Khusus Direktur',
            'document_type_id' => $docType->id,
            'unit_id' => $unit->id,
            'pengusul_id' => $pengusul->id,
            'workflow_template_id' => $wf->id,
            'status' => Document::STATUS_MENUNGGU_TTD,
        ]);

        // Wadir should not see it in index queue
        $responseIndex = $this->actingAs($wadirUser)->get(route('ttd.index'));
        $responseIndex->assertStatus(200);
        $responseIndex->assertDontSee('Dokumen Khusus Direktur');

        // Wadir should be forbidden from accessing the show page
        $responseShow = $this->actingAs($wadirUser)->get(route('ttd.show', $docTtd));
        $responseShow->assertStatus(403);
    }
}
