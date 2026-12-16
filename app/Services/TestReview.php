<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\Participant;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TestReview
{
    public static function points(array $q, mixed $value, ?string $manual = null): ?BigRational
    {
        if ($value === null || $value === '' || $value === []) {
            return BigRational::zero();
        }
        if ($q['type'] === 'text') {
            return $manual === null ? null : BigRational::of($manual);
        }
        if ($q['type'] === 'numeric') {
            $number = str_replace(',', '.', trim((string) $value));
            if (! preg_match('/^[+-]?[0-9]+(?:\.[0-9]+)?$/D', $number)) {
                throw ValidationException::withMessages(['answer' => 'Введите число без единиц измерения.']);
            }
            $key = str_replace(',', '.', trim($q['key_json']['value']));

            return BigRational::of((int) BigRational::of($number)->isEqualTo($key));
        }
        $keys = $q['key_json']['indices'];
        if ($q['type'] !== 'multiple') {
            return BigRational::of((int) in_array($value, $keys, true));
        }
        $correct = count(array_intersect($value, $keys));
        $wrong = count($value) - $correct;
        $others = count($q['options_json']) - count($keys);
        $score = BigRational::ofFraction($correct, count($keys));
        if ($others > 0) {
            $score = $score->minus(BigRational::ofFraction($wrong, $others));
        }

        return $score->isNegative() ? BigRational::zero() : $score;
    }

    private static function display(BigRational $value): string
    {
        return (string) $value->toScale(2, RoundingMode::HalfUp);
    }

    private static function describe(array $q, mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (! $q['options_json']) {
            return (string) $value;
        }

        return implode(' · ', array_map(fn ($i) => $q['options_json'][$i], (array) $value));
    }

    private static function answerStatus(object $row, array $question, ?BigRational $score): string
    {
        $label = match (true) {
            $row->value_json === null => 'Без ответа',
            $score === null => 'Ожидает проверки',
            $question['type'] === 'text' => 'Проверено',
            $score->isEqualTo(1) => 'Верно',
            $score->isZero() => 'Неверно',
            default => 'Частично верно',
        };

        return ($row->locked_at === null ? 'Черновик · ' : '').$label;
    }

    public static function report(Classroom $room, object $run): array
    {
        $snapshot = json_decode(DB::table('test_run_snapshots')->where('classroom_id', $room->id)->where('id', $run->snapshot_id)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
        $pool = collect($snapshot['pool'])->keyBy('id');
        $attempts = DB::table('attempts')->where('test_run_id', $run->id)->get()->keyBy('participant_id');
        $answers = DB::table('attempt_questions')->whereIn('attempt_id', $attempts->pluck('id'))->orderBy('position')->get()->groupBy('attempt_id');
        $students = [];
        $pending = $finished = 0;
        $sum = BigRational::zero();
        foreach (Participant::where('classroom_id', $room->id)->orderBy('id')->get() as $p) {
            $a = $attempts->get($p->id);
            $student = ['id' => $p->id, 'name' => $p->name_snapshot, 'group' => $p->group_snapshot, 'online' => $p->last_seen_at && $p->last_seen_at >= now()->subSeconds(30)->toDateTimeString()];
            if (! $a) {
                $students[] = $student + ['phase' => 'missed', 'answers' => []];

                continue;
            }
            $earned = BigRational::zero();
            $details = [];
            $answered = 0;
            foreach ($answers->get($a->id, []) as $row) {
                $q = $pool[$row->question_key];
                $value = json_decode($row->value_json ?? 'null', true);
                if ($value !== null) {
                    $answered++;
                }
                $grade = self::points($q, $value, $row->manual_score);
                if ($grade === null) {
                    $pending++;
                } else {
                    $earned = $earned->plus($grade);
                }
                $key = $q['key_json']['indices'] ?? $q['key_json']['value'] ?? null;
                $details[] = ['key' => $row->question_key, 'status' => self::answerStatus($row, $q, $grade), 'id' => $row->id, 'position' => $row->position, 'text' => $q['text'], 'type' => $q['type'],
                    'value' => self::describe($q, $value), 'reference' => $q['type'] === 'text' ? $q['explanation'] : self::describe($q, $key),
                    'locked' => $row->locked_at !== null, 'score' => $grade === null ? null : self::display($grade), 'manual' => $row->manual_score];
            }
            $percent = $earned->multipliedBy(100)->dividedBy($run->total);
            if ($a->finalized_at) {
                $finished++;
                $sum = $sum->plus($percent);
            }
            $students[] = $student + ['phase' => $a->final_reason ?? 'running', 'answers' => $details, 'answered' => $answered,
                'progress' => self::display(BigRational::ofFraction($answered * 100, $run->total)),
                'points' => self::display($earned), 'percent' => self::display($percent)];
        }

        $used = $answers->collapse()->pluck('question_key')->unique();
        $columns = $pool->only($used->all())->map(fn ($q) => ['key' => $q['id'], 'text' => $q['text']])->values()->all();

        return ['room' => $room->title, 'mode' => $run->mode, 'columns' => $columns, 'id' => $run->id, 'title' => $run->mode === 'quick' ? $snapshot['pool'][0]['text'] : $run->title, 'state' => $run->state, 'version' => $run->review_version, 'total' => $run->total, 'students' => $students, 'pending' => $pending,
            'finished' => $finished, 'average' => $finished ? self::display($sum->dividedBy($finished)) : null];
    }

    public static function change(Request $request, Classroom $room, object $run): void
    {
        abort_if($run->state === 'published', 409, 'Результаты уже опубликованы.');
        $data = $request->validate(['reviewVersion' => 'required|integer']);
        abort_if($run->review_version !== (int) $data['reviewVersion'], 409, 'Оценки изменились. Проверьте обновлённый список.');
        if ($request->input('action') === 'grade') {
            $grade = $request->validate(['answerId' => 'required|integer', 'score' => ['required', 'string', 'max:100', 'regex:/^(?:0(?:[.,][0-9]+)?|1(?:[.,]0+)?)$/D']], ['score.regex' => 'Введите балл от 0 до 1, например 0,5.', 'score.required' => 'Введите оценку от 0 до 1.']);
            $row = DB::table('attempt_questions as q')->join('attempts as a', 'q.attempt_id', '=', 'a.id')->where('a.test_run_id', $run->id)->where('q.id', $grade['answerId'])->whereNotNull('q.locked_at')->whereNotNull('q.value_json')->first(['q.id', 'q.question_key']);
            abort_unless($row !== null, 409, 'Можно оценить только зафиксированный текст.');
            $payload = json_decode(DB::table('test_run_snapshots')->where('id', $run->snapshot_id)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
            abort_unless(collect($payload['pool'])->firstWhere('id', $row->question_key)['type'] === 'text', 409, 'Ответ проверяется автоматически.');
            DB::table('attempt_questions')->where('id', $row->id)->update(['manual_score' => str_replace(',', '.', $grade['score']), 'reviewer_id' => $room->teacher_id]);
            DB::table('test_runs')->where('id', $run->id)->increment('review_version');

            return;
        }
        $request->validate(['confirmed' => 'required|accepted']);
        abort_unless($run->state === 'closed', 409, 'Сначала завершите приём ответов.');
        $report = self::report($room, $run);
        abort_if($report['pending'] > 0, 409, 'Проверьте все непустые текстовые ответы.');
        foreach ($report['students'] as $s) {
            if ($s['phase'] === 'missed') {
                continue;
            }
            abort_if($s['phase'] === 'running', 409, 'Остались активные попытки.');
            // Freeze an explicit student projection. Never return the teacher report to guests.
            $result = array_intersect_key($s, array_flip(['answered', 'progress', 'points', 'percent']));
            $result['answers'] = array_map(fn ($answer) => array_intersect_key($answer, array_flip(['position', 'text', 'value', 'score'])), $s['answers']);
            DB::table('attempts')->where('test_run_id', $run->id)->where('participant_id', $s['id'])->update(['published_result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }
        DB::table('test_runs')->where('id', $run->id)->update(['state' => 'published', 'published_at' => now()->getTimestampMs()]);
    }
}
