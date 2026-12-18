<?php

namespace App\Http\Controllers;

use App\Data\ClassroomData;
use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class WorkspaceController
{
    public function index(Request $request)
    {
        $section = $request->route()->getName();
        $owner = $request->user()->id;
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $query = trim($request->query('q') ?? '');
        $model = match ($section) {
            'groups' => ClassGroup::query()->where('teacher_id', $owner)->select(['id', 'name', 'created_at']),
            'questions' => Question::query()->where('teacher_id', $owner)->select(['id', 'text', 'type', 'topic_id', 'created_at']),
            'tests' => TestTemplate::query()->where('teacher_id', $owner)->select(['id', 'title', 'mode', 'created_at']),
            default => Classroom::query()->where('teacher_id', $owner)->where('status', $section === 'archive' ? 'ended' : 'active')->select(['id', 'title', 'status', 'created_at', 'ended_at']),
        };
        $column = match ($section) {
            'groups' => 'name', 'questions' => 'text', default => 'title'
        };
        if ($query !== '') {
            $model->whereRaw($column." like ? escape '\\'", ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%']);
        }

        if ($section === 'questions' && $request->filled('topic')) {
            $request->validate(['topic' => 'integer']);
            $model->where('topic_id', $request->integer('topic'));
        }

        return Inertia::render('Workspace', ['topics' => $section === 'questions' ? Topic::where('teacher_id', $owner)->orderBy('id')->get(['id', 'name']) : [], 'groups' => $section === 'classrooms' ? ClassGroup::where('teacher_id', $owner)->orderBy('name')->get(['id', 'name']) : [], 'preview' => $section === 'groups' ? $request->session()->get('preview') : null, 'section' => $section, 'items' => $model->latest()->paginate(15)->withQueryString(), 'filters' => ['q' => $query, 'topic' => $request->integer('topic')]]);
    }

    public function room(Classroom $classroom)
    {
        Gate::authorize('view', $classroom);

        return response()->json(ClassroomData::forTeacher($classroom));
    }

    public function group(ClassGroup $group)
    {
        Gate::authorize('view', $group);

        return response()->json($group->only(['id', 'name']));
    }

    public function profile()
    {
        return Inertia::render('Profile');
    }

    public function updateProfile(Request $request)
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'email' => ['required', 'string', 'email', 'max:254', Rule::unique('users')->ignore($request->user()->id)], 'current_password' => ['required', 'string', 'current_password:web']], ['current_password.current_password' => 'Текущий пароль указан неверно.']);
        $request->user()->update(['name' => $data['name'], 'email' => $data['email']]);

        return back()->with('status', 'Данные профиля сохранены.');
    }
}
