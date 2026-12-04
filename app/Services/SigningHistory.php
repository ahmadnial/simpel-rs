<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SigningHistory
{
    public const LABELS = [
        'signed' => 'Ditandatangani',
        'returned' => 'Dikembalikan',
    ];

    public function eventsFor(int $userId): Builder
    {
        return $this->eventRowsFor($userId)
            ->join('documents', 'documents.id', '=', 'signing_history.document_id');
    }

    private function eventRowsFor(int $userId): Builder
    {
        $signed = DB::table('document_signatures')
            ->where('penandatangan_id', $userId)
            ->selectRaw("'signed' as event_type, id as event_id, document_id, ditandatangani_at as event_at, NULL as note");

        $returned = DB::table('audit_logs')
            ->where('user_id', $userId)
            ->where('aksi', 'tolak_ttd')
            ->where('model_type', Document::class)
            ->selectRaw("'returned' as event_type, id as event_id, model_id as document_id, created_at as event_at, deskripsi as note");

        return DB::query()
            ->fromSub($signed->unionAll($returned), 'signing_history');
    }

    private function decisionsFor(int $userId): Builder
    {
        $latestActions = $this->eventRowsFor($userId)
            ->select('signing_history.document_id', 'signing_history.event_type')
            ->selectRaw('MAX(signing_history.event_at) as event_at')
            ->groupBy('signing_history.document_id', 'signing_history.event_type');

        return DB::query()
            ->fromSub($latestActions, 'decisions')
            ->join('documents', 'documents.id', '=', 'decisions.document_id');
    }

    public function masterUnits(): Builder
    {
        return DB::table('units')
            ->select('units.id as unit_id', 'units.nama as unit_name', 'units.is_active')
            ->orderBy('units.nama')
            ->orderBy('units.id');
    }

    public function summariesFor(int $userId): Builder
    {
        $counts = $this->decisionsFor($userId)
            ->select('documents.unit_id')
            ->selectRaw("SUM(CASE WHEN decisions.event_type = 'signed' THEN 1 ELSE 0 END) as signed")
            ->selectRaw("SUM(CASE WHEN decisions.event_type = 'returned' THEN 1 ELSE 0 END) as returned")
            ->groupBy('documents.unit_id');

        return $this->masterUnits()
            ->leftJoinSub($counts, 'unit_decisions', 'unit_decisions.unit_id', '=', 'units.id')
            ->selectRaw('COALESCE(unit_decisions.signed, 0) as signed, COALESCE(unit_decisions.returned, 0) as returned');
    }

    public function detailsFor(int $userId): Builder
    {
        return $this->decisionsFor($userId)
            ->join('units', 'units.id', '=', 'documents.unit_id')
            ->select('documents.judul', 'documents.nomor_surat', 'units.id as unit_id', 'units.nama as unit_name', 'decisions.*');
    }
}
