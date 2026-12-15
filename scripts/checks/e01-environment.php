<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$expected = ['foreign_keys' => 1, 'journal_mode' => 'wal', 'busy_timeout' => 5000, 'synchronous' => 2];
foreach ($expected as $name => $value) {
    $actual = array_values((array) Illuminate\Support\Facades\DB::selectOne('pragma '.$name))[0];
    if ($actual != $value) {
        fwrite(STDERR, 'Unexpected SQLite setting: '.$name.PHP_EOL);
        exit(1);
    }
}
if (Illuminate\Support\Facades\DB::select('pragma foreign_key_check') !== [] || Illuminate\Support\Facades\DB::selectOne('pragma integrity_check')->integrity_check !== 'ok') {
    fwrite(STDERR, 'SQLite integrity check failed.'.PHP_EOL);
    exit(1);
}
foreach (['session.driver' => 'file', 'cache.default' => 'file', 'queue.default' => 'database'] as $setting => $expectedValue) {
    if (config($setting) !== $expectedValue) {
        fwrite(STDERR, 'Unexpected driver: '.$setting.PHP_EOL);
        exit(1);
    }
}
echo 'E01 environment: SQLite WAL/FULL, foreign keys, busy timeout, integrity and local drivers verified.'.PHP_EOL;
