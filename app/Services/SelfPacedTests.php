<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\Participant;
use App\Models\TestTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SelfPacedTests
{
    private const STALE = 'Состояние теста изменилось. Проверьте текущий вопрос.';

    private array $snapshots = [];

    public function __construct(private Classroom $room) {}

    private function runs()
    {
        return DB::table('test_runs')->where('classroom_id', $this->room->id);
    }

    private function snapshot(int $id): array
    {
        return $this->snapshots[$id] ??= json_decode(DB::table('test_run_snapshots')->where('classroom_id', $this->room->id)->where('id', $id)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function current(object $attempt)
    {
        return DB::table('attempt_questions')->where('attempt_id', $attempt->id)->where('position', $attempt->current_position)->firstOrFail();
    }

    private function question(object $run, object $row): array
    {
        return collect($this->snapshot($run->snapshot_id)['pool'])->firstWhere('id', $row->question_key);
    }

    public function view(?Participant $student): array
    {
        $runs = $this->runs()->latest('id')->get();

        $state = ['now' => now()->getTimestampMs(), 'history' => [], 'active' => null];
        if (! $student) {
            $state['templates'] = TestTemplate::where('teacher_id', $this->room->teacher_id)->where('mode', 'self_paced')->latest('id')->get(['id', 'title']);
        }
        $ownAttempts = $student && $runs->isNotEmpty()
            ? DB::table('attempts')->where('participant_id', $student->id)->whereIn('test_run_id', $runs->pluck('id'))->get()->keyBy('test_run_id')
            : collect();
        foreach ($runs as $run) {
            $item = ['id' => $run->id, 'title' => $run->title, 'total' => $run->total, 'minutes' => $run->minutes, 'noReturn' => (bool) $run->no_return];
            if ($run->state !== 'open') {
                if ($student) {
                    $item['phase'] = $ownAttempts->get($run->id)->final_reason ?? 'missed';
                }
                $state['history'][] = $item;

                continue;
            }
            $attempts = DB::table('attempts')->where('test_run_id', $run->id);
            if (! $student) {
                $item['started'] = $attempts->count();
                $item['finished'] = $attempts->whereNotNull('finalized_at')->count();
            } else {
                $a = $ownAttempts->get($run->id);
                $item['phase'] = $a->final_reason ?? ($a ? 'running' : 'ready');
                if ($a && ! $a->finalized_at) {
                    $row = $this->current($a);
                    $q = $this->question($run, $row);
                    // Only the current prompt and this student's own input cross the guest boundary.
                    $item['task'] = ['position' => $row->position, 'version' => $a->version, 'revision' => $row->revision,
                        'deadline' => $a->deadline_at, 'text' => $q['text'], 'type' => $q['type'], 'options' => $q['options_json'],
                        'answer' => json_decode($row->value_json ?? 'null', true), 'answered' => DB::table('attempt_questions')->where('attempt_id', $a->id)->whereNotNull('value_json')->count()];
                }
            }
            $state['active'] = $item;
        }

        return $state;
    }

    public function apply(Request $request, ?Participant $student): void
    {
        $action = $request->validate(['action' => 'required|string'])['action'];
        if (! $student && $action === 'launch') {
            $data = $request->validate(['template' => 'required|integer', 'previous' => 'required|integer']);
            abort_if($this->runs()->where('state', 'open')->exists() || (int) $this->runs()->max('id') !== (int) $data['previous'], 409, 'Список тестов изменился. Проверьте занятие.');
            $template = TestTemplate::where('teacher_id', $this->room->teacher_id)->where('mode', 'self_paced')->whereKey($data['template'])->first();
            abort_unless($template !== null, 409, 'Выберите доступный самостоятельный тест.');
            $id = TestPreparation::capture($request->user(), $this->room, $template);
            $payload = $this->snapshot($id);
            DB::table('test_runs')->insert(['classroom_id' => $this->room->id, 'snapshot_id' => $id, 'title' => $payload['title'], 'total' => $payload['max_points'],
                'minutes' => $payload['settings']['minutes'], 'no_return' => $payload['settings']['no_return'], 'opened_at' => now()->getTimestampMs()]);
        } else {
            abort_unless($student ? in_array($action, ['start', 'answer', 'move', 'finish'], true) : $action === 'close', 403);
            $id = $request->validate(['run' => 'required|integer'])['run'];
            $run = $this->runs()->where('id', $id)->first();
            abort_if(! $run || $run->state !== 'open', 409, 'Приём ответов завершён.');
            if (! $student) {
                $request->validate(['confirmed' => 'required|accepted']);
                $now = now()->getTimestampMs();
                $this->runs()->where('id', $run->id)->update(['state' => 'closed', 'closed_at' => $now]);
                foreach (DB::table('attempts')->where('test_run_id', $run->id)->whereNull('finalized_at')->get() as $a) {
                    self::finalize($a, 'closed', $now);
                }
            } elseif (! $this->participate($request, $action, $run, $student)) {
                return;
            }
        }
        RoomUpdates::changed($this->room);
    }

    private function participate(Request $request, string $action, object $run, Participant $student): bool
    {
        $attempt = DB::table('attempts')->where('test_run_id', $run->id)->where('participant_id', $student->id)->first();
        if ($action === 'start') {
            if ($attempt) {
                return false;
            }
            $ids = TestPreparation::draw($this->snapshot($run->snapshot_id));
            $now = now()->getTimestampMs();
            $id = DB::table('attempts')->insertGetId(['test_run_id' => $run->id, 'participant_id' => $student->id, 'started_at' => $now,
                'deadline_at' => $run->minutes ? $now + $run->minutes * 60000 : null]);
            foreach (array_chunk($ids, 200, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $i => $key) {
                    $rows[] = ['attempt_id' => $id, 'question_key' => $key, 'position' => $i + 1];
                }
                DB::table('attempt_questions')->insert($rows);
            }

            return true;
        }
        abort_if(! $attempt, 409, 'Сначала начните тест.');
        if ($action === 'finish' && $attempt->final_reason === 'submitted') {
            return false;
        }
        abort_if($attempt->finalized_at !== null, 409, 'Попытка уже завершена.');
        $data = $request->validate(['position' => 'required|integer', 'version' => 'required|integer', 'revision' => 'required|integer']);
        abort_if($attempt->current_position !== (int) $data['position'] || $attempt->version !== (int) $data['version'], 409, self::STALE);
        $row = $this->current($attempt);
        abort_if($row->locked_at !== null, 409, self::STALE);
        $next = $attempt->current_position;
        $mutation = $value = null;
        if ($action === 'answer') {
            $mutation = $request->validate(['mutation' => 'required|uuid', 'answer' => 'present'])['mutation'];
            if ($row->mutation_id === $mutation) {
                return false;
            }
        }
        abort_if($row->revision !== (int) $data['revision'], 409, 'Ответ изменился в другой вкладке. Загружена сохранённая версия.');
        if ($action === 'answer') {
            $value = $this->value($request->input('answer'), $this->question($run, $row));
        }
        if ($action === 'finish') {
            $request->validate(['confirmed' => 'required|accepted']);
        }
        if ($action === 'move') {
            $next = (int) $request->validate(['to' => 'required|integer|min:1|max:'.$run->total])['to'];
            abort_if($run->no_return && $next !== $row->position + 1, 409, 'В этом тесте можно двигаться только вперёд.');
        }
        $now = now()->getTimestampMs();
        abort_if($attempt->deadline_at !== null && $now >= $attempt->deadline_at, 409, 'Время истекло. Сохранены последние подтверждённые ответы.');
        if ($action === 'finish') {
            self::finalize($attempt, 'submitted', $now);
        } elseif ($action === 'move') {
            if ($run->no_return) {
                DB::table('attempt_questions')->where('id', $row->id)->update(['locked_at' => $now]);
            }
            DB::table('attempts')->where('id', $attempt->id)->update(['current_position' => $next, 'version' => $attempt->version + 1]);
        } else {
            DB::table('attempt_questions')->where('id', $row->id)->update(['value_json' => $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR), 'saved_at' => $now, 'mutation_id' => $mutation, 'revision' => $row->revision + 1]);
        }

        return true;
    }

    private function value(mixed $value, array $question): mixed
    {
        if ($value === null || $value === '' || ($question['type'] === 'multiple' && $value === [])) {
            return null;
        }
        switch ($question['type']) {
            case 'text':
                if (is_string($value) && mb_strlen($value) <= 10000) {
                    return $value;
                }
                break;
            case 'numeric':
                if (is_string($value) && strlen($value) <= 200 && preg_match('/^[+-]?[0-9]+(?:[.,][0-9]+)?$/D', $value)) {
                    return $value;
                }
                throw ValidationException::withMessages(['answer' => 'Введите число без единиц измерения, например 2,5.']);
            case 'multiple':
                if (! is_array($value) || ! array_is_list($value) || count($value) > count($question['options_json'])) {
                    break;
                }
                foreach ($value as $index) {
                    if (! is_int($index) || ! isset($question['options_json'][$index])) {
                        break 2;
                    }
                }
                if (count(array_unique($value)) === count($value)) {
                    return $value;
                }
                break;
            default:
                if (is_int($value) && isset($question['options_json'][$value])) {
                    return $value;
                }
        }
        throw ValidationException::withMessages(['answer' => 'Проверьте формат ответа.']);
    }

    private static function finalize(object $attempt, string $reason, int $now): void
    {
        if ($attempt->deadline_at !== null && $now >= $attempt->deadline_at) {
            $reason = 'timeout';
            $now = $attempt->deadline_at;
        }
        DB::table('attempts')->where('id', $attempt->id)->whereNull('finalized_at')->update(['finalized_at' => $now, 'final_reason' => $reason]);
        DB::table('attempt_questions')->where('attempt_id', $attempt->id)->whereNull('locked_at')->update(['locked_at' => $now]);
    }

    public static function expire(?int $roomId = null): void
    {
        $due = fn () => DB::table('attempts as a')->join('test_runs as r', 'a.test_run_id', '=', 'r.id')
            ->whereNull('a.finalized_at')->where('a.deadline_at', '<=', now()->getTimestampMs())->where('r.state', 'open');
        $rooms = $due()->when($roomId, fn ($q) => $q->where('r.classroom_id', $roomId))->distinct()->pluck('r.classroom_id');
        foreach ($rooms as $id) {
            DB::transaction(function () use ($id, $due) {
                DB::update('UPDATE classrooms SET version=version WHERE id=?', [$id]);
                $attempts = $due()->where('r.classroom_id', $id)->get(['a.*']);
                if ($attempts->isEmpty()) {
                    return;
                }
                foreach ($attempts as $a) {
                    self::finalize($a, 'timeout', now()->getTimestampMs());
                }
                RoomUpdates::changed(Classroom::findOrFail($id));
            }, 5);
        }
    }
}
