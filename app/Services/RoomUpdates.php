<?php

namespace App\Services;

use App\Models\Classroom;
use Illuminate\Support\Facades\DB;
use Pusher\Pusher;

final class RoomUpdates
{
    private static function worker(int $roomId): int
    {
        return ($roomId - 1) % config('reverb.workers');
    }

    private static function client(int $roomId = 1): Pusher
    {
        $app = config('reverb.apps.apps.0');
        $app['options']['port'] += self::worker($roomId);

        return new Pusher($app['key'], $app['secret'], $app['app_id'], $app['options'] + ['timeout' => 1]);
    }

    public static function settings(Classroom $room): array
    {
        return ['channel' => 'room.'.$room->id, 'key' => config('reverb.apps.apps.0.key'), 'port' => config('reverb.apps.apps.0.options.port') + self::worker($room->id), 'worker' => self::worker($room->id)];
    }

    public static function authorize(string $channel, string $socket): string
    {
        return self::client()->authorizeChannel($channel, $socket);
    }

    // Called inside the same transaction as the change. Never send student data over the shared channel.
    public static function changed(Classroom $room): void
    {
        $room->increment('version');
        $id = DB::table('room_events')->insertGetId(['classroom_id' => $room->id, 'room_version' => $room->version]);
        if (! app()->runningUnitTests()) {
            DB::afterCommit(fn () => self::deliver($id));
        }
    }

    public static function deliver(int $id): bool
    {
        $event = DB::table('room_events')->whereNull('delivered_at')->where('id', $id)->first();
        if (! $event) {
            return true;
        }
        try {
            self::client($event->classroom_id)->trigger('private-room.'.$event->classroom_id, 'room.changed', ['version' => $event->room_version]);
            DB::table('room_events')->where('id', $id)->update(['delivered_at' => now()]);

            return true;
        } catch (\Throwable) {
            // The committed change is available over HTTP. The scheduler retries delivery.
            return false;
        }
    }

    public static function retry(): void
    {
        DB::table('room_events')->where('delivered_at', '<', now()->subDay())->delete();
        foreach (DB::table('room_events')->whereNull('delivered_at')->orderBy('id')->limit(200)->pluck('id') as $id) {
            if (! self::deliver($id)) {
                break;
            }
        }
    }
}
