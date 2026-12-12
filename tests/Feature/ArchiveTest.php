<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentDistribution;
use App\Models\DocumentSignature;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ArchiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_any_authenticated_user_can_browse_archives_with_the_same_visibility_on_detail_and_ajax(): void
    {
        $ownerUnit = Unit::create(['nama' => 'Farmasi', 'kode' => 'FAR']);
        $viewerUnit = Unit::create(['nama' => 'Radiologi', 'kode' => 'RAD']);
        $owner = User::factory()->create(['unit_id' => $ownerUnit->id]);
        $viewer = User::factory()->create(['unit_id' => $viewerUnit->id]);
        $type = $this->documentType();

        $internal = $this->makeDocument('Pedoman Internal Rumah Sakit', $owner, $ownerUnit, $type);
        $internal->update(['is_rahasia' => true]);
        $restricted = $this->makeDocument('Pedoman Terbatas Farmasi', $owner, $ownerUnit, $type, 'terbatas');
        $distributed = $this->makeDocument('Pedoman Bersama Radiologi', $owner, $ownerUnit, $type, 'unit', Document::STATUS_DIARSIPKAN);
        $unitOnly = $this->makeDocument('Pedoman Khusus Farmasi', $owner, $ownerUnit, $type, 'unit');
        $draft = $this->makeDocument('Pedoman Masih Draft', $owner, $ownerUnit, $type, 'internal', Document::STATUS_DRAFT);
        $withdrawn = $this->makeDocument('Pedoman Sudah Ditarik', $owner, $ownerUnit, $type, 'internal', Document::STATUS_DITARIK);
        DocumentDistribution::create(['document_id' => $distributed->id, 'unit_id' => $viewerUnit->id]);

        $headers = ['X-Archive-Fragment' => 'results'];
        $this->get(route('arsip.index'), $headers)->assertRedirect(route('login'));
        $this->actingAs($viewer)->get(route('arsip.index'))
            ->assertOk()
            ->assertDontSee('Dokumen per Unit')
            ->assertSee('id="archive-unit-'.$ownerUnit->id.'">Farmasi</h2>', false)
            ->assertSee($internal->judul)
            ->assertSee($distributed->judul)
            ->assertDontSee($restricted->judul)
            ->assertDontSee($unitOnly->judul);

        $this->get(route('arsip.index', ['search' => 'Pedoman']), $headers)
            ->assertOk()
            ->assertViewIs('arsip.results')
            ->assertSeeText('2 dokumen')
            ->assertSee('<dt>Akses / Visibilitas</dt>', false)
            ->assertSee('>Publik Internal RS</span>', false)
            ->assertSee('>Unit Terkait</span>', false)
            ->assertDontSee($restricted->judul)
            ->assertDontSee($draft->judul)
            ->assertDontSee($withdrawn->judul)
            ->assertDontSee('data-live-filters', false);
        $this->get(route('arsip.show', $internal))->assertOk()->assertSee('>Publik Internal RS</span>', false);
        $this->get(route('arsip.show', $distributed))->assertOk()->assertSee('>Unit Terkait</span>', false);
        foreach ([$restricted, $unitOnly, $draft, $withdrawn] as $document) {
            $this->get(route('arsip.show', $document))->assertForbidden();
        }
        $this->actingAs($owner)->get(route('arsip.show', $restricted))->assertOk()->assertSee('>Terbatas / Rahasia</span>', false);
    }

    public function test_archives_group_matching_units_and_paginate_with_live_filters(): void
    {
        $unit = Unit::create(['nama' => 'Instalasi Kebidanan dan Kandungan', 'kode' => 'IKK']);
        $legacy = Unit::create(['nama' => 'Instalasi Kandungan dan Kebidanan', 'kode' => 'BID', 'is_active' => false]);
        $other = Unit::create(['nama' => 'Instalasi Kardiologi', 'kode' => 'KAR']);
        $user = User::factory()->create(['unit_id' => $unit->id]);
        $type = $this->documentType();
        $otherType = DocumentType::create([
            'nama' => 'Kebijakan', 'kode' => 'KBJ', 'singkatan' => 'KBJ',
            'format_nomor' => '{urut}/KBJ/{tahun}', 'urutan' => 2,
        ]);

        for ($day = 1; $day <= 16; $day++) {
            $this->makeDocument('Pelayanan '.sprintf('%02d', $day), $user, $day % 2 ? $unit : $legacy, $type)
                ->update(['tanggal_surat' => sprintf('2026-11-%02d', $day)]);
        }
        $this->makeDocument('Pelayanan Kardiologi', $user, $other, $type);
        $this->makeDocument('Pelayanan Tahun Lama', $user, $unit, $type)->update(['tanggal_surat' => '2025-12-01']);
        $this->makeDocument('Pelayanan Jenis Lain', $user, $unit, $otherType);
        $legacyOwner = User::factory()->create(['unit_id' => $legacy->id]);
        $this->makeDocument('Pelayanan Terbatas Unit Lama', $legacyOwner, $legacy, $type, 'terbatas');

        $this->actingAs($user)->get(route('arsip.index'))
            ->assertOk()
            ->assertViewHas('units', fn ($units) => $units->count() === 2)
            ->assertViewHas('groups', fn ($groups) => $groups->keys()->all() === [$other->id, $unit->id]);

        $query = ['unit_id' => $legacy->id, 'document_type_id' => $type->id, 'search' => 'Pelayanan', 'tahun' => 2026];
        $headers = ['X-Archive-Fragment' => 'results'];
        $this->get(route('arsip.index', ['tab' => 'folder']), $headers)
            ->assertOk()->assertSee('18 dokumen')->assertSee('Instalasi Kardiologi')
            ->assertDontSee('Pelayanan 01')->assertDontSee('page=2');
        $this->get(route('arsip.index', ['tab' => 'folder'] + $query), $headers)
            ->assertOk()->assertSeeText('16 dokumen')->assertSee('Semua unit')
            ->assertSee($type->nama)->assertSee('Pelayanan 16')->assertSee('tab=folder')
            ->assertDontSee('Pelayanan Terbatas Unit Lama')->assertDontSee('Pelayanan Kardiologi');

        $this->get(route('arsip.index', $query), $headers)
            ->assertOk()
            ->assertSeeText('16 dokumen')
            ->assertSee('data-unit-id="'.$unit->id.'"', false)
            ->assertSee('Pelayanan 16')
            ->assertSee('Pelayanan 15')
            ->assertSee('page=2')
            ->assertDontSee('Pelayanan Kardiologi')
            ->assertDontSee('Pelayanan Terbatas Unit Lama')
            ->assertDontSee('Pelayanan Tahun Lama')
            ->assertDontSee('Pelayanan Jenis Lain');
        $this->get(route('arsip.index', $query + ['page' => 2]), $headers)
            ->assertOk()
            ->assertSee('Pelayanan 01')
            ->assertDontSee('Pelayanan 16');
    }

    public function test_archive_signature_badges_use_a_sql_server_compatible_projection(): void
    {
        $unit = Unit::create(['nama' => 'Farmasi', 'kode' => 'FAR']);
        $user = User::factory()->create(['unit_id' => $unit->id]);
        $type = $this->documentType();
        $signed = $this->makeDocument('Pedoman Disahkan', $user, $unit, $type);
        $this->makeDocument('Pedoman Tanpa Bukti', $user, $unit, $type);
        $version = DocumentVersion::create([
            'document_id' => $signed->id, 'versi' => 1, 'file_path' => 'dokumen/pedoman.docx',
            'file_name' => 'pedoman.docx', 'uploaded_by' => $user->id, 'is_current' => true,
        ]);
        DocumentSignature::create([
            'document_id' => $signed->id, 'document_version_id' => $version->id,
            'penandatangan_id' => $user->id, 'hash_dokumen' => str_repeat('a', 64),
            'qr_token' => 'archive-signature-test', 'ditandatangani_at' => now(),
        ]);

        DB::enableQueryLog();
        try {
            $response = $this->actingAs($user)->get(route('arsip.index'), ['X-Archive-Fragment' => 'results'])
                ->assertOk()
                ->assertDontSee('Disahkan internal')
                ->assertSee('Bukti pengesahan belum tercatat');
            $this->assertMatchesRegularExpression('/class="archive-signature archive-signature-valid">\s*Disahkan\s*<\/span>/', $response->getContent());

            $flags = $response->viewData('documents')->getCollection()->pluck('signature_exists', 'judul');
            $this->assertSame(1, (int) $flags['Pedoman Disahkan']);
            $this->assertSame(0, (int) $flags['Pedoman Tanpa Bukti']);

            $sql = collect(DB::getQueryLog())->pluck('query')->first(fn ($sql) => str_contains($sql, 'signature_exists'));
            $this->assertMatchesRegularExpression('/case\s+when\s+exists\b.+then\s+1\s+else\s+0\s+end\s+as\s+signature_exists/is', $sql);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function documentType(): DocumentType
    {
        return DocumentType::create([
            'nama' => 'Pedoman', 'kode' => 'PED', 'singkatan' => 'PED',
            'format_nomor' => '{urut}/PED/{tahun}', 'urutan' => 1,
        ]);
    }

    private function makeDocument(
        string $title, User $owner, Unit $unit, DocumentType $type,
        string $visibility = 'internal', string $status = Document::STATUS_DIPUBLIKASIKAN,
    ): Document {
        return Document::create([
            'judul' => $title,
            'pengusul_id' => $owner->id,
            'unit_id' => $unit->id,
            'document_type_id' => $type->id,
            'status' => $status,
            'visibility_scope' => $visibility,
            'tanggal_surat' => '2026-11-30',
        ]);
    }
}
