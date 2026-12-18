<?php

// This loopback-only server is reached through the demo gateway.
if (PHP_SAPI !== 'cli-server') {
    exit(1);
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_string($path) && (preg_match('~^/build/assets/[\w.-]+$~D', $path) || $path === '/favicon.svg')) {
    return false;
}

if (getenv('COMOLATOR_TLS') === '1') {
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['SERVER_PORT'] = '443';
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require __DIR__.'/../../public/index.php';
