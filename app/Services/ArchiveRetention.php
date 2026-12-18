<?php

namespace App\Services;

use App\Models\Classroom;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;

final class ArchiveRetention
{
    public static function ledger(): string
    {
        return config('recovery.ledger');
    }

    public static function remove(Classroom $room): void
    {
        DB::transaction(function () use ($room) {
            DB::update('UPDATE classrooms SET version=version WHERE id=?', [$room->id]);
            $current = Classroom::find($room->id);
            if (! $current) {
                return;
            }
            abort_unless($current->status === 'ended', 409, 'Сначала завершите занятие.');
            // Keep the erasure marker outside the database being restored.
            File::ensureDirectoryExists(self::ledger(), 0700);
            $marker = self::ledger().'/'.hash('sha256', $current->public_code).'.deleted';
            if (file_put_contents($marker, now()->toIso8601String(), LOCK_EX) === false) {
                throw new \RuntimeException('Deletion journal unavailable');
            }
            $current->delete();
        }, 5);
    }

    public static function clean(): void
    {
        Classroom::where('status', 'ended')->where('ended_at', '<=', now()->subDays(365))->eachById(fn ($room) => self::remove($room));
        DB::table('guest_sessions')->where(function ($q) {
            $q->where('expires_at', '<=', now()->subDay())
                ->orWhere(fn ($s) => $s->whereIn('state', ['rejected', 'revoked'])->where('updated_at', '<=', now()->subDay()));
        })->delete();
        DB::table('room_events')->where('delivered_at', '<', now()->subDay())->delete();
    }

    public static function replay(PDO $db): void
    {
        $delete = $db->prepare('DELETE FROM classrooms WHERE id=?');
        foreach ($db->query('SELECT id, public_code FROM classrooms')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_file(self::ledger().'/'.hash('sha256', $row['public_code']).'.deleted')) {
                $delete->execute([$row['id']]);
            }
        }
        $db->prepare("DELETE FROM classrooms WHERE status='ended' AND ended_at<=?")->execute([now()->subDays(365)->toDateTimeString()]);
    }
}
