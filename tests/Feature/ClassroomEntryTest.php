<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\ClassroomRoster;
use App\Models\Participant;
use App\Models\RosterStudent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ClassroomEntryTest extends TestCase
{
    use RefreshDatabase;

    private function newRoom(string $mode = 'free'): Classroom
    {
        return Classroom::create(['teacher_id' => User::factory()->create()->id, 'title' => 'Пара', 'public_code' => bin2hex(random_bytes(24)), 'admission_mode' => $mode]);
    }

    public function test_owner_scope_and_snapshot(): void
    {
        $this->teacher();
        $this->post('/groups', ['name' => 'ПИ'])->assertRedirect();
        $group = ClassGroup::firstOrFail();
        $url = '/groups/'.$group->id;
        foreach ([1, 2] as $i) {
            $this->post($url.'/students', ['name' => 'Иванов Иван'])->assertRedirect();
        }
        $this->assertDatabaseCount('roster_students', 2);
        $payload = ['title' => 'Практика', 'mode' => 'roster', 'groups' => [$group->id]];
        foreach ([1, 2] as $i) {
            $this->post('/classrooms', $payload)->assertRedirect();
        }
        [$a,$b] = Classroom::all();
        $this->assertNotSame($a->public_code, $b->public_code);
        $this->assertDatabaseCount('classroom_roster', 4);
        $this->get('/classrooms/'.$a->id)->assertInertia(fn (Page $p) => $p->where('room.url', url('/join/'.$a->public_code))->where('qr', fn ($s) => str_starts_with($s, 'data:image/')));
        $a->update(['status' => 'ended']);
        $this->patch($url.'/students/'.RosterStudent::firstOrFail()->id, ['name' => 'Новое имя'])->assertRedirect();
        $this->patch($url, ['name' => 'ПИ-2'])->assertRedirect();
        $this->assertSame(4, ClassroomRoster::where('name_snapshot', 'Иванов Иван')->where('group_snapshot', 'ПИ')->count());
        $this->teacher();
        $this->get($url)->assertForbidden();
        $this->post('/classrooms', $payload)->assertForbidden();
        $this->get('/classrooms/'.$b->id)->assertForbidden();
        $this->post($url.'/students', ['name' => 'A'])->assertForbidden();
    }

    public function test_free_entry_and_transfer(): void
    {
        $r = $this->newRoom();
        $path = '/join/'.$r->public_code;
        $cookie = 'room_'.$r->id;
        $this->get($path)->assertCookie($cookie);
        $d = ['name' => ' Иванов   Иван ', 'group' => ' ПИ '];
        $this->withCookie($cookie, 'first')->post($path, ['name' => ' ', 'group' => 'ПИ'])->assertSessionHasErrors('name');
        $this->post($path, $d)->assertRedirect();
        $this->post($path, $d)->assertRedirect();
        $this->assertDatabaseCount('participants', 1);
        $this->get($path)->assertInertia(fn (Page $p) => $p->where('state', 'active')->where('me.name', 'Иванов Иван')->has('roster', 0));
        $this->withCookie($cookie, 'second')->post($path, $d + ['restore' => true])->assertRedirect();
        $this->get($path)->assertInertia(fn (Page $p) => $p->where('state', 'pending')->where('me', null));
        $ticket = DB::table('guest_sessions')->where('state', 'pending')->first();
        $decision = '/classrooms/'.$r->id.'/transfer/'.$ticket->id;
        $this->teacher();
        $this->post($decision, ['accept' => true])->assertForbidden();
        $this->actingAs(User::findOrFail($r->teacher_id));
        $this->post($decision, ['accept' => false])->assertRedirect();
        $this->get($path)->assertInertia(fn (Page $p) => $p->where('state', 'rejected'));
        $this->withCookie($cookie, 'third')->post($path, $d)->assertRedirect();
        $this->assertDatabaseCount('participants', 2);
        $this->assertDatabaseMissing('guest_sessions', ['token_hash' => 'first']);
        $r->update(['status' => 'ended']);
        $this->withCookie($cookie, 'fourth')->post($path, $d)->assertForbidden();
        $this->get($path)->assertInertia(fn (Page $p) => $p->where('state', 'closed')->where('me', null));
    }

    public function test_listed_admission_and_parallel_candidates(): void
    {
        $this->teacher();
        $this->post('/groups', ['name' => 'А']);
        $group = ClassGroup::firstOrFail();
        $this->post('/groups/'.$group->id.'/students', ['name' => 'Сидоров Иван']);
        $this->post('/classrooms', ['title' => 'Пара', 'groups' => [$group->id], 'mode' => 'roster']);
        $r = Classroom::firstOrFail();
        $path = '/join/'.$r->public_code;
        $cookie = 'room_'.$r->id;
        $d = ['group' => 'А', 'seat' => ClassroomRoster::firstOrFail()->id];
        $this->withCookie($cookie, 'extra')->post($path, ['group' => 'А', 'name' => 'Дополнительный студент'])->assertRedirect();
        $this->assertDatabaseHas('participants', ['added_manually' => true]);
        foreach (['one', 'two', 'three'] as $token) {
            $this->withCookie($cookie, $token)->post($path, $d)->assertRedirect();
        }
        $this->assertDatabaseCount('participants', 2);
        $pending = DB::table('guest_sessions')->where('state', 'pending')->orderBy('id')->pluck('id');
        $this->assertCount(2, $pending);
        foreach ([$pending[0], $pending[1], $pending[0]] as $id) {
            $this->post('/classrooms/'.$r->id.'/transfer/'.$id, ['accept' => true])->assertRedirect();
        }
        $this->assertSame(2, Participant::whereNotNull('classroom_roster_id')->firstOrFail()->session_generation);
        foreach (['one' => 'revoked', 'two' => 'active', 'three' => 'revoked'] as $token => $state) {
            $this->withCookie($cookie, $token)->get($path)->assertInertia(fn (Page $p) => $p->where('state', $state));
        }
    }

    public function test_preview_does_not_save_invalid_rows_or_merge_duplicates(): void
    {
        $this->teacher();
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['ФИО', 'Группа'], ['Иван Иванов', 'А'], ['Иван Иванов', 'А'], ['Неполная строка', '']]);
        $file = UploadedFile::fake()->create('group.xlsx');
        (new Xlsx($book))->save($file->getPathname());
        $this->post('/roster/preview', ['file' => $file])->assertSessionHasNoErrors();
        $p = session('roster_preview');
        $this->assertTrue($p['rows'][1]['duplicate']);
        $this->assertNotEmpty($p['rows'][2]['error']);
        $this->assertDatabaseCount('roster_students', 0);
        $this->post('/roster/import', ['key' => $p['key'], 'selected' => [2, 4]])->assertSessionHasErrors('file');
        $this->assertDatabaseCount('roster_students', 0);
        $d = ['key' => $p['key'], 'selected' => [2, 3]];
        $this->post('/roster/import', $d)->assertRedirect('/groups');
        $this->post('/roster/import', $d)->assertSessionHasErrors('file');
        $this->assertDatabaseCount('roster_students', 2);
    }
}
