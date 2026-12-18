<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\ClassroomRoster;
use App\Models\Participant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function room(): Classroom
    {
        $owner = $this->teacher();
        $this->withCredentials();

        return Classroom::create(['teacher_id' => $owner->id, 'title' => 'Пара', 'public_code' => bin2hex(random_bytes(24)), 'admission_mode' => 'free']);
    }

    public function test_guest_polling_requires_an_active_cookie_and_never_returns_the_roster(): void
    {
        $room = $this->room();
        $path = '/join/'.$room->public_code;
        $state = $path.'/attendance/state';
        $this->getJson($state)->assertForbidden();
        $this->withCookie('room_'.$room->id, 'owner')->post($path, ['name' => 'Студент', 'group' => 'А'])->assertRedirect();
        $this->getJson($state)->assertOk()->assertJsonMissingPath('rows')->assertJsonMissingPath('pending')->assertJsonPath('mine.present', false);
        $this->postJson($state, ['open' => true])->assertStatus(405);
        $this->withCookie('room_'.$room->id, 'other')->getJson($state)->assertForbidden();
        DB::table('guest_sessions')->update(['state' => 'revoked', 'revoked_at' => now()]);
        $this->withCookie('room_'.$room->id, 'owner')->getJson($state)->assertForbidden();
    }

    public function test_period_replay_and_manual_changes(): void
    {
        $r = $this->room();
        $path = '/join/'.$r->public_code;
        $t = '/classrooms/'.$r->id.'/attendance';
        $s = $path.'/attendance';
        $this->getJson($t)->assertJsonCount(0, 'rows');
        $this->withCookie('room_'.$r->id, 'one')->post($path, ['name' => 'Тест Студент', 'group' => 'А'])->assertRedirect();
        $this->assertDatabaseCount('attendance_marks', 0);
        $mark = ['epoch' => 1, 'revision' => 0];
        $this->postJson($s, $mark)->assertConflict();
        $this->postJson($t, ['epoch' => 0, 'open' => true])->assertJsonPath('epoch', 1);
        $this->postJson($s, $mark)->assertJsonPath('mine.present', true)->assertJsonMissingPath('rows')->assertJsonMissingPath('pending');
        $time = DB::table('attendance_marks')->value('marked_at');
        $this->travel(1)->minutes();
        $this->postJson($s, $mark)->assertJsonPath('mine.revision', 1);
        $this->assertDatabaseCount('attendance_marks', 1);
        $this->assertDatabaseHas('attendance_marks', ['marked_at' => $time, 'source' => 'student']);
        $this->assertDatabaseCount('room_events', 3);
        $this->postJson($t, ['epoch' => 1, 'open' => false])->assertJsonPath('epoch', 2);
        $manual = ['target' => 'person', 'id' => Participant::firstOrFail()->id, 'present' => false, 'revision' => 1];
        $this->postJson($t, $manual)->assertJsonPath('rows.0.present', false);
        $this->postJson($s, $mark)->assertConflict();
        $this->postJson($t, ['epoch' => 2, 'open' => true])->assertJsonPath('epoch', 3);
        $this->postJson($s, ['epoch' => 1, 'revision' => 2])->assertConflict();
        $this->postJson($s, ['epoch' => 3, 'revision' => 0])->assertConflict();
        $this->postJson($s, ['epoch' => 3, 'revision' => 2])->assertOk();
        $this->postJson($t, $manual)->assertConflict();
        $this->postJson($t, ['id' => 999, 'target' => 'person', 'revision' => 0, 'present' => true])->assertNotFound();
        $this->getJson($t)->assertJsonPath('rows.0.present', true);
        $r->update(['status' => 'ended']);
        $this->postJson($t, $manual)->assertConflict();
        $this->postJson($s, $mark)->assertConflict();
    }

    public function test_subscription_and_transfer_permissions(): void
    {
        $r = $this->room();
        $path = '/join/'.$r->public_code;
        $t = '/classrooms/'.$r->id.'/attendance';
        $s = $path.'/attendance';
        $auth = ['channel_name' => 'private-room.'.$r->id, 'socket_id' => '123.45'];
        $this->postJson($s.'/subscribe', $auth)->assertForbidden();
        $this->postJson($t.'/subscribe', $auth)->assertOk()->assertJsonStructure(['auth']);
        $data = ['name' => 'Тест Студент', 'group' => 'А'];
        $cookie = 'room_'.$r->id;
        $this->withCookie($cookie, 'one')->post($path, $data);
        $this->postJson($s.'/subscribe', $auth)->assertOk();
        $this->postJson($s.'/subscribe', ['channel_name' => 'private-room.999'] + $auth)->assertForbidden();
        $this->withCookie($cookie, 'two')->post($path, $data + ['restore' => true]);
        $this->getJson($s)->assertForbidden();
        $id = DB::table('guest_sessions')->where('state', 'pending')->value('id');
        $this->post('/classrooms/'.$r->id.'/transfer/'.$id, ['accept' => true])->assertRedirect();
        $this->getJson($s)->assertOk();
        $this->withCookie($cookie, 'one')->getJson($s)->assertForbidden();
        $this->postJson($s.'/subscribe', $auth)->assertForbidden();
        $this->postJson($s, [])->assertForbidden();
        DB::table('guest_sessions')->update(['expires_at' => now()->subMinute()]);
        $this->withCookie($cookie, 'two')->getJson($s)->assertForbidden();
        $this->teacher();
        $this->getJson($t)->assertForbidden();
        $this->postJson($t.'/subscribe', $auth)->assertForbidden();
        $this->postJson($t, ['open' => true, 'epoch' => 0])->assertForbidden();
    }

    public function test_free_entry_does_not_inherit_matching_roster_mark(): void
    {
        $this->teacher();
        $this->post('/groups', ['name' => 'А']);
        $group = ClassGroup::firstOrFail()->id;
        $this->post('/groups/'.$group.'/students', ['name' => 'Тест Студент']);
        $this->post('/classrooms', ['title' => 'Пара', 'groups' => [$group], 'mode' => 'free']);
        $r = Classroom::firstOrFail();
        $t = '/classrooms/'.$r->id.'/attendance';
        $seat = ClassroomRoster::firstOrFail()->id;
        $this->postJson($t, ['target' => 'seat', 'id' => $seat, 'present' => true, 'revision' => 0])->assertOk();
        $path = '/join/'.$r->public_code;
        $this->withCredentials()->withCookie('room_'.$r->id, 'one')->post($path, ['group' => 'А', 'name' => 'Тест Студент'])->assertRedirect();
        $this->getJson($path.'/attendance')->assertJsonPath('mine.present', false);
        $this->getJson($t)->assertJsonCount(2, 'rows')->assertJsonPath('rows.1.duplicate', true);
    }

    public function test_roster_before_entry(): void
    {
        $this->teacher();
        $this->post('/groups', ['name' => 'А']);
        $group = ClassGroup::firstOrFail()->id;
        foreach (['Первый', 'Второй'] as $name) {
            $this->post('/groups/'.$group.'/students', ['name' => $name]);
        }
        $this->post('/classrooms', ['title' => 'Пара', 'groups' => [$group], 'mode' => 'roster']);
        $r = Classroom::firstOrFail();
        $t = '/classrooms/'.$r->id.'/attendance';
        $seat = ClassroomRoster::firstOrFail()->id;
        $this->getJson($t)->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.participant', null);
        $this->postJson($t, ['target' => 'seat', 'id' => $seat, 'present' => true, 'revision' => 0])->assertJsonPath('rows.0.present', true);
        $path = '/join/'.$r->public_code;
        $this->withCredentials()->withCookie('room_'.$r->id, 'one')->post($path, ['group' => 'А', 'seat' => $seat])->assertRedirect();
        $this->getJson($path.'/attendance')->assertJsonPath('mine.present', true)->assertDontSee('Второй', false);
        $this->assertDatabaseCount('attendance_marks', 1);
        $this->assertDatabaseHas('attendance_marks', ['participant_id' => Participant::firstOrFail()->id, 'source' => 'teacher']);
    }
}
