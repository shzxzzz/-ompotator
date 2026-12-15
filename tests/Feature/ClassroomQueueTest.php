<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassroomQueueTest extends TestCase
{
    use RefreshDatabase;

    private Classroom $room;

    private string $teacherPath;

    private string $guestPath;

    private array $join;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = $this->teacher();
        $this->room = Classroom::create(['teacher_id' => $owner->id, 'title' => 'Пара', 'public_code' => bin2hex(random_bytes(24)), 'admission_mode' => 'free']);
        $this->teacherPath = '/classrooms/'.$this->room->id.'/attendance';
        $path = '/join/'.$this->room->public_code;
        $this->guestPath = $path.'/attendance';
        $this->withCredentials();
        foreach (['one' => 'Первый Студент', 'two' => 'Второй Студент'] as $token => $name) {
            $this->guest($token)->post($path, ['name' => $name, 'group' => 'ПИ'])->assertRedirect();
        }
        $this->join = ['action' => 'join', 'revision' => 0, 'epoch' => 1, 'reason' => DB::table('queue_reasons')->value('id'), 'reasonRevision' => 0];
    }

    private function guest(string $token): self
    {
        return $this->withCookie('room_'.$this->room->id, $token);
    }

    private function manage(string $action, array $data = [])
    {
        return $this->postJson($this->teacherPath.'/queue', ['action' => $action] + $data);
    }

    private function open(): void
    {
        $this->manage('toggle', ['open' => true, 'epoch' => 0])->assertOk()->assertJsonPath('queue.open', true);
    }

    public function test_private_position_idempotency_order_and_call(): void
    {
        $url = $this->guestPath.'/queue';
        $this->postJson($url, $this->join)->assertConflict();
        $this->open();
        $this->postJson($this->teacherPath, ['open' => true, 'epoch' => 0])->assertOk();
        $this->guest('one')->postJson($this->guestPath, ['epoch' => 1, 'revision' => 0])->assertOk();
        $a = $this->postJson($url, $this->join)->assertJsonPath('queue.mine.position', 1)->json('queue.mine.id');
        $this->postJson($url, $this->join)->assertJsonPath('queue.mine.id', $a);
        $b = $this->guest('two')->postJson($url, $this->join)->assertJsonPath('queue.mine.position', 2)
            ->assertJsonMissingPath('queue.waiting')->assertJsonMissingPath('queue.called')->assertDontSee('Первый', false)->json('queue.mine.id');
        $this->assertDatabaseCount('active_queue_entries', 2);
        $this->manage('order', ['version' => 3, 'order' => [$b, $b]])->assertUnprocessable();
        $this->manage('order', ['version' => 3, 'order' => [$b, 9999]])->assertConflict();
        $this->manage('order', ['version' => 3, 'order' => [$b, $a]])->assertJsonPath('queue.waiting.0.id', $b);
        $this->manage('order', ['version' => 3, 'order' => [$a, $b]])->assertConflict();
        $this->getJson($this->guestPath)->assertJsonPath('queue.mine.position', 1);
        $this->manage('call', ['version' => 4])->assertJsonPath('queue.called.id', $b);
        $this->manage('call', ['version' => 5])->assertConflict();
        $this->manage('finish', ['id' => $a])->assertConflict();
        $this->postJson($url, $this->join)->assertJsonPath('queue.mine.state', 'called');
        $this->manage('skip', ['id' => $b])->assertOk();
        $this->getJson($this->guestPath)->assertJsonPath('queue.notice', 'skipped');
        $this->postJson($url, $this->join)->assertConflict();
        $new = $this->postJson($url, ['revision' => 1] + $this->join)->assertJsonPath('queue.mine.position', 2)->json('queue.mine.id');
        $this->postJson($url, ['action' => 'leave', 'id' => $b])->assertConflict();
        $this->manage('toggle', ['open' => false, 'epoch' => 1])->assertJsonCount(2, 'queue.waiting');
        $this->manage('call', ['version' => 8])->assertJsonPath('queue.called.id', $a);
        $this->manage('finish', ['id' => $a])->assertOk();
        $this->guest('one')->getJson($this->guestPath)->assertJsonPath('queue.notice', 'finished')->assertJsonPath('mine.present', true);
        $this->guest('two')->postJson($url, ['action' => 'leave', 'id' => $new])->assertJsonPath('queue.mine', null);
        $this->assertDatabaseCount('active_queue_entries', 0);
    }

    public function test_catalogue_scope_and_snapshot(): void
    {
        $this->open();
        $this->manage('add', ['label' => ' '])->assertUnprocessable();
        $this->manage('add', ['label' => 'задать вопрос'])->assertUnprocessable();
        $id = $this->manage('add', ['label' => 'Разбор'])->assertJsonCount(4, 'queue.reasons')->json('queue.reasons.3.id');
        $data = ['id' => $id, 'revision' => 0];
        $this->guest('one')->postJson($this->guestPath.'/queue', ['reason' => $id] + $this->join)->assertOk();
        $this->manage('edit', ['label' => 'Консультация'] + $data)->assertJsonPath('queue.waiting.0.reason', 'Разбор');
        $this->guest('two')->postJson($this->guestPath.'/queue', ['reason' => $id] + $this->join)->assertConflict();
        $this->manage('delete', $data)->assertConflict();
        $this->manage('delete', ['revision' => 1] + $data)->assertJsonCount(3, 'queue.reasons')->assertJsonPath('queue.waiting.0.reason', 'Разбор');
        $this->getJson($this->guestPath)->assertDontSee('Разбор', false);
        $other = User::factory()->create();
        $foreign = DB::table('queue_reasons')->where('teacher_id', $other->id)->value('id');
        $this->manage('delete', ['id' => $foreign, 'revision' => 0])->assertConflict();
        $this->postJson($this->guestPath.'/queue', ['reason' => $foreign] + $this->join)->assertConflict();
        $this->teacher($other);
        $this->manage('call', ['version' => 2])->assertForbidden();
    }

    public function test_session_and_ended_room(): void
    {
        $url = $this->guestPath.'/queue';
        $this->open();
        $this->guest('invalid')->postJson($url, $this->join)->assertForbidden();
        $this->guest('one')->postJson($url, ['action' => 'call'])->assertForbidden();
        $this->postJson($url, ['action' => 'delete'])->assertForbidden();
        $id = $this->postJson($url, $this->join)->assertOk()->json('queue.mine.id');
        $this->guest('two')->postJson($url, $this->join)->assertOk();
        $this->postJson($url, ['action' => 'leave', 'id' => $id])->assertConflict();
        $this->manage('call', ['version' => 3])->assertOk();
        $this->guest('one')->postJson($url, ['action' => 'leave', 'id' => $id])->assertOk();
        $this->getJson($this->teacherPath)->assertJsonPath('queue.called', null)->assertJsonCount(1, 'queue.waiting');
        $this->room->update(['status' => 'ended']);
        $this->assertDatabaseCount('active_queue_entries', 0);
        $this->assertFalse($this->room->refresh()->queue_open);
        $this->getJson($this->teacherPath)->assertJsonPath('queue', null);
        $this->manage('toggle', ['open' => true, 'epoch' => 1])->assertConflict();
        $this->postJson($url, $this->join)->assertConflict();
    }
}
