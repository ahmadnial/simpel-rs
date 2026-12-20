<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\DatabaseBackupStatus;
use Illuminate\Support\Carbon;

class DatabaseBackupController extends Controller
{
    public function index(DatabaseBackupStatus $backup)
    {
        $enabled = config('database-backup.enabled');
        $state = $backup->read();
        $pending = $backup->pending();
        $warning = $enabled ? $backup->warning($state) : null;
        $next = Carbon::now('Asia/Jakarta')->setTime(1, 0);
        if ($next->isPast()) {
            $next->addDay();
        }

        return view('admin.database-backup.index', compact('enabled', 'state', 'pending', 'warning', 'next'));
    }

    public function store(DatabaseBackupStatus $backup)
    {
        abort_unless(config('database-backup.enabled'), 503);
        $state = $backup->read();
        if ($backup->pending() || !empty($state['active'])) {
            return back()->with('error', 'Backup sedang diproses atau menunggu antrean.');
        }

        AuditLog::catat('backup_database_request', 'Permintaan backup database manual.');
        if (!$backup->request()) {
            return back()->with('error', 'Permintaan backup belum dapat dijadwalkan.');
        }

        return back()->with('success', 'Permintaan backup telah dijadwalkan.');
    }
}
