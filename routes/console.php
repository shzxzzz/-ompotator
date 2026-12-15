<?php

use App\Services\RoomUpdates;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => RoomUpdates::retry())->name('room-events')->everyMinute()->withoutOverlapping(3);
