<?php

use App\Models\Classroom;
use App\Models\User;
use App\Services\RoomUpdates;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$path = DB::connection()->getDatabaseName();
if (! $app->environment('load') || ! preg_match('/^load-[a-f0-9]{16}\.sqlite$/D', basename($path)) || realpath(dirname($path)) !== realpath(base_path('.cache')) || User::exists()) {
    throw new RuntimeException('An empty isolated load database is required.');
}
$rooms = [];
foreach (range(1, 5) as $i) {
    $email = bin2hex(random_bytes(8)).'@example.test';
    $password = bin2hex(random_bytes(24));
    $user = User::create(['name' => 'Teacher '.$i, 'email' => $email, 'password' => $password]);
    $room = Classroom::create(['teacher_id' => $user->id, 'title' => 'Load '.$i, 'public_code' => bin2hex(random_bytes(24))]);
    $reason = DB::table('queue_reasons')->where('teacher_id', $user->id)->value('id') ?? DB::table('queue_reasons')->insertGetId(['teacher_id' => $user->id, 'label' => 'Вопрос']);
    $rooms[] = ['id' => $room->id, 'live' => RoomUpdates::settings($room), 'path' => '/join/'.$room->public_code, 'email' => $email, 'password' => $password, 'reason' => $reason];
}
echo json_encode($rooms, JSON_THROW_ON_ERROR);
