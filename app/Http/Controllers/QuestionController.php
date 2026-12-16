<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\Topic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class QuestionController
{
    public function topic(Request $request, ?Topic $topic = null)
    {
        if ($topic) {
            Gate::authorize('view', $topic);
        }
        $owner = $request->user()->id;
        $name = $request->validate(['name' => 'required|string|max:100'], ['name.required' => 'Введите название темы.', 'name.max' => 'До 100 символов.'])['name'];
        DB::transaction(function () use ($topic, $name, $owner) {
            foreach (Topic::where('teacher_id', $owner)->get() as $other) {
                if ($other->id !== $topic?->id && mb_strtolower($other->name) === mb_strtolower($name)) {
                    throw ValidationException::withMessages(['name' => 'Такая тема уже есть.']);
                }
            }
            ($topic ?? new Topic(['teacher_id' => $owner]))->fill(['name' => $name])->save();
        }, 5);

        return back();
    }

    public function removeTopic(Topic $topic)
    {
        Gate::authorize('view', $topic);
        DB::transaction(function () use ($topic) {
            if (Question::where('topic_id', $topic->id)->exists() || DB::table('template_quotas')->where('topic_id', $topic->id)->exists()) {
                throw ValidationException::withMessages(['name' => 'Тема используется. Сначала перенесите вопросы и измените квоты тестов.']);
            }
            $topic->delete();
        }, 5);

        return back();
    }

    public function editor(Request $request, ?Question $question = null)
    {
        if ($question) {
            Gate::authorize('view', $question);
        }

        return Inertia::render('QuestionEditor', [
            'question' => $question?->only(['id', 'topic_id', 'type', 'text', 'options_json', 'key_json', 'explanation']),
            'topics' => Topic::where('teacher_id', $request->user()->id)->orderBy('id')->get(['id', 'name']),
        ]);
    }

    public function save(Request $request, ?Question $question = null)
    {
        if ($question) {
            Gate::authorize('view', $question);
        }
        $owner = $request->user()->id;
        $data = $request->validate(['topic_id' => 'required|integer', 'type' => 'required|in:single,multiple,boolean,text,numeric', 'text' => 'required|string|max:10000'], [
            'topic_id.required' => 'Выберите тему.', 'text.required' => 'Введите вопрос.', 'text.max' => 'Вопрос длиннее 10 000 символов.', 'type.in' => 'Выберите тип вопроса.',
        ]);
        $type = $data['type'];
        $options = $key = $explanation = null;
        if ($type === 'numeric') {
            $number = $request->validate(['value' => ['required', 'string', 'max:200', 'regex:/^[+-]?[0-9]+(?:[.,][0-9]+)?$/D']], [
                'value.required' => 'Укажите правильное число.', 'value.regex' => 'Введите число без единиц измерения, например −2,5 (с обычным знаком минус).', 'value.max' => 'Допустимо до 200 символов.',
            ])['value'];
            [$whole,$fraction] = array_pad(explode('.', str_replace(',', '.', ltrim($number, '+-'))), 2, '');
            $fraction = rtrim($fraction, '0');
            $value = (ltrim($whole, '0') ?: '0').($fraction !== '' ? '.'.$fraction : '');
            $key = ['value' => ($value !== '0' && str_starts_with($number, '-') ? '-' : '').$value];
        } elseif ($type === 'text') {
            $explanation = $request->validate(['explanation' => 'nullable|string|max:10000'], ['explanation.max' => 'Эталон длиннее 10 000 символов.'])['explanation'] ?? null;
        } else {
            $options = $type === 'boolean' ? ['Верно', 'Неверно'] : $request->validate([
                'options' => 'required|array|list|min:2', 'options.*' => 'required|string|max:2000|distinct:ignore_case',
            ], ['options.min' => 'Добавьте не менее двух вариантов.', 'options.*.required' => 'Заполните все варианты.', 'options.*.distinct' => 'Варианты не должны повторяться.', 'options.*.max' => 'Вариант длиннее 2 000 символов.'])['options'];
            $correct = $request->validate(['correct' => 'required|array|list|min:1', 'correct.*' => 'integer|distinct|min:0|max:'.(count($options) - 1)], [
                'correct.required' => 'Укажите правильный ответ.', 'correct.*.max' => 'Выберите существующий вариант.',
            ])['correct'];
            if ($type !== 'multiple' && count($correct) !== 1) {
                throw ValidationException::withMessages(['correct' => 'Выберите один правильный ответ.']);
            }
            $key = ['indices' => array_map('intval', $correct)];
        }
        DB::transaction(function () use ($question, $owner, $data, $options, $key, $explanation) {
            if (! Topic::where('teacher_id', $owner)->whereKey($data['topic_id'])->exists()) {
                throw ValidationException::withMessages(['topic_id' => 'Выберите доступную тему.']);
            }
            $item = $question?->refresh() ?? new Question(['teacher_id' => $owner]);
            abort_if($item->trashed(), 409);
            $item->fill($data + ['options_json' => $options, 'key_json' => $key, 'explanation' => $explanation])->save();
        }, 5);

        return redirect('/questions')->with('status', 'Вопрос сохранён.');
    }

    public function remove(Question $question)
    {
        Gate::authorize('view', $question);
        $question->delete();

        return redirect('/questions')->with('status', 'Вопрос удалён из банка.');
    }
}
