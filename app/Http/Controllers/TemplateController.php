<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use App\Services\TestPreparation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class TemplateController
{
    public function editor(Request $request, ?TestTemplate $template = null)
    {
        if ($template) {
            Gate::authorize('view', $template);
        }
        $owner = $request->user()->id;

        return Inertia::render('TemplateEditor', [
            'template' => $template ? $template->only(['id', 'title', 'mode', 'settings_json']) + TestPreparation::rules($template) : null,
            'topics' => Topic::where('teacher_id', $owner)->orderBy('id')->get(['id', 'name']),
            'questions' => Question::where('teacher_id', $owner)->orderBy('id')->get(['id', 'topic_id', 'text', 'type', 'options_json']),
        ]);
    }

    public function save(Request $request, ?TestTemplate $template = null)
    {
        if ($template) {
            Gate::authorize('view', $template);
        }
        $owner = $request->user()->id;
        $data = $request->validate([
            'title' => 'required|string|max:150', 'mode' => 'required|in:self_paced,teacher_led', 'method' => 'required|in:fixed,bank,topics',
            'items' => 'exclude_unless:method,fixed|required|array|list|min:1', 'items.*' => 'integer|distinct|min:1',
            'count' => 'exclude_unless:method,bank|required|integer|min:1',
            'quotas' => 'exclude_unless:method,topics|required|array|list|min:1', 'quotas.*' => 'array:id,count',
            'quotas.*.id' => 'required|integer|distinct|min:1', 'quotas.*.count' => 'required|integer|min:1',
            'shuffle' => 'sometimes|boolean', 'no_return' => 'sometimes|boolean', 'minutes' => 'nullable|integer|min:1|max:525600',
        ], ['title.required' => 'Введите название теста.', 'items.required' => 'Выберите вопросы.', 'items.*.distinct' => 'Вопросы не должны повторяться.', 'quotas.required' => 'Выберите хотя бы одну тему.', 'quotas.*.id.distinct' => 'Тема не должна повторяться.', 'count.min' => 'Нужен хотя бы один вопрос.', 'minutes.min' => 'Таймер должен быть не меньше минуты.', 'minutes.max' => 'Таймер не может превышать год.', 'minutes.integer' => 'Введите целое число минут.']);
        $self = $data['mode'] === 'self_paced';
        $settings = ['shuffle' => $self && $request->boolean('shuffle'), 'no_return' => $self && $request->boolean('no_return'), 'minutes' => $self && isset($data['minutes']) ? (int) $data['minutes'] : null];
        DB::transaction(function () use ($template, $owner, $data, $settings) {
            TestPreparation::pool($owner, $data);
            $test = $template?->refresh() ?? new TestTemplate(['teacher_id' => $owner]);
            abort_if($test->trashed(), 409);
            $test->fill(['title' => $data['title'], 'composition' => $data['method'] === 'fixed' ? 'fixed' : 'random', 'mode' => $data['mode'], 'settings_json' => $settings])->save();
            DB::table('template_items')->where('template_id', $test->id)->delete();
            DB::table('template_quotas')->where('template_id', $test->id)->delete();
            if ($data['method'] === 'fixed') {
                foreach ($data['items'] as $i => $id) {
                    DB::table('template_items')->insert(['template_id' => $test->id, 'question_id' => $id, 'position' => $i + 1]);
                }
            } else {
                $quotas = $data['method'] === 'bank' ? [['id' => null, 'count' => $data['count']]] : $data['quotas'];
                foreach ($quotas as $quota) {
                    DB::table('template_quotas')->insert(['template_id' => $test->id, 'topic_id' => $quota['id'], 'question_count' => $quota['count']]);
                }
            }
        }, 5);

        return redirect('/tests')->with('status', 'Шаблон теста сохранён.');
    }

    public function remove(TestTemplate $template)
    {
        Gate::authorize('view', $template);
        DB::transaction(function () use ($template) {
            DB::table('template_items')->where('template_id', $template->id)->delete();
            DB::table('template_quotas')->where('template_id', $template->id)->delete();
            $template->delete();
        });

        return redirect('/tests')->with('status', 'Шаблон удалён.');
    }
}
