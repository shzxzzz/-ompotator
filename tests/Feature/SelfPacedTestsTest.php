<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use App\Models\User;
use App\Services\SelfPacedTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SelfPacedTestsTest extends TestCase
{
    use RefreshDatabase;

    private Classroom $room;

    private TestTemplate $template;

    private string $teacherUrl;

    private string $guestUrl;

    private string $path;

    private int $run;

    private array $name = ['name' => 'Первый Студент', 'group' => 'А'];

    protected function setUp(): void
    {
        parent::setUp();
        $owner = $this->teacher();
        $this->withCredentials();
        $this->room = Classroom::create(['teacher_id' => $owner->id, 'title' => 'Пара', 'public_code' => bin2hex(random_bytes(24)), 'admission_mode' => 'free']);
        $this->path = '/join/'.$this->room->public_code;
        $this->guestUrl = $this->path.'/attendance';
        $this->teacherUrl = '/classrooms/'.$this->room->id.'/attendance';
        $this->cookieFor('first')->post($this->path, $this->name)->assertRedirect();
        $topic = Topic::create(['teacher_id' => $owner->id, 'name' => 'Тема']);
        foreach (['numeric', 'text', 'boolean', 'multiple', 'single'] as $type) {
            $this->post('/questions', ['topic_id' => $topic->id, 'type' => $type, 'text' => 'Вопрос '.$type, 'options' => ['А', 'Б'], 'correct' => [1], 'value' => '12345', 'explanation' => 'Эталон'])->assertRedirect('/questions');
        }
        $this->post('/tests', ['title' => 'Тест', 'mode' => 'self_paced', 'method' => 'fixed', 'items' => Question::orderBy('id')->pluck('id')->all(), 'minutes' => 1, 'no_return' => true])->assertRedirect('/tests');
        $this->template = TestTemplate::firstOrFail();
    }

    private function cookieFor(string $token): self
    {
        return $this->withCookie('room_'.$this->room->id, $token);
    }

    private function launch(int $previous = 0): void
    {
        $this->run = $this->postJson($this->teacherUrl.'/tests', ['action' => 'launch', 'template' => $this->template->id, 'previous' => $previous])->assertOk()->json('tests.active.id');
    }

    private function act(string $action, array $fields = [])
    {
        return $this->postJson($this->guestUrl.'/tests', $fields + ['action' => $action, 'run' => $this->run, 'position' => 1, 'revision' => 0, 'version' => 0, 'mutation' => (string) Str::uuid()]);
    }

    public function test_private_snapshot_revision_replay_and_navigation_lock(): void
    {
        $this->launch();
        Question::query()->delete();
        $this->getJson($this->guestUrl)->assertJsonMissingPath('tests.templates')->assertJsonMissingPath('tests.active.task');
        $task = $this->act('start')->assertOk()->assertJsonPath('tests.active.task.text', 'Вопрос numeric')->assertDontSee('12345')->assertJsonMissingPath('tests.active.task.key_json')->json('tests.active.task');
        $this->act('start')->assertJsonPath('tests.active.task', $task);
        $this->assertDatabaseCount('attempts', 1);
        $this->assertDatabaseCount('attempt_questions', 5);
        $this->act('answer', ['answer' => '2abc'])->assertUnprocessable();
        $write = ['answer' => '0', 'mutation' => (string) Str::uuid()];
        $this->act('answer', $write)->assertJsonPath('tests.active.task.answer', '0');
        $this->act('answer', $write)->assertJsonPath('tests.active.task.revision', 1);
        $this->act('answer', ['answer' => '1'])->assertConflict()->assertJsonPath('current.tests.active.task.answer', '0');
        $this->act('answer', ['revision' => 1, 'answer' => '2,0'])->assertJsonPath('tests.active.task.revision', 2);
        $this->act('move', ['revision' => 2, 'to' => 3])->assertConflict();
        $this->act('move', ['revision' => 2, 'to' => 2])->assertJsonPath('tests.active.task.position', 2)->assertJsonMissingPath('tests.active.task.explanation');
        $this->act('move', ['position' => 2, 'version' => 1, 'to' => 1])->assertConflict();
        $this->act('answer', ['revision' => 2, 'answer' => '7'])->assertConflict();
        $this->assertNotNull(DB::table('attempt_questions')->where('position', 1)->value('locked_at'));
        $this->assertSame('"2,0"', DB::table('attempt_questions')->where('position', 1)->value('value_json'));
    }

    public function test_deadline_is_per_student_and_enforced_even_without_scheduler(): void
    {
        $this->freezeTime();
        $this->launch();
        $this->travel(2)->minutes();
        $deadline = $this->act('start')->json('tests.active.task.deadline');
        $this->assertSame(now()->getTimestampMs() + 60000, $deadline);
        $this->travel(59)->seconds();
        $this->act('answer', ['answer' => '4'])->assertOk();
        $this->cookieFor('second')->post($this->path, ['name' => 'Второй Студент', 'group' => 'А'])->assertRedirect();
        $this->act('start')->assertJsonPath('tests.active.task.answer', null)->assertJsonPath('tests.active.task.deadline', $deadline + 59000);
        $this->cookieFor('first');
        $this->travel(1)->seconds();
        $this->act('answer', ['revision' => 1, 'answer' => '5'])->assertConflict();
        $this->act('finish', ['revision' => 1, 'confirmed' => true])->assertConflict();
        $this->act('start')->assertJsonPath('tests.active.phase', 'timeout')->assertJsonMissingPath('tests.active.task');
        $this->assertDatabaseHas('attempts', ['finalized_at' => $deadline, 'final_reason' => 'timeout']);
        $this->assertDatabaseHas('attempt_questions', ['value_json' => '"4"', 'revision' => 1]);
        $this->assertSame(1, DB::table('attempts')->whereNull('finalized_at')->count());
        $this->travel(60)->seconds();
        SelfPacedTests::expire();
        $this->assertSame(2, DB::table('attempts')->where('final_reason', 'timeout')->count());
        $this->assertSame(0, DB::table('attempt_questions')->whereNull('locked_at')->count());
    }

    public function test_transfer_preserves_variant_and_draft_without_exposing_other_answers(): void
    {
        $this->template->update(['settings_json' => ['shuffle' => true, 'no_return' => false, 'minutes' => 10]]);
        $this->launch();
        $task = $this->act('start')->json('tests.active.task');
        $answer = match ($task['type']) {
            'numeric' => '5','text' => 'Текст','multiple' => [0, 1],default => 0
        };
        $this->act('answer', ['answer' => $answer])->assertOk();
        $before = DB::table('attempt_questions')->orderBy('position')->pluck('question_key')->all();
        $this->cookieFor('new')->post($this->path, $this->name + ['restore' => true])->assertRedirect();
        $this->act('start')->assertForbidden();
        $id = DB::table('guest_sessions')->where('state', 'pending')->value('id');
        $this->post('/classrooms/'.$this->room->id.'/transfer/'.$id, ['accept' => true])->assertRedirect();
        $this->act('start')->assertJsonPath('tests.active.task.answer', $answer)->assertJsonPath('tests.active.task.deadline', $task['deadline']);
        $this->assertSame($before, DB::table('attempt_questions')->orderBy('position')->pluck('question_key')->all());
        $this->assertDatabaseCount('attempts', 1);
        $this->cookieFor('first');
        $this->act('answer', ['revision' => 1, 'answer' => null])->assertForbidden();
    }

    public function test_return_and_final_submission_require_current_version(): void
    {
        $this->template->update(['settings_json' => ['shuffle' => false, 'no_return' => false, 'minutes' => null]]);
        $this->launch();
        $this->act('start')->assertJsonPath('tests.active.task.deadline', null);
        $this->act('answer', ['answer' => '3'])->assertOk();
        $this->act('move', ['to' => 2, 'revision' => 1])->assertOk();
        $this->act('move', ['to' => 1, 'position' => 2, 'version' => 1])->assertJsonPath('tests.active.task.answer', '3');
        $this->act('answer', ['revision' => 1, 'answer' => '4'])->assertConflict();
        $this->act('answer', ['revision' => 1, 'version' => 2, 'answer' => '4'])->assertOk();
        $final = ['revision' => 2, 'version' => 2];
        $this->act('finish', $final)->assertUnprocessable();
        $final['confirmed'] = true;
        $this->act('finish', $final)->assertJsonPath('tests.active.phase', 'submitted')->assertJsonMissingPath('tests.active.task');
        $this->act('finish', $final)->assertOk();
        $this->act('answer', $final + ['answer' => '6'])->assertConflict();
        $this->assertDatabaseHas('attempt_questions', ['value_json' => '"4"']);
    }

    public function test_failed_launch_leaves_room_available_and_rechecks_bank(): void
    {
        $url = $this->teacherUrl.'/tests';
        $launch = ['action' => 'launch', 'template' => $this->template->id, 'previous' => 0];
        $this->template->update(['mode' => 'teacher_led']);
        $this->postJson($url, $launch)->assertConflict();
        $this->template->update(['mode' => 'self_paced']);
        Question::firstOrFail()->delete();
        $this->postJson($url, $launch)->assertUnprocessable();
        $this->assertDatabaseCount('test_runs', 0);
        $this->assertDatabaseCount('test_run_snapshots', 0);
        $this->patch('/tests/'.$this->template->id, ['title' => 'Варианты', 'mode' => 'self_paced', 'method' => 'topics', 'quotas' => [['id' => Topic::firstOrFail()->id, 'count' => 3]], 'shuffle' => true])->assertRedirect('/tests');
        $this->launch();
        $this->act('start')->assertJsonPath('tests.active.total', 3);
        $keys = DB::table('attempt_questions')->orderBy('position')->pluck('question_key');
        $this->assertCount(3, $keys->unique());
        $this->act('start')->assertOk();
        $this->assertEquals($keys, DB::table('attempt_questions')->orderBy('position')->pluck('question_key'));
    }

    public function test_run_isolation_close_and_roles(): void
    {
        $this->launch();
        $url = $this->teacherUrl.'/tests';
        $this->act('launch')->assertForbidden();
        $this->act('close', ['confirmed' => true])->assertForbidden();
        $this->postJson($url, ['action' => 'launch', 'template' => $this->template->id, 'previous' => $this->run])->assertConflict();
        $this->act('start')->assertOk();
        $this->act('answer', ['answer' => '0'])->assertOk();
        $close = ['action' => 'close', 'run' => $this->run];
        $this->postJson($url, $close)->assertUnprocessable();
        $this->postJson($url, $close + ['confirmed' => true])->assertJsonPath('tests.active', null);
        $this->act('answer', ['revision' => 1, 'answer' => '5'])->assertConflict();
        $this->act('start')->assertConflict();
        $this->assertDatabaseHas('attempts', ['final_reason' => 'closed']);
        $this->getJson($this->guestUrl)->assertJsonPath('tests.history.0.phase', 'closed');
        $this->cookieFor('new')->post($this->path, ['name' => 'Другой Студент', 'group' => 'А']);
        $this->act('start')->assertConflict();
        $this->getJson($this->guestUrl)->assertJsonPath('tests.history.0.phase', 'missed');
        $this->cookieFor('first');
        $old = $this->run;
        $this->launch($old);
        $this->assertNotSame($old, $this->run);
        $this->act('start')->assertJsonPath('tests.active.task.answer', null);
        $this->assertDatabaseCount('attempts', 2);
        $this->teacher(User::factory()->create());
        $this->postJson($url, ['action' => 'close', 'run' => $this->run, 'confirmed' => true])->assertForbidden();
    }
}
