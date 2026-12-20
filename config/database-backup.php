<?php

return [
    'enabled' => env('DATABASE_BACKUP_ENABLED', false),
    'status_file' => '/var/lib/simpel-rs-backup/status/status.json',
    'request_file' => '/var/lib/simpel-rs-backup/requests/pending',
];
