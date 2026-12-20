<?php

namespace App\Services;

use Illuminate\Support\Carbon;

class DatabaseBackupStatus
{
    public function read(): array
    {
        $path = config('database-backup.status_file');
        if (!is_readable($path)) {
            return [];
        }

        $state = json_decode((string) @file_get_contents($path), true);

        return is_array($state) ? $state : [];
    }

    public function warning(array $state): ?string
    {
        if (($state['current']['status'] ?? null) === 'failed') {
            return 'Backup database terakhir gagal.';
        }

        $last = $state['last_success']['at'] ?? null;
        if (!$last || Carbon::parse($last)->lt(now()->subHours(26))) {
            return 'Belum ada backup database terverifikasi dalam 26 jam terakhir.';
        }

        return null;
    }

    public function pending(): bool
    {
        return file_exists(config('database-backup.request_file'));
    }

    public function request(): bool
    {
        // Exclusive creation prevents concurrent requests from queuing multiple jobs.
        $handle = @fopen(config('database-backup.request_file'), 'x');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }
}
