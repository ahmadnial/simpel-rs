<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVerification;
use App\Models\SigningCeremony;
use App\Services\DocumentService;
use App\Services\SigningHistory;
use App\Services\SigningOtpService;
use App\Services\UnitDirectory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class TandaTanganController extends Controller
{
    protected DocumentService $documentService;

    public function __construct(
        DocumentService $documentService,
        private readonly SigningOtpService $signingOtpService,
    ) {
        $this->documentService = $documentService;
    }

    public function index(Request $request, SigningHistory $signingHistory, UnitDirectory $directory)
    {
        $user = $request->user();
        $activeTab = $request->string('tab')->toString() === 'riwayat' ? 'riwayat' : 'antrian';
        $partial = $request->header('X-Signing-Fragment') === 'results';
        $requestedUnit = max(0, $request->integer('unit_id'));
        $unitGroups = $requestedUnit || ! $partial ? $directory->groups() : collect();
        $unit = $requestedUnit ? $unitGroups->first(fn ($group) => $group['ids']->contains($requestedUnit)) : null;
        $type = max(0, $request->integer('document_type_id'));
        $search = Str::limit(trim($request->string('search')->toString()), 200, '');
        $filters = array_filter([
            'tab' => $activeTab,
            'document_type_id' => $type,
            'unit_id' => $unit['id'] ?? $requestedUnit,
            'search' => $search,
        ], fn ($value) => $value !== 0 && $value !== '');
        $hasFilters = count($filters) > 1;

        $signerRoles = $user->getRoleNames()->toArray();
        if ($principal = $user->activeDelegation()?->pejabat) {
            $signerRoles = array_unique(array_merge($signerRoles, $principal->getRoleNames()->toArray()));
        }

        $queue = Document::where('status', Document::STATUS_MENUNGGU_TTD)
            ->whereHas('workflowTemplate.steps', fn ($query) => $query
                ->where('tipe', 'penandatangan')->whereIn('role_nama', $signerRoles));
        $historyQuery = $signingHistory->eventsFor($user->id)->select('signing_history.*');

        foreach ([$queue, $historyQuery] as $query) {
            if ($type) {
                $query->where('documents.document_type_id', $type);
            }

            if ($requestedUnit) {
                $query->whereIn('documents.unit_id', $unit['ids'] ?? [$requestedUnit]);
            }

            if ($search !== '') {
                $pattern = '%'.$search.'%';
                $query->where(fn ($query) => $query
                    ->where('documents.judul', 'like', $pattern)
                    ->orWhere('documents.nomor_surat', 'like', $pattern)
                    ->orWhereExists(fn ($proposer) => $proposer->selectRaw('1')->from('users')
                        ->whereColumn('users.id', 'documents.pengusul_id')
                        ->where('users.name', 'like', $pattern)));
            }
        }

        if ($activeTab === 'antrian') {
            $antrian = $queue->with(['documentType', 'unit', 'pengusul'])
                ->latest('documents.created_at')->orderByDesc('documents.id')
                ->paginate(10, ['*'], 'antrian_page')->appends($filters);
            $queueTotal = $antrian->total();
            $historyTotal = $historyQuery->count();
            $data = compact('antrian');
        } else {
            $queueTotal = $queue->count();
            $historyCounts = (clone $historyQuery)->select('signing_history.event_type')
                ->selectRaw('COUNT(*) AS total')
                ->groupBy('signing_history.event_type')
                ->pluck('total', 'event_type');
            $historyTotal = (int) $historyCounts->sum();
            $history = $historyQuery
                ->orderByDesc('signing_history.event_at')
                ->orderByDesc('signing_history.event_id')
                ->orderBy('signing_history.event_type')
                ->paginate(10, ['*'], 'riwayat_page', total: $historyTotal)
                ->appends($filters);

            if ($history->isNotEmpty()) {
                $documents = Document::withTrashed()->with(['documentType', 'unit', 'pengusul', 'signature'])
                    ->whereKey($history->getCollection()->pluck('document_id')->unique()->all())
                    ->get()->keyBy('id');

                $history->through(function ($event) use ($documents) {
                    $event->document = $documents->get($event->document_id);
                    $event->note = $event->event_type === 'returned'
                        ? preg_replace('/^Dikembalikan penandatangan:\s*/u', '', (string) $event->note)
                        : null;

                    return $event;
                });
            }

            $data = compact('history', 'historyCounts');
        }

        $data += compact('activeTab', 'filters', 'hasFilters', 'queueTotal', 'historyTotal');
        if (! $partial) {
            $data['documentTypes'] = DocumentType::orderBy('nama')->get(['id', 'nama']);
            $data['units'] = $unitGroups;
        }

        $response = response()->view($partial ? 'tanda-tangan.results' : 'tanda-tangan.index', $data, 200, [
            'Cache-Control' => 'private, no-store',
        ]);
        $response->setVary('X-Signing-Fragment', false);

        return $response;
    }

    public function show(Request $request, Document $document)
    {
        $user = auth()->user();

        $this->documentService->assertCanSign($document, $user);

        $document->load([
            'documentType', 'unit', 'pengusul',
            'currentVersion', 'verifications.verifikator', 'verifications.decisionMaker',
            'verifications.closingDecision.verifikator', 'verifications.closingDecision.decisionMaker',
        ]);

        $currentVersionId = $document->currentVersion?->id;
        $returnTarget = $document->verifications
            ->where('document_version_id', $currentVersionId)
            ->where('status', DocumentVerification::STATUS_DISETUJUI)
            ->sortByDesc('level')
            ->groupBy('level')
            ->first();

        $ceremony = null;
        $finalizationPending = $this->documentService->pendingFinalizationFor($document, $user);
        $reauthenticationAge = $this->reauthenticationAge($request);
        if ($finalizationPending) {
            $ceremony = $finalizationPending;
        } elseif ($reauthenticationAge !== null && $reauthenticationAge <= config('tte.otp.reauthentication_max_age_seconds')) {
            $context = $this->documentService->prepareSigningPreview($document, $user, $request->session()->getId(), $reauthenticationAge);
            $ceremony = SigningCeremony::where('uuid', $context['signing_ceremony_id'])->firstOrFail();
        }

        return view('tanda-tangan.show', compact(
            'document', 'returnTarget', 'ceremony', 'reauthenticationAge',
            'finalizationPending'
        ));
    }

    public function reauthenticate(Request $request, Document $document)
    {
        $this->documentService->assertCanSign($document, $request->user());
        $request->validate(['password' => ['required', 'string']]);
        abort_unless(Hash::check($request->string('password')->toString(), $request->user()->password), 422, 'Password tidak benar.');
        $request->session()->put('auth_password_confirmed_at', now()->timestamp);

        return redirect()->route('ttd.show', $document)->with('success', 'Identitas dikonfirmasi ulang. Periksa PDF final kandidat sebelum meminta OTP.');
    }

    public function candidatePdf(Document $document, SigningCeremony $ceremony)
    {
        $this->documentService->assertCanSign($document, auth()->user());
        abort_unless($ceremony->document_id === (int) $document->id && $ceremony->intended_actor_id === (int) auth()->id(), 403);
        abort_unless(in_array($ceremony->state, [SigningCeremony::STATE_AWAITING_USER_SIGNATURE, SigningCeremony::STATE_USER_SIGNED], true), 409);
        abort_unless($ceremony->candidate_pdf_path && Storage::disk('local')->exists($ceremony->candidate_pdf_path), 404);

        $path = Storage::disk('local')->path($ceremony->candidate_pdf_path);
        abort_unless(hash_equals($ceremony->candidate_pdf_hash, hash_file('sha256', $path)), 409, 'Isi PDF kandidat berubah. Pratinjau pengesahan tidak dapat dibuka.');

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="final-candidate.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Document-SHA256' => $ceremony->candidate_pdf_hash,
        ]);
    }

    public function kirimOtp(Request $request, Document $document)
    {
        $user = auth()->user();
        $this->documentService->assertCanSign($document, $user);
        abort_if(
            $this->documentService->pendingFinalizationFor($document, $user),
            409,
            'OTP sudah diverifikasi dan persetujuan Anda telah tercatat. Finalisasi sedang menunggu pemulihan layanan; jangan meminta OTP baru.'
        );
        $reauthenticationAge = $this->reauthenticationAge($request);
        abort_if($reauthenticationAge === null || $reauthenticationAge > config('tte.otp.reauthentication_max_age_seconds'), 423, 'Konfirmasi ulang password diperlukan sebelum meminta OTP.');
        $context = $this->documentService->prepareOtpContext($document, $user, $request->session()->getId(), $reauthenticationAge);
        $context['correlation_id'] = (string) Str::uuid();
        $context['source_ip'] = $request->ip();
        $context['user_agent'] = $request->userAgent();
        $challenge = $this->signingOtpService->request($user, $document, $context);
        $expiryMinutes = (int) ceil(config('tte.otp.ttl_seconds') / 60);

        $response = [
            'success' => true,
            'message' => $challenge->getAttribute('display_otp')
                ? "OTP ditampilkan hanya untuk lingkungan lokal (berlaku {$expiryMinutes} menit)."
                : "OTP berhasil dikirim ke email terdaftar Anda (berlaku {$expiryMinutes} menit).",
            'challenge_id' => substr($challenge->uuid, 0, 8),
            'destination' => $challenge->masked_destination,
            'pdf_fingerprint' => strtoupper(implode('-', str_split(substr($challenge->pdf_hash, 0, 12), 4))),
            'expires_at' => $challenge->expires_at->utc()->toIso8601String(),
        ];
        if ($challenge->getAttribute('display_otp')) {
            $response['otp'] = $challenge->getAttribute('display_otp');
        }

        return response()->json($response);
    }

    public function tandatangani(Request $request, Document $document)
    {
        $request->validate([
            'otp' => 'required|digits:8',
        ]);

        try {
            $reauthenticationAge = $this->reauthenticationAge($request);
            abort_if($reauthenticationAge === null || $reauthenticationAge > config('tte.otp.reauthentication_max_age_seconds'), 423, 'Konfirmasi ulang password diperlukan sebelum tanda tangan.');
            $this->documentService->tandaTangani($document, $request->otp, $request->session()->getId(), $reauthenticationAge);

            return redirect()->route('ttd.index')->with('success', "Dokumen '{$document->judul}' berhasil disahkan secara elektronik di SIMPEL-RS.");
        } catch (HttpExceptionInterface $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Pengesahan belum dapat diselesaikan. Sistem akan mencoba memulihkan proses secara otomatis.');
        }
    }

    private function reauthenticationAge(Request $request): ?int
    {
        $confirmedAt = $request->session()->get('auth_password_confirmed_at');

        return is_numeric($confirmedAt) ? max(0, now()->timestamp - (int) $confirmedAt) : null;
    }

    public function tolak(Request $request, Document $document)
    {
        $request->validate([
            'alasan_tolak' => 'required|string|min:10|max:1000',
        ]);

        try {
            $this->documentService->tolakTandaTangan($document, $request->alasan_tolak);

            return redirect()->route('ttd.index')
                ->with('success', 'Dokumen dikembalikan. Verifikator terkait telah dinotifikasi.');
        } catch (HttpExceptionInterface $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Dokumen belum dapat dikembalikan. Silakan coba kembali atau hubungi administrator.');
        }
    }
}
