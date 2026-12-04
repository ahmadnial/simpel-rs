<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Unit;
use App\Services\DocumentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PublikasiController extends Controller
{
    protected DocumentService $documentService;

    public function __construct(DocumentService $documentService)
    {
        $this->documentService = $documentService;
    }

    public function index(Request $request)
    {
        $search = Str::limit(trim($request->string('search')->toString()), 200, '');
        $publishedSearch = Str::limit(trim($request->string('published_search')->toString()), 200, '');
        $fragment = $request->header('X-Publication-Fragment');
        $filters = array_filter(['search' => $search, 'published_search' => $publishedSearch], fn ($value) => $value !== '');
        $query = Document::query()->with(['documentType:id,singkatan', 'unit:id,nama', 'pengusul:id,name']);
        $this->filterDocuments($query, $search);
        $publishedQuery = (clone $query)->where('status', Document::STATUS_DIPUBLIKASIKAN);
        $this->filterDocuments($publishedQuery, $publishedSearch);
        $dipublikasikan = $publishedQuery->withCount('distributions')->latest('dipublikasikan_at')->orderByDesc('id')
            ->paginate(10, ['*'], 'published_page')->appends($filters + array_filter([
                'page' => $request->integer('page'),
                'withdrawn_page' => $request->integer('withdrawn_page'),
            ], fn ($page) => $page > 1));

        if ($fragment === 'published') {
            return $this->publicationView('publikasi.section-results', [
                'state' => 'published',
                'documents' => $dipublikasikan,
                'hasSearch' => $filters !== [],
                'empty' => 'Belum ada dokumen yang dipublikasikan.',
            ]);
        }

        $siapPublikasi = (clone $query)->where('status', Document::STATUS_DITANDATANGANI)
            ->latest('ditandatangani_at')->orderByDesc('id')
            ->paginate(10)->appends($filters);
        $ditarik = $query->where('status', Document::STATUS_DITARIK)
            ->with(['penggantiDocument:id,nomor_surat', 'distributions.unit:id,nama,kode,is_active'])
            ->latest('ditarik_at')->orderByDesc('id')
            ->paginate(10, ['*'], 'withdrawn_page')->appends($filters);

        $data = compact('search', 'publishedSearch', 'siapPublikasi', 'dipublikasikan', 'ditarik');
        $partial = $fragment === 'results';
        if (! $partial) {
            $data['units'] = Unit::active()->orderBy('nama')->get(['id', 'nama', 'kode']);
            $data['dokumenPengganti'] = Document::whereIn('status', [
                Document::STATUS_DITANDATANGANI, Document::STATUS_DIPUBLIKASIKAN,
            ])->latest()->get(['id', 'nomor_surat', 'judul']);
        }

        return $this->publicationView($partial ? 'publikasi.results' : 'publikasi.index', $data);
    }

    private function filterDocuments(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $keyword = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']).'%';
        $query->where(fn ($query) => $query
            ->whereRaw("judul LIKE ? ESCAPE '!'", [$keyword])
            ->orWhereRaw("nomor_surat LIKE ? ESCAPE '!'", [$keyword])
            ->orWhereHas('unit', fn ($unit) => $unit->whereRaw("nama LIKE ? ESCAPE '!'", [$keyword])));
    }

    private function publicationView(string $view, array $data)
    {
        $response = response()->view($view, $data, 200, [
            'Cache-Control' => 'private, no-store',
        ]);
        $response->setVary('X-Publication-Fragment', false);

        return $response;
    }

    public function publikasi(Request $request, Document $document)
    {
        $this->documentService->publikasi($document, $this->publicationData($request));

        return back()->with('success', "Dokumen '{$document->nomor_surat}' telah berhasil dipublikasikan.");
    }

    /**
     * Tarik dokumen dari publikasi (unpublish).
     */
    public function unpublish(Request $request, Document $document)
    {
        $validated = $request->validate([
            'alasan_penarikan'      => 'required|string|max:1000',
            'pengganti_document_id' => 'nullable|exists:documents,id',
        ]);

        $this->documentService->unpublish(
            $document,
            $validated['alasan_penarikan'],
            $validated['pengganti_document_id'] ?? null
        );

        return back()->with('success', "Dokumen '{$document->nomor_surat}' telah berhasil ditarik dari publikasi.");
    }

    /**
     * Publikasikan ulang dokumen yang sebelumnya ditarik.
     */
    public function republish(Request $request, Document $document)
    {
        $this->documentService->republish($document, $this->publicationData($request));

        return back()->with('success', "Dokumen '{$document->nomor_surat}' telah berhasil dipublikasikan ulang.");
    }

    private function publicationData(Request $request): array
    {
        return $request->validate([
            'visibility_scope' => 'required|in:terbatas,unit,internal',
            'unit_ids' => 'nullable|array',
            'unit_ids.*' => 'required|integer|distinct|exists:units,id',
            'confirm_internal' => 'sometimes|boolean',
        ], [], [
            'visibility_scope' => 'hak akses',
            'unit_ids' => 'unit tujuan',
            'unit_ids.*' => 'unit tujuan',
            'confirm_internal' => 'konfirmasi perluasan akses',
        ]);
    }
}
