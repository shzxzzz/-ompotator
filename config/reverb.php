<?php

// Server settings are merged from the installed Reverb package.
return [
    'workers' => max(1, min(5, (int) env('REVERB_WORKERS', 1))),
    'apps' => ['provider' => 'config', 'apps' => [[
        'app_id' => env('REVERB_APP_ID', 'comolator'),
        'key' => env('REVERB_APP_KEY', 'comolator'),
        'secret' => env('REVERB_APP_SECRET', hash_hmac('sha256', 'comolator:reverb', (string) env('APP_KEY'))),
        'options' => ['host' => env('REVERB_HOST', '127.0.0.1'), 'port' => (int) env('REVERB_PORT', 8080), 'scheme' => 'http', 'useTLS' => false],
        'allowed_origins' => explode(',', env('REVERB_ALLOWED_ORIGINS', '127.0.0.1,localhost')),
        'ping_interval' => 20, 'activity_timeout' => 10, 'max_message_size' => 10000,
        'accept_client_events_from' => 'none',
    ]]],
];
