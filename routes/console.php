<?php

use App\Services\ArchiveRetention;
use App\Services\DatabaseRecovery;
use App\Services\RoomUpdates;
use App\Services\SelfPacedTests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => SelfPacedTests::expire())->name('test-deadlines')->everySecond();
Schedule::call(fn () => RoomUpdates::retry())->name('room-events')->everyMinute()->withoutOverlapping(3);

Artisan::command('classroom:clean', function () {
    ArchiveRetention::clean();
    $this->info('Очистка завершена.');
})->purpose('Удаление просроченных архивов и сессий');

Artisan::command('classroom:backup', function () {
    $path = (new DatabaseRecovery)->backup();
    $this->info('Проверенный снимок: '.basename($path));
})->purpose('Зашифрованная резервная копия SQLite');

Artisan::command('classroom:restore {archive} {destination}', function () {
    (new DatabaseRecovery)->restore($this->argument('archive'), $this->argument('destination'));
    $this->info('Отдельная база восстановлена и проверена.');
})->purpose('Восстановить снимок в новый файл SQLite');

Schedule::command('classroom:clean')->hourly()->withoutOverlapping(30);
Schedule::command('classroom:backup')->hourlyAt(5)->when(fn () => ! is_file(config('recovery.directory').'/daily-'.now()->toDateString().'.zip'))->withoutOverlapping(120);
