<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use App\Services\RoomReport;
use App\Services\TestReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class TestReviewTest extends TestCase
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
        foreach (['numeric', 'text'] as $type) {
            $this->post('/questions', ['topic_id' => $topic->id, 'type' => $type, 'text' => 'Вопрос '.$type, 'options' => ['А', 'Б'], 'correct' => [1], 'value' => '12345', 'explanation' => 'Эталон'])->assertRedirect('/questions');
        }
        $this->post('/tests', ['title' => 'Тест', 'mode' => 'self_paced', 'method' => 'fixed', 'items' => Question::orderBy('id')->pluck('id')->all()])->assertRedirect('/tests');
        $this->template = TestTemplate::firstOrFail();
    }

    private function cookieFor(string $token): self
    {
        return $this->withCookie('room_'.$this->room->id, $token);
    }

    private string $report;

    private function launch(string $mode = 'self_paced'): void
    {
        $this->template->update(['mode' => $mode]);
        $this->run = $this->postJson($this->teacherUrl.'/tests', ['action' => 'launch', 'previous' => 0, 'mode' => $mode, 'template' => $this->template->id])->assertOk()->json('tests.active.id');
        $this->report = '/classrooms/'.$this->room->id.'/reviews/'.$this->run;
        $this->act('start')->assertOk();
    }

    private function act(string $action, array $fields = [])
    {
        return $this->postJson($this->guestUrl.'/tests', $fields + ['action' => $action, 'run' => $this->run, 'position' => 1, 'revision' => 0, 'version' => 0, 'mutation' => (string) Str::uuid()]);
    }

    private function manage(string $action, array $fields = [])
    {
        return $this->postJson($this->teacherUrl.'/tests', $fields + ['action' => $action, 'run' => $this->run, 'reviewVersion' => 0, 'confirmed' => true]);
    }

    public function test_quick_questions_are_independent_of_timed_test_and_of_each_other(): void
    {
        $this->template->update(['settings_json' => ['minutes' => 5, 'shuffle' => false, 'no_return' => false]]);
        $this->launch();
        $task = $this->act('answer', ['answer' => '12345'])->assertOk()->json('tests.active.task');
        $this->assertNotNull($task['deadline']);
        $ask = ['quick' => true, 'previous' => 0, 'type' => 'text', 'text' => 'Что такое объект?', 'explanation' => 'Эталон'];
        $this->act('launch', $ask)->assertForbidden();
        $id = $this->manage('launch', $ask)->assertOk()->json('quick.active.id');
        $this->manage('launch', $ask)->assertConflict();
        $this->manage('close', ['run' => $id])->assertConflict();
        $first = ['quick' => true, 'run' => $id];
        $this->act('start', $first)->assertJsonMissingPath('quick.active.task.explanation')->assertJsonMissingPath('quick.active.task.key_json');
        $this->act('answer', $first + ['answer' => 'Экземпляр класса'])->assertJsonPath('tests.active.task', $task);
        $this->act('finish', $first)->assertForbidden();
        $url = '/classrooms/'.$this->room->id.'/reviews/'.$id;
        $answerId = $this->getJson($url)->assertJsonPath('students.0.answers.0.locked', false)->assertJsonPath('students.0.answers.0.value', 'Экземпляр класса')->json('students.0.answers.0.id');
        $this->manage('close', $first)->assertOk();
        $this->manage('publish', $first)->assertConflict();
        $this->act('answer', $first + ['answer' => 'Поздно'])->assertConflict();
        $next = $this->manage('launch', ['previous' => $id, 'type' => 'numeric', 'value' => '2'] + $ask)->assertOk()->json('quick.active.id');
        $this->manage('grade', $first + ['answerId' => $answerId, 'score' => '0,75'])->assertOk();
        $this->manage('publish', $first + ['reviewVersion' => 1])->assertOk();
        $this->getJson($this->guestUrl)->assertJsonPath('quick.history.0.result.percent', '75.00')->assertJsonPath('quick.active.id', $next)->assertJsonPath('tests.active.task', $task);
        $this->manage('close')->assertOk();
        $this->manage('publish')->assertOk();
        $this->getJson($this->guestUrl)->assertJsonPath('tests.history.0.result.points', '1.00')->assertJsonPath('quick.active.id', $next);
    }

    public function test_all_quick_question_keys_and_guided_navigation(): void
    {
        $this->launch('teacher_led');
        $this->manage('next', ['step' => 0, 'accepting' => false])->assertOk();
        $this->act('answer', ['version' => 1, 'answer' => '2'])->assertOk();
        $previous = 0;
        foreach ([['single', 0, '100.00'], ['multiple', [0], '50.00'], ['boolean', 0, '100.00'], ['numeric', '2,00', '100.00']] as [$type,$value,$expected]) {
            $id = $this->manage('launch', ['quick' => true, 'type' => $type, 'text' => 'Вопрос', 'options' => ['А', 'Б', 'В'], 'correct' => $type === 'multiple' ? [0, 1] : [0], 'value' => '2', 'previous' => $previous])->assertOk()->json('quick.active.id');
            $fields = ['quick' => true, 'run' => $id];
            $this->act('start', $fields)->assertOk();
            $this->act('answer', $fields + ['answer' => $value])->assertOk();
            $this->manage('close', $fields)->assertOk();
            $this->manage('publish', $fields)->assertOk();
            $this->getJson($this->guestUrl)->assertJsonPath('quick.history.0.result.percent', $expected)->assertJsonPath('tests.active.task.position', 1)->assertJsonPath('tests.active.task.answer', '2');
            $previous = $id;
        }
    }

    public function test_end_closes_every_activity_and_preserves_grading_and_snapshot(): void
    {
        $base = '/classrooms/'.$this->room->id;
        $this->postJson($this->teacherUrl, ['open' => true, 'epoch' => 0])->assertOk();
        $this->postJson($this->guestUrl, ['epoch' => 1, 'revision' => 0])->assertOk();
        $this->postJson($this->teacherUrl.'/queue', ['action' => 'toggle', 'open' => true, 'epoch' => 0])->assertOk();
        $this->postJson($this->guestUrl.'/queue', ['action' => 'join', 'revision' => 0, 'epoch' => 1, 'reason' => DB::table('queue_reasons')->value('id'), 'reasonRevision' => 0])->assertOk();
        $this->launch();
        $this->act('answer', ['answer' => '12345'])->assertOk();
        $quick = $this->manage('launch', ['quick' => true, 'type' => 'text', 'text' => 'Текст', 'previous' => 0])->assertOk()->json('quick.active.id');
        $fields = ['quick' => true, 'run' => $quick];
        $this->act('start', $fields)->assertOk();
        $this->act('answer', $fields + ['answer' => '=SUM(1,2)'])->assertOk();
        $this->postJson($base.'/finish', [])->assertUnprocessable();
        $this->assertDatabaseCount('active_queue_entries', 1);
        $this->post($base.'/finish', ['confirmed' => true])->assertRedirect($base);
        $this->assertDatabaseCount('active_queue_entries', 0);
        $this->assertDatabaseMissing('attempt_questions', ['locked_at' => null]);
        $this->assertDatabaseMissing('test_runs', ['state' => 'open']);
        $this->assertDatabaseHas('classrooms', ['id' => $this->room->id, 'status' => 'ended', 'attendance_open' => false, 'queue_open' => false]);
        $this->getJson($this->guestUrl)->assertJsonPath('queue', null)->assertJsonPath('mine.present', true);
        $this->act('answer', ['answer' => '0'])->assertConflict();
        $this->get('/archive')->assertInertia(fn ($page) => $page->where('items.data.0.id', $this->room->id));
        $before = $this->getJson($this->report)->assertJsonPath('students.0.percent', '50.00')->assertJsonPath('students.0.answers.1.status', 'Без ответа')->json();
        Question::query()->update(['text' => 'Изменённый вопрос']);
        $this->getJson($this->report)->assertJsonPath('columns', $before['columns'])->assertJsonPath('students.0.answers', $before['students'][0]['answers']);
        $answer = $this->getJson($base.'/reviews/'.$quick)->assertJsonPath('pending', 1)->json('students.0.answers.0.id');
        $this->manage('grade', $fields + ['answerId' => $answer, 'score' => '0.75'])->assertOk();
        $this->manage('publish', $fields + ['reviewVersion' => 1])->assertOk();
        $this->getJson($this->guestUrl)->assertJsonPath('quick.history.0.result.percent', '75.00');
        $this->cookieFor('late')->post($this->path, $this->name)->assertForbidden();
        $this->teacher();
        $this->post($base.'/finish', ['confirmed' => true])->assertForbidden();
        $this->get($base.'/reports/attendance/pdf')->assertForbidden();
        $this->get($base.'/reports/'.$quick.'/xlsx')->assertForbidden();
    }

    public function test_exports_match_report_and_neutralize_formulas(): void
    {
        $this->launch();
        $this->act('answer', ['answer' => '12345'])->assertOk();
        $this->act('move', ['revision' => 1, 'to' => 2])->assertOk();
        $this->act('answer', ['position' => 2, 'version' => 1, 'answer' => '=SUM(1,2)'])->assertOk();
        $this->manage('close')->assertOk();
        $url = '/classrooms/'.$this->room->id.'/reports/'.$this->run;
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            file_put_contents($file, $this->get($url.'/xlsx')->assertOk()->streamedContent());
            $book = IOFactory::load($file);
            $this->assertSame(['Сводка', 'Ответы'], $book->getSheetNames());
            $this->assertStringContainsString('Предварительный', $book->getSheet(0)->getCell('A4')->getValue());
            $this->assertEquals(50, $book->getSheet(0)->getCell('G8')->getValue());
            $cell = $book->getSheet(1)->getCell('G9');
            $this->assertSame('=SUM(1,2)', $cell->getValue());
            $this->assertSame('s', $cell->getDataType());
        } finally {
            unlink($file);
        }
        $pdf = $this->get($url.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThanOrEqual(2, preg_match_all('~/Type\s*/Page\b~', $pdf));
    }

    public function test_random_variants_match_columns_by_snapshot_key_not_position(): void
    {
        $this->post('/tests', ['title' => 'Выборка', 'mode' => 'self_paced', 'method' => 'bank', 'count' => 1])->assertRedirect('/tests');
        $this->template = TestTemplate::latest('id')->firstOrFail();
        $this->launch();
        $this->cookieFor('second')->post($this->path, ['name' => 'Второй Студент', 'group' => 'Б'])->assertRedirect();
        $this->act('start')->assertOk();
        // Pin two valid one-question draws so this check does not depend on chance.
        $ids = Question::orderBy('id')->pluck('id');
        foreach (DB::table('attempt_questions')->orderBy('id')->get() as $i => $row) {
            DB::table('attempt_questions')->where('id', $row->id)->update(['question_key' => $ids[$i]]);
        }
        $this->manage('close')->assertOk();
        $r = $this->getJson($this->report)->assertJsonCount(2, 'columns')->assertJsonPath('students.0.answers.0.key', $ids[0])->assertJsonPath('students.1.answers.0.key', $ids[1])->json();
        $rows = RoomReport::results($this->room, $r)['details'];
        $this->assertSame(['Без ответа', 'Не назначен', 'Не назначен', 'Без ответа'], array_column(array_slice($rows, 1), 8));
    }

    public function test_exact_partial_credit_and_decimal_normalization(): void
    {
        $q = ['type' => 'multiple', 'options_json' => range(0, 5), 'key_json' => ['indices' => [0, 1, 2, 3]]];
        foreach ([[[], 0], [[0, 1], '0.5'], [[0, 1, 2, 3], 1], [[0, 1, 2, 4], '0.25'], [[0, 1, 2, 3, 4, 5], 0], [[4], 0]] as [$answer,$expected]) {
            $this->assertTrue(TestReview::points($q, $answer)->isEqualTo($expected));
        }
        $q['options_json'] = range(0, 3);
        $this->assertTrue(TestReview::points($q, [0, 1, 2])->isEqualTo('0.75'));
        $number = ['type' => 'numeric', 'key_json' => ['value' => '2']];
        foreach (['2', ' 2,0 ', '2.00'] as $value) {
            $this->assertTrue(TestReview::points($number, $value)->isEqualTo(1));
        }
        $this->assertTrue(TestReview::points($number, '2.0000000000000000001')->isZero());
        $number['key_json']['value'] = '0';
        $this->assertTrue(TestReview::points($number, null)->isZero());
        $this->assertTrue(TestReview::points($number, '0')->isEqualTo(1));
    }

    public function test_manual_grading_publication_and_private_result_in_ended_room(): void
    {
        $this->launch();
        $this->act('answer', ['answer' => '0'])->assertOk();
        $this->act('move', ['revision' => 1, 'to' => 2])->assertOk();
        $this->act('answer', ['position' => 2, 'version' => 1, 'answer' => 'Мой ответ'])->assertOk();
        $report = $this->getJson($this->report)->assertJsonPath('average', null)->assertJsonPath('students.0.progress', '100.00')->assertJsonPath('students.0.answers.1.locked', false);
        $grade = ['answerId' => $report->json('students.0.answers.1.id'), 'score' => '0,5'];
        $this->manage('grade', $grade)->assertConflict();
        $this->manage('publish')->assertConflict();
        $this->act('finish', ['position' => 2, 'version' => 1, 'revision' => 1, 'confirmed' => true])->assertOk();
        $this->cookieFor('second')->post($this->path, ['name' => 'Другой Студент', 'group' => 'А'])->assertRedirect();
        $this->manage('close')->assertOk();
        $this->manage('publish')->assertConflict();
        $this->cookieFor('first')->getJson($this->guestUrl)->assertJsonMissingPath('tests.history.0.result')->assertDontSee('Эталон', false);
        $this->manage('grade', ['score' => '1.01'] + $grade)->assertUnprocessable();
        $this->act('grade', $grade)->assertForbidden();
        DB::table('classrooms')->where('id', $this->room->id)->update(['status' => 'ended']);
        $this->manage('grade', $grade)->assertOk();
        $this->manage('publish')->assertConflict();
        $this->getJson($this->report)->assertJsonPath('average', '25.00')->assertJsonPath('finished', 1)->assertJsonPath('students.1.phase', 'missed');
        $this->manage('publish', ['reviewVersion' => 1])->assertOk();
        $this->manage('grade', $grade + ['reviewVersion' => 1])->assertConflict();
        $this->getJson($this->guestUrl)->assertJsonPath('tests.history.0.result.percent', '25.00')->assertJsonPath('tests.history.0.result.answers.1.value', 'Мой ответ')->assertJsonMissingPath('tests.history.0.result.answers.1.reference');
        $this->get($this->path)->assertInertia(fn ($page) => $page->where('canReadResults', true));
        DB::table('guest_sessions')->where('token_hash', hash('sha256', 'first'))->update(['revoked_at' => now()]);
        $this->getJson($this->guestUrl)->assertForbidden();
        $this->cookieFor('second')->getJson($this->guestUrl)->assertJsonMissingPath('tests.history.0.result');
        $this->cookieFor('unknown')->getJson($this->guestUrl)->assertForbidden();
        $this->teacher();
        $this->getJson($this->report)->assertForbidden();
    }

    public function test_guided_progress_and_locked_steps_for_late_participants(): void
    {
        $this->launch('teacher_led');
        $this->act('answer', ['answer' => '1'])->assertConflict();
        $this->manage('next', ['step' => 0, 'accepting' => false])->assertOk();
        $this->act('answer', ['version' => 1, 'position' => 2, 'answer' => 'Будущий'])->assertConflict();
        $this->act('answer', ['version' => 1, 'answer' => '0'])->assertOk();
        $this->manage('pause', ['step' => 1, 'accepting' => true])->assertOk();
        $this->act('answer', ['version' => 1, 'revision' => 1, 'answer' => '12345'])->assertConflict();
        $this->manage('next', ['step' => 1, 'accepting' => false])->assertOk();
        $this->act('move', ['version' => 3, 'position' => 2, 'to' => 1])->assertConflict();
        $this->act('answer', ['version' => 3, 'position' => 2, 'answer' => 'Ошибка'])->assertOk();
        $this->cookieFor('late')->post($this->path, ['name' => 'Второй Студент', 'group' => 'А'])->assertRedirect();
        $this->act('start')->assertJsonPath('tests.active.task.position', 2);
        $this->act('answer', ['answer' => '12345'])->assertConflict();
        $this->manage('close')->assertOk();
        $report = $this->getJson($this->report)->assertJsonPath('pending', 1)->assertJsonPath('students.1.answers.0.locked', true)->assertJsonPath('students.1.answers.1.score', '0.00');
        $this->manage('grade', ['answerId' => $report->json('students.0.answers.1.id'), 'score' => '0'])->assertOk();
        $this->manage('publish', ['reviewVersion' => 1])->assertOk();
        $this->cookieFor('first')->getJson($this->guestUrl)->assertJsonPath('tests.history.0.result.progress', '100.00')->assertJsonPath('tests.history.0.result.percent', '0.00');
    }
}
