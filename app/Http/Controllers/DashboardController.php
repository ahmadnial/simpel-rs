<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentVerification;
use App\Services\SigningHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Style\Style;
use Rap2hpoutre\FastExcel\FastExcel;
use Rap2hpoutre\FastExcel\SheetCollection;
use RuntimeException;
use Throwable;

class DashboardController extends Controller
{
    public function index(Request $request, SigningHistory $signingHistory)
    {
        $user = $request->user();
        $isSigner = $user->hasRole('penandatangan');
        $fragment = $request->header('X-Dashboard-Fragment');

        if ($fragment === 'signing-documents') {
            abort_unless($isSigner, 403);

            return $this->dashboardView('dashboard.signing-documents', $this->signingDocuments($request, $signingHistory, $user->id));
        }

        $pejabatIds = [$user->id];
        $signerRoles = $user->getRoleNames()->toArray();
        if ($delegated = $user->activeDelegation()) {
            $pejabatIds[] = $delegated->pejabat_id;
            if ($delegated->pejabat) {
                $signerRoles = array_unique(array_merge($signerRoles, $delegated->pejabat->getRoleNames()->toArray()));
            }
        }

        $ownedDocuments = Document::where('pengusul_id', $user->id);
        $startOfMonth = now()->startOfMonth();
        $ownedCounts = (clone $ownedDocuments)
            ->selectRaw('COUNT(*) as total_dokumen')
            ->selectRaw('COUNT(CASE WHEN status = ? THEN 1 END) as draft', [Document::STATUS_DRAFT])
            ->selectRaw('COUNT(CASE WHEN status = ? THEN 1 END) as perlu_revisi', [Document::STATUS_REVISI])
            ->selectRaw(
                'COUNT(CASE WHEN status = ? AND ditandatangani_at >= ? AND ditandatangani_at < ? THEN 1 END) as selesai_bulan_ini',
                [Document::STATUS_DITANDATANGANI, $startOfMonth, $startOfMonth->copy()->addMonth()],
            )
            ->first();

        $dokumenSaya = $isSigner || ! $ownedCounts->total_dokumen ? collect() : (clone $ownedDocuments)
            ->with('documentType')
            ->latest()->take(5)->get();
        $dokumenRevisi = ! $ownedCounts->perlu_revisi ? collect() : (clone $ownedDocuments)
            ->where('status', Document::STATUS_REVISI)
            ->with('documentType')
            ->latest()->take(5)->get();

        $antrianVerifikasiQuery = DocumentVerification::actionable((int) $user->id)
            ->whereIn('verifikator_id', $pejabatIds);
        $antrianTtdQuery = Document::where('status', Document::STATUS_MENUNGGU_TTD)
            ->whereHas('workflowTemplate.steps', fn ($query) => $query
                ->where('tipe', 'penandatangan')->whereIn('role_nama', $signerRoles));

        $totalVerifikasiMenunggu = $antrianVerifikasiQuery->count();
        $totalTtdMenunggu = $antrianTtdQuery->count();

        $antrianVerifikasi = ! $totalVerifikasiMenunggu || ! $user->can('dokumen.verifikasi') ? collect() : $antrianVerifikasiQuery
            ->with(['document.documentType', 'document.pengusul'])
            ->latest()->take(5)->get();
        $antrianTtd = ! $totalTtdMenunggu || ! $user->can('dokumen.tanda_tangan') ? collect() : $antrianTtdQuery
            ->with(['documentType', 'pengusul'])
            ->latest()->take(5)->get();

        $stats = [
            'total_dokumen' => (int) $ownedCounts->total_dokumen,
            'menunggu_tindakan' => $totalVerifikasiMenunggu + $totalTtdMenunggu + (int) $ownedCounts->perlu_revisi,
            'perlu_revisi' => (int) $ownedCounts->perlu_revisi,
            'menunggu_verifikasi' => $totalVerifikasiMenunggu,
            'menunggu_ttd' => $totalTtdMenunggu,
            'draft' => (int) $ownedCounts->draft,
            'selesai_bulan_ini' => (int) $ownedCounts->selesai_bulan_ini,
        ];

        $signingReport = null;
        if ($isSigner) {
            $units = $signingHistory->summariesFor($user->id)->get();
            $signingReport = ['units' => $units] + $this->signingDocuments($request, $signingHistory, $user->id, $units);
        }

        return $this->dashboardView($fragment === 'content' ? 'dashboard.content' : 'dashboard', compact(
            'dokumenSaya', 'dokumenRevisi', 'antrianVerifikasi', 'antrianTtd', 'stats', 'signingReport',
        ));
    }

