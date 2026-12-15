<?php

namespace Tests\Feature;

use App\Data\ClassroomData;
use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\Participant;
use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function room(User $user, array $attributes = []): Classroom
    {
        return Classroom::create(['teacher_id' => $user->id, 'title' => 'Занятие', 'public_code' => bin2hex(random_bytes(32)), ...$attributes]);
    }

    public function test_five_sections_have_real_empty_states(): void
    {
        $this->teacher();
        foreach (['classrooms', 'groups', 'questions', 'tests', 'archive'] as $section) {
            $this->get('/'.$section)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Workspace')->where('section', $section)->where('items.total', 0));
        }
    }

    public function test_owners_are_isolated_in_lists_and_object_endpoints(): void
    {
        $owner = $this->teacher();
        $other = User::factory()->create();
        $mine = $this->room($owner);
        $foreign = $this->room($other, ['title' => 'Чужое занятие']);
        $group = ClassGroup::create(['teacher_id' => $owner->id, 'name' => 'ИВТ-01']);
        $foreignGroup = ClassGroup::create(['teacher_id' => $other->id, 'name' => 'Чужая группа']);
        $this->get('/classrooms?role=admin&teacher_id='.$other->id)->assertInertia(fn (Assert $p) => $p->where('items.total', 1)->where('items.data.0.id', $mine->id)->missing('auth.user.password')->missing('auth.user.session_version'));
        $this->getJson('/api/classrooms/'.$mine->id)->assertOk()->assertJsonPath('title', 'Занятие')->assertJsonMissingPath('teacher_id');
        $this->getJson('/api/classrooms/'.$foreign->id)->assertForbidden();
        $this->getJson('/api/groups/'.$group->id)->assertExactJson(['id' => $group->id, 'name' => 'ИВТ-01']);
        $this->getJson('/api/groups/'.$foreignGroup->id)->assertForbidden();
        $this->getJson('/api/groups/999999')->assertNotFound();
        $this->get('/groups')->assertInertia(fn (Assert $p) => $p->where('items.total', 1)->where('items.data.0.name', 'ИВТ-01'));
    }

    public function test_questions_and_templates_do_not_expose_keys_or_other_owners(): void
    {
        $owner = $this->teacher();
        $other = User::factory()->create();
        foreach ([$owner, $other] as $user) {
            $topic = Topic::create(['teacher_id' => $user->id, 'name' => 'Тема']);
            $question = Question::create(['teacher_id' => $user->id, 'topic_id' => $topic->id, 'type' => 'numeric', 'text' => 'Вопрос', 'key_json' => ['value' => '42'], 'explanation' => 'Секрет']);
            TestTemplate::create(['teacher_id' => $user->id, 'title' => 'Тест', 'settings_json' => ['secret' => 'hidden']]);
            $this->assertSame($user->id === $owner->id, Gate::forUser($owner)->allows('view', $question));
        }
        $this->get('/questions')->assertInertia(fn (Assert $p) => $p->where('items.total', 1)->missing('items.data.0.key_json')->missing('items.data.0.explanation'));
        $this->get('/tests')->assertInertia(fn (Assert $p) => $p->where('items.total', 1)->missing('items.data.0.settings_json'));
    }

    public function test_archive_and_active_rooms_are_separate(): void
    {
        $owner = $this->teacher();
        $this->room($owner);
        $ended = $this->room($owner, ['title' => 'Завершённое', 'status' => 'ended', 'ended_at' => now()]);
        $this->get('/classrooms')->assertInertia(fn (Assert $p) => $p->where('items.total', 1)->where('items.data.0.status', 'active'));
        $this->get('/archive')->assertInertia(fn (Assert $p) => $p->where('items.total', 1)->where('items.data.0.id', $ended->id));
    }

    public function test_search_treats_wildcards_literally_and_paginates(): void
    {
        $owner = $this->teacher();
        for ($i = 1; $i <= 17; $i++) {
            ClassGroup::create(['teacher_id' => $owner->id, 'name' => 'Группа '.$i]);
        }
        ClassGroup::create(['teacher_id' => $owner->id, 'name' => '100%_\\']);
        $this->get('/groups?page=2')->assertInertia(fn (Assert $p) => $p->where('items.total', 18)->has('items.data', 3));
        foreach (['%', '_', '\\'] as $query) {
            $this->get('/groups?q='.urlencode($query))->assertInertia(fn (Assert $p) => $p->where('items.total', 1)->where('items.data.0.name', '100%_\\'));
        }
        $this->getJson('/groups?q[]=invalid')->assertUnprocessable();
        $this->getJson('/groups?q='.str_repeat('a', 101))->assertUnprocessable();
    }

    public function test_student_serializer_contains_no_identity_keys_or_room_code(): void
    {
        $owner = $this->teacher();
        $room = $this->room($owner);
        Participant::create(['classroom_id' => $room->id, 'name_snapshot' => 'Не передавать', 'group_snapshot' => 'ИВТ', 'added_manually' => true]);
        $room->setAttribute('key_json', ['answer' => 'secret']);
        $this->assertSame(['title' => 'Занятие', 'status' => 'active', 'attendanceOpen' => false, 'queueOpen' => false], ClassroomData::forStudent($room));
    }

    public function test_profile_requires_current_password_and_owns_only_safe_fields(): void
    {
        $user = $this->teacher();
        $other = User::factory()->create();
        $this->patchJson('/profile', ['name' => 'New', 'email' => 'new@example.test', 'current_password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->patchJson('/profile', ['name' => 'New', 'email' => $other->email, 'current_password' => 'FixtureSecret12345'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->patchJson('/profile', ['name' => 'New', 'email' => ['invalid'], 'current_password' => 'FixtureSecret12345'])->assertUnprocessable();
        $this->patch('/profile', ['name' => ' Новое имя ', 'email' => ' NEW@example.test ', 'current_password' => 'FixtureSecret12345', 'session_version' => 99, 'id' => $other->id, 'password' => 'injected'])->assertRedirect()->assertSessionHas('status');
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertSame('Новое имя', $user->fresh()->name);
        $this->assertSame(1, $user->fresh()->session_version);
        $this->assertNotSame('Новое имя', $other->fresh()->name);
    }
}
