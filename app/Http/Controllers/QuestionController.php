<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\Topic;
use App\Services\QuestionInput;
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
        $data = $request->validate(['topic_id' => 'required|integer'], ['topic_id.required' => 'Выберите тему.']) + QuestionInput::read($request);
        DB::transaction(function () use ($question, $owner, $data) {
            if (! Topic::where('teacher_id', $owner)->whereKey($data['topic_id'])->exists()) {
                throw ValidationException::withMessages(['topic_id' => 'Выберите доступную тему.']);
            }
            $item = $question?->refresh() ?? new Question(['teacher_id' => $owner]);
            abort_if($item->trashed(), 409);
            $item->fill($data)->save();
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
