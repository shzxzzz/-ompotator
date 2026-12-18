<?php

return [
    'directory' => env('COMOLATOR_BACKUP_DIR', (getenv('LOCALAPPDATA') ?: dirname(base_path())).'/comolator/backups'),
    'ledger' => env('COMOLATOR_LEDGER_DIR', storage_path('app/private/erasures')),
];
