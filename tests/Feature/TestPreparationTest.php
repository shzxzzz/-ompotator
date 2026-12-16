<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use App\Models\User;
use App\Services\TestPreparation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class TestPreparationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Classroom $room;

    private array $base;

    private array $test = ['title' => 'Проверка', 'method' => 'fixed', 'mode' => 'self_paced', 'minutes' => 20, 'shuffle' => false, 'no_return' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->teacher();
        $this->room = Classroom::create(['teacher_id' => $this->owner->id, 'title' => 'Пара', 'public_code' => bin2hex(random_bytes(24)), 'admission_mode' => 'free']);
        $this->post('/topics', ['name' => 'Графы'])->assertRedirect();
        $this->base = ['topic_id' => Topic::firstOrFail()->id, 'text' => 'Вопрос', 'type' => 'numeric', 'value' => '2'];
    }

    private function capture(): array
    {
        $id = TestPreparation::capture($this->owner, $this->room, TestTemplate::firstOrFail());

        return json_decode(DB::table('test_run_snapshots')->where('id', $id)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_types_validation_and_exact_decimal(): void
    {
        $this->postJson('/topics', ['name' => 'графы'])->assertUnprocessable();
        $this->postJson('/questions', ['text' => '  '] + $this->base)->assertUnprocessable();
        foreach (['', '1.2.3', '1e3', '1 кг', '--1'] as $value) {
            $this->postJson('/questions', ['value' => $value] + $this->base)->assertUnprocessable();
        }
        $choice = ['type' => 'single', 'options' => ['Да', 'Нет'], 'correct' => [1]] + $this->base;
        foreach ([['correct' => []], ['correct' => [1, 0]], ['correct' => [2]], ['options' => ['Нет', 'нет']], ['options' => ['', '2']], ['type' => 'multiple', 'correct' => [0, 0]]] as $bad) {
            $this->postJson('/questions', $bad + $choice)->assertUnprocessable();
        }
        $this->assertDatabaseCount('questions', 0);
        foreach ([['2', '2'], ['2.0', '2'], [' 2,0 ', '2'], ['-0.00', '0'], ['-001,02000000000000000003', '-1.02000000000000000003']] as [$input,$value]) {
            $this->post('/questions', ['value' => $input] + $this->base)->assertRedirect('/questions');
            $this->assertSame($value, Question::latest('id')->firstOrFail()->key_json['value']);
        }
        foreach ([$choice, ['type' => 'multiple', 'correct' => [0, 1]] + $choice, ['type' => 'boolean', 'correct' => [0]] + $choice, ['type' => 'text', 'explanation' => 'Эталон'] + $this->base] as $valid) {
            $this->post('/questions', $valid)->assertRedirect('/questions');
        }
        $this->assertSame(['Верно', 'Неверно'], Question::where('type', 'boolean')->firstOrFail()->options_json);
        $q = Question::where('type', 'text')->firstOrFail();
        $this->assertNull($q->key_json);
        $this->get('/questions/'.$q->id)->assertInertia(fn (Page $p) => $p->where('question.explanation', 'Эталон'));
        $this->deleteJson('/topics/'.$this->base['topic_id'])->assertUnprocessable();
        $this->get('/tests/new')->assertInertia(fn (Page $p) => $p->missing('questions.0.key_json')->missing('questions.8.explanation'));
    }

    public function test_fixed_order_and_immutable_keys(): void
    {
        foreach (['1', '2'] as $value) {
            $this->post('/questions', ['value' => $value] + $this->base);
        }
        $ids = Question::orderByDesc('id')->pluck('id')->all();
        $this->postJson('/tests', ['items' => [$ids[0], $ids[0]]] + $this->test)->assertUnprocessable();
        $this->postJson('/tests', ['items' => $ids, 'minutes' => 0] + $this->test)->assertUnprocessable();
        $this->post('/tests', ['items' => $ids] + $this->test)->assertRedirect('/tests');
        $frozen = $this->capture();
        $this->assertSame($ids, TestPreparation::draw($frozen));
        $this->assertSame(2, $frozen['max_points']);
        $this->assertSame(20, $frozen['settings']['minutes']);
        $this->assertTrue($frozen['settings']['no_return']);
        $this->patch('/questions/'.$ids[0], ['value' => '9', 'text' => 'Новое'] + $this->base)->assertRedirect('/questions');
        $this->patch('/topics/'.$this->base['topic_id'], ['name' => 'Деревья'])->assertRedirect();
        $this->delete('/questions/'.$ids[1])->assertRedirect('/questions');
        try {
            $this->capture();
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }
        $this->patch('/tests/'.TestTemplate::firstOrFail()->id, ['title' => 'Второй', 'mode' => 'teacher_led', 'method' => 'bank', 'count' => 1] + $this->test)->assertRedirect('/tests');
        $updated = $this->capture();
        $this->assertNull($updated['settings']['minutes']);
        $this->assertFalse($updated['settings']['no_return']);
        $this->assertSame('9', $updated['pool'][0]['key_json']['value']);
        $this->delete('/tests/'.TestTemplate::firstOrFail()->id)->assertRedirect('/tests');
        $this->assertSame($frozen, json_decode(DB::table('test_run_snapshots')->orderBy('id')->value('payload'), true));
        $this->assertSame('2', $frozen['pool'][0]['key_json']['value']);
        $this->assertSame('Графы', $frozen['pool'][0]['topic']);
        $this->expectException(QueryException::class);
        DB::table('test_run_snapshots')->update(['payload' => '{}']);
    }

    public function test_topic_quotas_full_pool_and_shortage(): void
    {
        $this->post('/topics', ['name' => 'Матрицы']);
        [$a,$b] = Topic::orderBy('id')->pluck('id')->all();
        foreach ([$a, $a, $a, $b, $b] as $i => $topic) {
            $this->post('/questions', ['topic_id' => $topic, 'text' => 'Задача '.$i] + $this->base);
        }
        $template = ['method' => 'topics', 'shuffle' => true, 'quotas' => [['id' => $a, 'count' => 2], ['id' => $b, 'count' => 1]]] + $this->test;
        $this->postJson('/tests', ['method' => 'bank', 'count' => 6] + $this->test)->assertUnprocessable();
        $this->postJson('/tests', ['quotas' => [['id' => $a, 'count' => 1], ['id' => $a, 'count' => 2]]] + $template)->assertUnprocessable();
        $this->post('/tests', $template)->assertRedirect('/tests');
        $snapshot = $this->capture();
        $this->assertCount(5, $snapshot['pool']);
        $index = collect($snapshot['pool'])->pluck('topic_id', 'id');
        for ($i = 0; $i < 30; $i++) {
            $ids = TestPreparation::draw($snapshot);
            $this->assertCount(3, array_unique($ids));
            $this->assertEquals([$a => 2, $b => 1], $index->only($ids)->countBy()->all());
        }
        $this->patch('/tests/'.TestTemplate::firstOrFail()->id, ['mode' => 'teacher_led'] + $template)->assertRedirect('/tests');
        $shared = $this->capture();
        $this->assertFalse($shared['settings']['shuffle']);
        $this->assertSame($shared['common'], TestPreparation::draw($shared));
        Question::where('topic_id', $b)->delete();
        $this->assertCount(3, TestPreparation::draw($snapshot));
        try {
            $this->capture();
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Матрицы', $e->getMessage());
        }
        $this->assertDatabaseCount('test_run_snapshots', 2);
    }

    public function test_access_control_and_owner_scope(): void
    {
        $this->post('/questions', $this->base);
        $id = Question::firstOrFail()->id;
        $this->post('/tests', ['items' => [$id]] + $this->test);
        $test = TestTemplate::firstOrFail();
        $this->teacher();
        foreach (['/questions/'.$id, '/tests/'.$test->id] as $url) {
            $this->get($url)->assertForbidden();
            $this->patchJson($url, [])->assertForbidden();
            $this->deleteJson($url)->assertForbidden();
        }
        $this->postJson('/questions', $this->base)->assertUnprocessable();
        $this->postJson('/tests', ['items' => [$id]] + $this->test)->assertUnprocessable();
        $this->postJson('/tests', ['method' => 'bank', 'count' => 1] + $this->test)->assertUnprocessable();
        $this->deleteJson('/topics/'.$this->base['topic_id'])->assertForbidden();
        $this->post('/logout');
        $this->getJson('/questions/'.$id)->assertUnauthorized();
        $this->getJson('/tests/'.$test->id)->assertUnauthorized();
    }
}
