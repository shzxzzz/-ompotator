<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class TestPreparation
{
    public static function rules(TestTemplate $template): array
    {
        $items = DB::table('template_items')->where('template_id', $template->id)->orderBy('position')->pluck('question_id')->all();
        $quotas = DB::table('template_quotas')->where('template_id', $template->id)->orderBy('topic_id')->get();
        $bank = $quotas->firstWhere('topic_id', null);

        return ['method' => $template->composition === 'fixed' ? 'fixed' : ($bank ? 'bank' : 'topics'),
            'items' => $items, 'count' => $bank?->question_count, 'quotas' => $quotas->whereNotNull('topic_id')->map(fn ($row) => ['id' => $row->topic_id, 'count' => $row->question_count])->values()->all()];
    }

    // Shared by template validation and capture. Always recheck the current bank at capture.
    public static function pool(int $owner, array $rules): array
    {
        $method = $rules['method'];
        $topics = Topic::where('teacher_id', $owner)->pluck('name', 'id');
        $query = Question::where('teacher_id', $owner)->whereIn('topic_id', $topics->keys())->orderBy('id');
        if ($method === 'fixed') {
            $query->whereIn('id', $rules['items']);
        }
        if ($method === 'topics') {
            $query->whereIn('topic_id', array_column($rules['quotas'], 'id'));
        }
        $questions = $query->get()->keyBy('id');
        if ($method === 'fixed') {
            if (! $rules['items'] || count($rules['items']) !== $questions->count()) {
                throw ValidationException::withMessages(['items' => 'Один из вопросов недоступен. Проверьте состав теста.']);
            }
            $questions = collect($rules['items'])->map(fn ($id) => $questions->get($id));
        } elseif ($method === 'bank') {
            self::capacity('банк', $rules['count'], $questions->count());
        } else {
            if (! $rules['quotas']) {
                throw ValidationException::withMessages(['quotas' => 'Задайте количество хотя бы для одной темы.']);
            }
            $counts = $questions->countBy('topic_id');
            foreach ($rules['quotas'] as $quota) {
                $id = $quota['id'];
                if (! $topics->has($id)) {
                    throw ValidationException::withMessages(['quotas' => 'Одна из тем недоступна. Выберите тему из своего банка.']);
                }
                self::capacity('тема «'.$topics[$id].'»', $quota['count'], $counts->get($id, 0));
            }
        }

        return $questions->map(fn (Question $q) => $q->only(['id', 'topic_id', 'type', 'text', 'options_json', 'key_json', 'explanation']) + ['topic' => $topics[$q->topic_id], 'points' => 1])->values()->all();
    }

    private static function capacity(string $where, int $required, int $available): void
    {
        if ($required < 1 || $required > $available) {
            throw ValidationException::withMessages(['composition' => "Недостаточно вопросов ($where). Нужно $required, доступно $available. Уменьшите количество или пополните банк."]);
        }
    }

    // Called within the launch transaction. No student endpoint may return this payload.
    public static function capture(User $owner, Classroom $room, TestTemplate $template): int
    {
        Gate::forUser($owner)->authorize('view', $room);
        Gate::forUser($owner)->authorize('view', $template);

        return DB::transaction(function () use ($owner, $room, $template) {
            $room->refresh();
            $template->refresh();
            abort_if($template->trashed() || $room->status !== 'active', 409);
            $rules = self::rules($template);
            $pool = self::pool($owner->id, $rules);
            $total = match ($rules['method']) {
                'fixed' => count($pool),'bank' => $rules['count'],'topics' => array_sum(array_column($rules['quotas'], 'count')),
                default => throw new \LogicException('Unknown test composition'),
            };
            $snapshot = ['title' => $template->title, 'mode' => $template->mode, 'settings' => $template->settings_json, 'rules' => $rules, 'pool' => $pool, 'max_points' => $total];
            if ($template->mode === 'teacher_led') {
                $snapshot['common'] = self::select($snapshot);
            }

            return DB::table('test_run_snapshots')->insertGetId(['classroom_id' => $room->id, 'template_id' => $template->id, 'payload' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => now()]);
        }, 5);
    }

    // Returns stable question IDs. E06 persists the result once per individual attempt.
    public static function draw(array $snapshot): array
    {
        return $snapshot['common'] ?? self::select($snapshot);
    }

    private static function select(array $snapshot): array
    {
        $rules = $snapshot['rules'];
        $pool = collect($snapshot['pool']);
        $chosen = match ($rules['method']) {
            'fixed' => $pool,
            'bank' => $pool->random($rules['count']),
            'topics' => collect($rules['quotas'])->flatMap(fn ($q) => $pool->where('topic_id', $q['id'])->values()->random($q['count'])->values()->all()),
            default => throw new \LogicException('Unknown test composition'),
        };
        $ids = $chosen->pluck('id')->all();
        if ($snapshot['settings']['shuffle']) {
            shuffle($ids);
        } elseif ($rules['method'] !== 'fixed') {
            sort($ids);
        }

        return $ids;
    }
}
