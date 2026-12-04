<?php

namespace App\Http\Controllers;

use App\Models\DocumentType;
use App\Models\DocumentVerification;
use App\Services\DocumentService;
use App\Services\UnitDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class VerifikasiController extends Controller
{
    protected DocumentService $documentService;

    public function __construct(DocumentService $documentService)
    {
        $this->documentService = $documentService;
    }

    private const HISTORY_STATUSES = [
        DocumentVerification::STATUS_DISETUJUI => 'Disetujui',
        DocumentVerification::STATUS_REVISI => 'Minta Revisi',
        DocumentVerification::STATUS_DIKEMBALIKAN => 'Ke Level Sebelumnya',
        DocumentVerification::STATUS_DIBATALKAN => 'Penugasan Ditutup',
        DocumentVerification::STATUS_DITOLAK => 'Ditolak',
    ];

    public function index(Request $request, UnitDirectory $directory)
    {
        $user = $request->user();
        $pejabatIds = [$user->id];
        if ($delegation = $user->activeDelegation()) {
            $pejabatIds[] = $delegation->pejabat_id;
        }

        $fragment = $request->header('X-Verification-Fragment');
        $loadQueue = $fragment !== 'history';
        $loadHistory = $fragment !== 'queue';
        $fullPage = $loadQueue && $loadHistory;
        $needsUnits = $fullPage
            || ($loadQueue && $request->integer('unit_id') > 0)
            || ($loadHistory && $request->integer('riwayat_unit_id') > 0);
        $units = $needsUnits ? $directory->groups() : collect();
        $queueFilters = $this->filters($request, '', $units);
        $historyFilters = $this->filters($request, 'riwayat_', $units);
        $sort = $request->query('sort') === 'terdahulu' ? 'terdahulu' : 'terbaru';
        $requestedStatus = $request->string('riwayat_status')->toString();
        $historyStatus = isset(self::HISTORY_STATUSES[$requestedStatus]) ? $requestedStatus : '';

        $queueParams = $queueFilters['params'] + ($sort === 'terdahulu' ? ['sort' => $sort] : []);
        $historyParams = $historyFilters['params'] + ($historyStatus !== '' ? ['riwayat_status' => $historyStatus] : []);
        $params = $queueParams + $historyParams;
        $queuePage = $request->integer('page');
        $historyPage = $request->integer('riwayat_page');
        $data = compact('queueFilters', 'historyFilters', 'sort', 'historyStatus', 'queueParams', 'historyParams', 'queuePage', 'historyPage');

        if ($loadQueue) {
            $query = DocumentVerification::actionable((int) $user->id)
                ->whereIn('document_verifications.verifikator_id', $pejabatIds)
                ->join('documents as submissions', 'submissions.id', '=', 'document_verifications.document_id')
                ->select('document_verifications.*')
                ->with(['document.documentType', 'document.pengusul', 'document.unit']);
            $this->filterDocuments($query, $queueFilters);
            $direction = $sort === 'terdahulu' ? 'asc' : 'desc';
            $data['antrian'] = $query
                ->orderByRaw("COALESCE(submissions.diajukan_at, document_verifications.created_at) {$direction}")
                ->orderBy('document_verifications.id', $direction)
                ->paginate(10)
                ->appends($params + ($historyPage > 1 ? ['riwayat_page' => $historyPage] : []));
        }

        if ($loadHistory) {
            $query = DocumentVerification::whereIn('verifikator_id', $pejabatIds)
                ->where('status', '!=', DocumentVerification::STATUS_MENUNGGU)
                ->with([
                    'document.documentType', 'document.pengusul', 'document.unit',
                    'verifikator', 'decisionMaker',
                    'closingDecision.verifikator', 'closingDecision.decisionMaker',
                ]);
            $this->filterDocuments($query, $historyFilters);
            $data['riwayat'] = $query->when($historyStatus !== '', fn (Builder $query) => $query->where('status', $historyStatus))
                ->orderByRaw('COALESCE(document_verifications.direspon_at, document_verifications.direset_at, document_verifications.created_at) DESC')
                ->orderByDesc('id')
                ->paginate(10, ['*'], 'riwayat_page')
                ->appends($params + ($queuePage > 1 ? ['page' => $queuePage] : []));
        }

        if ($fullPage) {
            $data['documentTypes'] = DocumentType::orderBy('nama')->get(['id', 'nama']);
            $data['units'] = $units;
            $data['historyStatuses'] = self::HISTORY_STATUSES;
        }

        $view = match ($fragment) {
            'queue' => 'verifikasi.queue-results',
            'history' => 'verifikasi.history-results',
            default => 'verifikasi.index',
        };
        $response = response()->view($view, $data, 200, ['Cache-Control' => 'private, no-store']);
        $response->setVary('X-Verification-Fragment', false);

        return $response;
    }

    private function filters(Request $request, string $prefix, Collection $units): array
    {
        $type = max(0, $request->integer($prefix.'document_type_id'));
        $unitId = max(0, $request->integer($prefix.'unit_id'));
        $unit = $unitId ? $units->first(fn ($group) => $group['ids']->contains($unitId)) : null;
        $search = Str::limit(trim($request->string($prefix.'search')->toString()), 200, '');
        $unitIds = $unit['ids'] ?? ($unitId ? [$unitId] : []);
        $params = array_filter([
            $prefix.'document_type_id' => $type,
            $prefix.'unit_id' => $unit['id'] ?? $unitId,
            $prefix.'search' => $search,
        ], fn ($value) => $value !== 0 && $value !== '');

        return compact('type', 'unitIds', 'search', 'params');
    }

    private function filterDocuments(Builder $query, array $filters): void
    {
        if ($filters['params'] === []) {
            return;
        }

        $query->whereHas('document', function (Builder $document) use ($filters) {
            if ($filters['type']) {
                $document->where('document_type_id', $filters['type']);
            }
            if (count($filters['unitIds'])) {
                $document->whereIn('unit_id', $filters['unitIds']);
            }
            if ($filters['search'] !== '') {
                $keyword = '%'.strtr($filters['search'], ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']).'%';
                $document->where(fn (Builder $match) => $match
                    ->whereRaw("judul LIKE ? ESCAPE '!'", [$keyword])
                    ->orWhereRaw("nomor_surat LIKE ? ESCAPE '!'", [$keyword])
                    ->orWhereHas('pengusul', fn (Builder $proposer) => $proposer->whereRaw("name LIKE ? ESCAPE '!'", [$keyword])));
            }
        });
    }

    public function show(DocumentVerification $verification)
    {
        $this->checkAccess($verification);

        $verification->load([
            'reopenedFrom', 'workflowStep', 'verifikator', 'decisionMaker',
            'closingDecision.verifikator', 'closingDecision.decisionMaker',
            'document.documentType', 'document.unit', 'document.pengusul', 'document.currentVersion',
            'document.versions.uploader', 'document.verifications.verifikator', 'document.verifications.version',
        ]);

        return response()->view('verifikasi.show', compact('verification'))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function setujui(Request $request, DocumentVerification $verification)
    {
        $this->checkAccess($verification);

        $request->validate([
            'catatan' => 'nullable|string|max:1000',
        ]);

        $this->documentService->setujui($verification, $request->catatan);

        return redirect()->route('verifikasi.index')->with('success', 'Dokumen berhasil disetujui.');
    }

    public function mintaRevisi(Request $request, DocumentVerification $verification)
    {
        $this->checkAccess($verification);

        $request->validate([
            'catatan' => 'required|string|max:1000',
        ]);

        $this->documentService->mintaRevisi($verification, $request->catatan);

        return redirect()->route('verifikasi.index')->with('success', 'Catatan revisi berhasil dikirim ke pengusul.');
    }

    public function teruskanBawah(Request $request, DocumentVerification $verification)
    {
        $this->checkAccess($verification);

        $request->validate([
            'catatan' => 'required|string|max:1000',
        ]);

        $this->documentService->turunkanKeVerifikatorBawah($verification, $request->catatan);

        return redirect()->route('verifikasi.index')->with('success', 'Dokumen berhasil dikembalikan ke verifikator tingkat sebelumnya.');
    }

    /** Cek hak akses aksi: hanya pemilik tiket atau Plt/Plh aktifnya. */
    private function checkAccess(DocumentVerification $verification): void
    {
        $user = auth()->user();

        $isDirectVerifikator = $verification->verifikator_id === $user->id;
        $isDelegate = $user->activeDelegation() && $user->activeDelegation()->pejabat_id === $verification->verifikator_id;

        abort_unless(
            $isDirectVerifikator || $isDelegate,
            403,
            'Anda tidak memiliki wewenang untuk memverifikasi dokumen ini.'
        );
    }
}
