<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\UnitDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ArsipController extends Controller
{
    public function index(Request $request, UnitDirectory $directory)
    {
        $partial = $request->header('X-Archive-Fragment') === 'results';
        $folderMode = $request->query('tab') === 'folder';
        $units = $directory->groups();
        $unitsById = [];
        foreach ($units as $group) {
            foreach ($group['ids'] as $id) {
                $unitsById[$id] = $group;
            }
        }
        $unitId = max(0, $request->integer('unit_id'));
        $unit = $unitsById[$unitId] ?? null;
        $type = max(0, $request->integer('document_type_id'));
        $year = $request->integer('tahun');
        $year = $year >= 1 && $year <= 9999 ? $year : 0;
        $search = Str::limit(trim($request->string('search')->toString()), 200, '');
        $filters = array_filter([
            'search' => $search,
            'document_type_id' => $type,
            'unit_id' => $unit['id'] ?? $unitId,
            'tahun' => $year,
        ], fn ($value) => $value !== '' && $value !== 0);

        $query = $this->visibleArchives($request->user())
            ->select([
                'documents.id', 'documents.judul', 'documents.nomor_surat', 'documents.tanggal_surat',
                'documents.document_type_id', 'documents.unit_id', 'documents.visibility_scope',
                'documents.status', 'documents.created_at',
            ])
            // SQL Server projects the numeric flag returned by CASE.
            ->selectRaw('CASE WHEN EXISTS (
                SELECT 1 FROM document_signatures
                WHERE document_signatures.document_id = documents.id
            ) THEN 1 ELSE 0 END AS signature_exists')
            ->with('documentType:id,nama,singkatan');

        if ($search !== '') {
            $pattern = '%'.$search.'%';
            $query->where(fn ($query) => $query->where('documents.judul', 'like', $pattern)
                ->orWhere('documents.nomor_surat', 'like', $pattern)
                ->orWhere('documents.perihal', 'like', $pattern));
        }

        if ($type) {
            $query->where('documents.document_type_id', $type);
        }

        if ($unitId) {
            $query->whereIn('documents.unit_id', $unit['ids'] ?? [$unitId]);
        } elseif (! $folderMode) {
            $query->join('units', 'units.id', '=', 'documents.unit_id');
            $cases = [];
            $bindings = [];
            foreach ($units as $group) {
                if ($group['ids']->count() < 2) {
                    continue;
                }
                $placeholders = $group['ids']->map(fn () => '?')->implode(', ');
                $cases[] = "WHEN documents.unit_id IN ({$placeholders}) THEN ?";
                $bindings = array_merge($bindings, $group['ids']->all(), [$group['name']]);
            }
            if ($cases === []) {
                $query->orderBy('units.nama');
            } else {
                $query->orderByRaw('CASE '.implode(' ', $cases).' ELSE units.nama END', $bindings);
            }
        }

        if ($year) {
            $query->where(function ($dated) use ($year) {
                $dated->whereBetween('documents.tanggal_surat', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
                    ->orWhere(fn ($internal) => $internal
                        ->where('documents.status', Document::STATUS_ARSIP_INTERNAL)
                        ->whereYear('documents.created_at', $year));
            });
        }

        $documents = null;
        $groups = collect();
        $folders = collect();
        if ($folderMode && ! $unitId) {
            $counts = $query->select('documents.unit_id')->selectRaw('COUNT(*) AS total')
                ->groupBy('documents.unit_id')->pluck('total', 'unit_id');
            foreach ($units as $group) {
                $count = $counts->only($group['ids']->all())->sum();
                if ($count) {
                    $folders->push(['id' => $group['id'], 'name' => $group['name'], 'count' => $count]);
                }
            }
        } else {
            if ($folderMode) {
                $query->orderBy('documents.document_type_id');
            }
            $documents = $query->orderByRaw('CASE WHEN documents.status = ? THEN documents.created_at ELSE documents.tanggal_surat END DESC', [Document::STATUS_ARSIP_INTERNAL])->orderByDesc('documents.id')
                ->paginate(15)->appends($filters + ($folderMode ? ['tab' => 'folder'] : []));
            $groups = $documents->getCollection()->groupBy(fn (Document $document) => $folderMode
                ? $document->document_type_id
                : ($unitsById[$document->unit_id]['id'] ?? $document->unit_id));
        }
        $data = compact('documents', 'filters', 'groups', 'unitsById', 'folders', 'folderMode', 'unit');
        if (! $partial) {
            $data['units'] = $units;
            $data['documentTypes'] = DocumentType::orderBy('urutan')->orderBy('nama')->get(['id', 'nama']);
        }

        $response = response()->view($partial ? 'arsip.results' : 'arsip.index', $data, 200, [
            'Cache-Control' => 'private, no-store',
        ]);
        $response->setVary('X-Archive-Fragment', false);

        return $response;
    }

    private function visibleArchives(User $user): Builder
    {
        return Document::where(function ($query) {
            $query->whereIn('documents.status', [Document::STATUS_DIPUBLIKASIKAN, Document::STATUS_DIARSIPKAN])
                ->orWhere(fn ($internal) => $internal
                    ->where('documents.status', Document::STATUS_ARSIP_INTERNAL)
                    ->where('documents.visibility_scope', 'terbatas'));
        })
            ->accessibleBy($user);
    }

    public function show(Request $request, Document $document)
    {
        abort_unless(
            $this->visibleArchives($request->user())->whereKey($document->id)->exists(),
            403,
            'Anda tidak memiliki hak akses untuk melihat dokumen arsip ini.'
        );

        if ($document->isInternalArchive()) {
            return redirect()->route('dokumen.show', $document);
        }

        $document->load([
            'documentType', 'unit', 'pengusul',
            'versions.uploader', 'verifications.verifikator',
            'signature.penandatangan', 'distributions.unit', 'auditLogs'
        ]);

        return view('arsip.show', compact('document'));
    }
}
