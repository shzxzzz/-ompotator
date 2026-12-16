<?php

use App\Services\RoomUpdates;
use App\Services\SelfPacedTests;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => SelfPacedTests::expire())->name('test-deadlines')->everySecond();
Schedule::call(fn () => RoomUpdates::retry())->name('room-events')->everyMinute()->withoutOverlapping(3);
