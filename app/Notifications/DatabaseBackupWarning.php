<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class DatabaseBackupWarning extends Notification
{
    public function __construct(private string $message) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'tipe_event' => 'backup_database',
            'title' => 'Backup Database',
            'message' => $this->message,
            'url' => route('admin.backup.index'),
        ];
    }
}
