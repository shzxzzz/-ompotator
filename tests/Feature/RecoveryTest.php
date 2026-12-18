<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\User;
use App\Services\ArchiveRetention;
use App\Services\DatabaseRecovery;
use App\Services\PrivateLog;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Monolog\Level;
use Monolog\LogRecord;
use PDO;
use Tests\TestCase;
use ZipArchive;

class RecoveryTest extends TestCase
{
    use DatabaseMigrations;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/comolator-check-'.bin2hex(random_bytes(12));
        mkdir($this->folder, 0700);
        config(['recovery.directory' => $this->folder, 'recovery.ledger' => $this->folder.'/erasures']);
        app()->useEnvironmentPath($this->folder);
        file_put_contents($this->folder.'/.env', 'TEST_ONLY=fixture');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder.'/erasures/*.deleted') ?: [] as $marker) {
            unlink($marker);
        }
        if (is_dir($this->folder.'/erasures')) {
            rmdir($this->folder.'/erasures');
        }
        foreach (glob($this->folder.'/*') ?: [] as $file) {
            unlink($file);
        }
        unlink($this->folder.'/.env');
        rmdir($this->folder);
        parent::tearDown();
    }

    private function room(User $user, int $days): Classroom
    {
        return Classroom::create(['teacher_id' => $user->id, 'public_code' => bin2hex(random_bytes(24)), 'title' => 'Пара', 'status' => 'ended', 'ended_at' => now()->subDays($days)]);
    }

    public function test_rotation_preserves_recent_deletions_and_unrelated_files(): void
    {
        mkdir(ArchiveRetention::ledger());
        $expired = ArchiveRetention::ledger().'/'.hash('sha256', 'old').'.deleted';
        touch($expired, now()->subDays(90)->timestamp);
        $recent = ArchiveRetention::ledger().'/'.hash('sha256', 'new').'.deleted';
        touch($recent);
        foreach (range(1, 8) as $n) {
            touch($this->folder.'/daily-'.now()->subDays($n)->toDateString().'.zip');
            touch($this->folder.'/weekly-'.now()->subWeeks($n)->format('o-W').'.zip');
        }
        touch($this->folder.'/manual.zip');
        (new DatabaseRecovery)->backup();
        $this->assertCount(7, glob($this->folder.'/daily-*.zip'));
        $this->assertCount(4, glob($this->folder.'/weekly-*.zip'));
        $this->assertFileExists($this->folder.'/manual.zip');
        $this->assertFileExists($recent);
        $this->assertFileDoesNotExist($expired);
    }

    public function test_archive_confirmation_expiry_and_private_log(): void
    {
        $owner = $this->teacher();
        $room = $this->room($owner, 364);
        $old = $this->room($owner, 365);
        $url = '/classrooms/'.$room->id;
        $this->deleteJson($url)->assertUnprocessable();
        $this->teacher();
        $this->deleteJson($url, ['confirmed' => true])->assertForbidden();
        $this->teacher($owner);
        ArchiveRetention::clean();
        $this->assertModelMissing($old);
        $this->assertModelExists($room);
        $this->delete($url, ['confirmed' => true])->assertRedirect('/archive');
        $this->assertModelMissing($room);
        $record = new LogRecord(new \DateTimeImmutable, 'test', Level::Error, 'Иванов /join/private', ['token' => '123', 'exception' => new \RuntimeException('Ответ')], ['private' => 'value']);
        $safe = PrivateLog::sanitize($record);
        $this->assertSame([], $safe->context);
        $this->assertSame([], $safe->extra);
        $this->assertStringNotContainsString('Иванов', $safe->message);
        $this->assertStringNotContainsString('Ответ', $safe->message);
    }

    public function test_encrypted_restore_replays_deletions_and_keeps_owners_separate(): void
    {
        $a = $this->teacher();
        $b = User::factory()->create();
        $gone = $this->room($a, 2);
        $one = $this->room($a, 5);
        $two = $this->room($b, 10);
        $recovery = new DatabaseRecovery;
        $file = $recovery->backup();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        foreach (['.env', 'database.sqlite'] as $name) {
            $this->assertSame(ZipArchive::EM_AES_256, $zip->statName($name)['encryption_method']);
        }
        $zip->close();
        ArchiveRetention::remove($gone);
        $destination = $this->folder.'/restore.sqlite';
        $recovery->restore($file, $destination);
        $db = new PDO('sqlite:'.$destination);
        $this->assertSame('ok', $db->query('pragma integrity_check')->fetchColumn());
        $this->assertSame([], $db->query('pragma foreign_key_check')->fetchAll());
        $this->assertSame(2, $db->query('select count(*) from classrooms')->fetchColumn());
        $this->assertSame(DB::table('migrations')->count(), $db->query('select count(*) from migrations')->fetchColumn());
        unset($db);
        config(['database.connections.restored' => ['driver' => 'sqlite', 'database' => $destination]]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('restored');
        try {
            $this->get('/classrooms/'.$one->id)->assertOk();
            $this->get('/classrooms/'.$two->id)->assertForbidden();
            $this->get('/classrooms/'.$gone->id)->assertNotFound();
            $this->teacher($b);
            $this->get('/classrooms/'.$two->id)->assertOk();
            $this->get('/classrooms/'.$one->id)->assertForbidden();
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('restored');
        }
        $this->expectException(\RuntimeException::class);
        $recovery->restore($file, $destination);
    }
}