    private function dashboardView(string $view, array $data)
    {
        $response = response()->view($view, $data, 200, ['Cache-Control' => 'private, no-store']);
        $response->setVary('X-Dashboard-Fragment', false);

        return $response;
    }

    private function signingDocuments(Request $request, SigningHistory $signingHistory, int $userId, ?Collection $units = null): array
    {
        $requestedUnit = $request->integer('rekap_unit');
        $unit = null;
        if ($requestedUnit > 0) {
            $unit = $units === null
                ? $signingHistory->masterUnits()->where('units.id', $requestedUnit)->first()
                : $units->firstWhere('unit_id', $requestedUnit);
        }

        $action = $request->string('rekap_tindakan')->toString();
        $action = isset(SigningHistory::LABELS[$action]) ? $action : null;
        $total = null;
        if ($units !== null) {
            $selectedUnits = $unit ? collect([$unit]) : $units;
            $total = $action ? $selectedUnits->sum($action) : $selectedUnits->sum('signed') + $selectedUnits->sum('returned');
        }

        $documents = $signingHistory->detailsFor($userId)
            ->when($unit, fn ($query) => $query->where('units.id', $unit->unit_id))
            ->when($action, fn ($query) => $query->where('decisions.event_type', $action))
            ->orderByDesc('decisions.event_at')
            ->orderByDesc('decisions.document_id')
            ->orderBy('decisions.event_type')
            ->paginate(6, ['*'], 'rekap_halaman', total: $total)
            ->appends(array_filter(['rekap_unit' => $unit?->unit_id, 'rekap_tindakan' => $action]))
            ->fragment('daftar-keputusan');

        return compact('unit', 'action', 'documents');
    }

    public function exportSigningReport(Request $request, SigningHistory $signingHistory)
    {
        $user = $request->user();
        $documents = $signingHistory->detailsFor($user->id)
            ->orderBy('units.nama')
            ->orderBy('units.id')
            ->orderByDesc('decisions.event_at')
            ->orderByDesc('decisions.document_id')
            ->orderBy('decisions.event_type')
            ->get();

        $asText = fn (string $value) => str_starts_with($value, '=') ? "'".$value : $value;
        $documentsByUnit = $documents->groupBy('unit_id');
        $summary = $signingHistory->masterUnits()->get()->map(function ($unit) use ($user, $asText, $documentsByUnit) {
            $counts = $documentsByUnit->get($unit->unit_id, collect())->countBy('event_type');

            return [
                'Penandatangan' => $asText($user->name),
                'Unit kerja' => $asText($unit->unit_name),
                'Ditandatangani' => $counts->get('signed', 0),
                'Dikembalikan' => $counts->get('returned', 0),
            ];
        });
        $counts = $documents->countBy('event_type');
        $summary->push([
            'Penandatangan' => $asText($user->name),
            'Unit kerja' => 'Total semua unit',
            'Ditandatangani' => $counts->get('signed', 0),
            'Dikembalikan' => $counts->get('returned', 0),
        ]);

        $details = $documents->map(fn ($document) => [
            'Unit kerja' => $asText($document->unit_name),
            'Judul dokumen' => $asText($document->judul),
            'Tindakan' => SigningHistory::LABELS[$document->event_type],
            'Tanggal tindakan terakhir' => $document->event_at ? Carbon::parse($document->event_at)->format('d/m/Y') : '',
        ]);

        $sheets = new SheetCollection(['Rekap per Unit' => $summary, 'Daftar Dokumen' => $details]);
        $export = (new FastExcel($sheets))
            ->headerStyle((new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('334155'))
            ->configureWriterUsing(function ($options) {
                $options->setColumnWidth(32, 1);
                $options->setColumnWidth(54, 2);
                $options->setColumnWidth(26, 3, 4);
            });

        $path = tempnam(sys_get_temp_dir(), 'simpel-rekap-');
        if ($path === false) {
            throw new RuntimeException('Berkas rekap pengesahan tidak dapat dibuat.');
        }

        try {
            $export->export($path);
            clearstatcache(true, $path);

            return response()->download($path, 'rekap-pengesahan-'.now()->format('Y-m-d').'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend();
        } catch (Throwable $exception) {
            unlink($path);

            throw $exception;
        }
    }
}
