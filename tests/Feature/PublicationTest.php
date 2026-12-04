<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PublicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_publisher_can_search_all_publication_sections_and_keep_filters_in_pagination(): void
    {
        $unit = Unit::create(['nama' => 'Instalasi Farmasi', 'kode' => 'FAR']);
        $other = Unit::create(['nama' => 'Radiologi', 'kode' => 'RAD']);
        $publisher = $this->publisher($unit);
        $type = $this->documentType();
        foreach (range(1, 11) as $number) {
            $this->document('Panduan Farmasi '.$number, $publisher, $unit, $type, Document::STATUS_DITANDATANGANI);
        }
        $this->document('SPO Penyimpanan Obat', $publisher, $unit, $type, Document::STATUS_DIPUBLIKASIKAN)
            ->update(['nomor_surat' => '01/FAR/2026']);
        $this->document('Panduan Obat Lama', $publisher, $unit, $type, Document::STATUS_DITARIK);
        $this->document('SPO Radiologi', $publisher, $other, $type, Document::STATUS_DIPUBLIKASIKAN);
        $this->document('Lampiran 100% Final', $publisher, $other, $type, Document::STATUS_DIPUBLIKASIKAN);

        $headers = ['X-Publication-Fragment' => 'results'];
        $ordinaryUser = User::factory()->create(['unit_id' => $unit->id]);
        $this->actingAs($ordinaryUser)->get(route('publikasi.index'), $headers)->assertForbidden();
        $this->actingAs($publisher)->get(route('publikasi.index'))
            ->assertOk()
            ->assertSee('Cari dokumen')
            ->assertSee('Tingkat Visibilitas / Hak Akses');

        $this->get(route('publikasi.index', ['search' => 'Instalasi Farmasi']), $headers)
            ->assertOk()
            ->assertViewIs('publikasi.results')
            ->assertViewHas('siapPublikasi', fn ($documents) => $documents->total() === 11)
            ->assertSee('search=Instalasi%20Farmasi')
            ->assertSee('page=2')
            ->assertSee('SPO Penyimpanan Obat')
            ->assertSee('Panduan Obat Lama')
            ->assertDontSee('SPO Radiologi')
            ->assertDontSee('data-publication-dialog', false);
        $this->get(route('publikasi.index', ['search' => '01/FAR/2026']), $headers)
            ->assertOk()->assertSee('SPO Penyimpanan Obat')->assertDontSee('Panduan Obat Lama');
        $this->get(route('publikasi.index', ['search' => '%']), $headers)
            ->assertOk()->assertSee('Lampiran 100% Final')->assertDontSee('SPO Penyimpanan Obat');
    }

    public function test_confidential_documents_require_confirmation_before_initial_or_repeat_internal_publication(): void
    {
        Notification::fake();
        $unit = Unit::create(['nama' => 'Farmasi', 'kode' => 'FAR']);
        $publisher = $this->publisher($unit);
        $document = $this->document('Dokumen Rahasia', $publisher, $unit, $this->documentType(), Document::STATUS_DITANDATANGANI);
        $document->update(['is_rahasia' => true, 'visibility_scope' => 'terbatas']);

        $this->actingAs($publisher)->postJson(route('publikasi.publikasi', $document), ['visibility_scope' => 'internal'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirm_internal');
        $this->assertSame(Document::STATUS_DITANDATANGANI, $document->fresh()->status);

        $this->post(route('publikasi.publikasi', $document), ['visibility_scope' => 'internal', 'confirm_internal' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('internal', $document->fresh()->visibility_scope);
        $this->post(route('publikasi.unpublish', $document), ['alasan_penarikan' => 'Peninjauan ulang'])->assertRedirect();

        $this->postJson(route('publikasi.republish', $document), [
            'visibility_scope' => 'internal', 'confirm_internal' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('confirm_internal');
        $this->assertSame(Document::STATUS_DITARIK, $document->fresh()->status);
        $this->post(route('publikasi.republish', $document), ['visibility_scope' => 'terbatas'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('terbatas', $document->fresh()->visibility_scope);
    }

    public function test_published_search_leaves_other_sections_unfiltered_and_returns_only_the_published_fragment(): void
    {
        $unit = Unit::create(['nama' => 'Farmasi', 'kode' => 'FAR']);
        $publisher = $this->publisher($unit);
        $type = $this->documentType();
        for ($number = 1; $number <= 11; $number++) {
            $this->document('SPO Obat '.$number, $publisher, $unit, $type, Document::STATUS_DIPUBLIKASIKAN);
        }
        $this->document('Tata Cara Sterilisasi', $publisher, $unit, $type, Document::STATUS_DIPUBLIKASIKAN);
        $this->document('Panduan Siap Terbit', $publisher, $unit, $type, Document::STATUS_DITANDATANGANI);
        $this->document('Panduan Sudah Ditarik', $publisher, $unit, $type, Document::STATUS_DITARIK);

        $url = route('publikasi.index', ['published_search' => 'Obat']);
        $this->actingAs($publisher)->get($url)
            ->assertOk()
            ->assertSee('name="published_search"', false)
            ->assertSee('Panduan Siap Terbit')
            ->assertSee('Panduan Sudah Ditarik')
            ->assertDontSee('<strong>Tata Cara Sterilisasi</strong>', false);

        $headers = ['X-Publication-Fragment' => 'published'];
        $this->get($url, $headers)
            ->assertOk()
            ->assertViewIs('publikasi.section-results')
            ->assertSee('11 dokumen')
            ->assertSee('published_search=Obat')
            ->assertSee('published_page=2')
            ->assertDontSee('Panduan Siap Terbit')
            ->assertDontSee('Panduan Sudah Ditarik');

        $this->get(route('publikasi.index', ['search' => 'Sterilisasi', 'published_search' => 'Obat']), $headers)
            ->assertOk()->assertSee('0 dokumen');
    }

    public function test_republication_lists_the_last_saved_destinations_including_inactive_units(): void
    {
        $unit = Unit::create(['nama' => 'Farmasi', 'kode' => 'FAR']);
        $destination = Unit::create(['nama' => 'Radiologi', 'kode' => 'RAD']);
        $inactive = Unit::create(['nama' => 'Instalasi Lama', 'kode' => 'OLD', 'is_active' => false]);
        $publisher = $this->publisher($unit);
        $document = $this->document('Panduan Lama', $publisher, $unit, $this->documentType(), Document::STATUS_DITARIK);
        $document->update(['visibility_scope' => 'unit']);
        $document->distributions()->createMany([
            ['unit_id' => $destination->id], ['unit_id' => $inactive->id],
        ]);

        $this->actingAs($publisher)->get(route('publikasi.index', ['search' => 'Panduan']), ['X-Publication-Fragment' => 'results'])
            ->assertOk()
            ->assertSee('data-scope="unit"', false)
            ->assertSee('Instalasi Lama')
            ->assertViewHas('ditarik', fn ($documents) => $documents->first()->distributions->pluck('unit_id')->sort()->values()->all()
                === [$destination->id, $inactive->id]);

        $this->post(route('publikasi.republish', $document), [
            'visibility_scope' => 'unit', 'unit_ids' => [$destination->id, $inactive->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_DIPUBLIKASIKAN, $document->fresh()->status);
        $this->assertEqualsCanonicalizing([$destination->id, $inactive->id], $document->distributions()->pluck('unit_id')->all());
    }

    private function publisher(Unit $unit): User
    {
        $permission = Permission::create(['name' => 'dokumen.publikasi']);
        $role = Role::create(['name' => 'publikator']);
        $role->givePermissionTo($permission);

        return User::factory()->create(['unit_id' => $unit->id, 'is_active' => true])->assignRole($role);
    }

    private function documentType(): DocumentType
    {
        return DocumentType::create([
            'nama' => 'Panduan', 'kode' => 'PAD', 'singkatan' => 'PAD',
            'format_nomor' => '{urut}/PAD/{tahun}', 'urutan' => 1,
        ]);
    }

    private function document(string $title, User $proposer, Unit $unit, DocumentType $type, string $status): Document
    {
        return Document::create([
            'judul' => $title,
            'pengusul_id' => $proposer->id,
            'unit_id' => $unit->id,
            'document_type_id' => $type->id,
            'status' => $status,
        ]);
    }
}
