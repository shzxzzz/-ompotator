<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\RosterStudent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as Writer;

class GroupController
{
    private function clean(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    public function save(Request $request, ?ClassGroup $group = null)
    {
        if ($group) {
            Gate::authorize('view', $group);
        }
        $owner = $request->user()->id;
        $request->merge(['name' => $this->clean($request->validate(['name' => 'required|string'])['name'])]);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('class_groups')->where('teacher_id', $owner)->ignore($group?->id)]], ['name.unique' => 'Группа с таким названием уже есть.']);
        $group ??= new ClassGroup(['teacher_id' => $owner]);
        $group->fill($data)->save();

        return redirect('/groups/'.$group->id);
    }

    public function show(ClassGroup $group)
    {
        Gate::authorize('view', $group);

        return Inertia::render('Group', ['group' => $group->only('id', 'name'), 'students' => RosterStudent::where('class_group_id', $group->id)->orderBy('display_name')->orderBy('id')->get(['id', 'display_name'])]);
    }

    public function student(Request $request, ClassGroup $group, ?int $student = null)
    {
        Gate::authorize('view', $group);
        $name = $this->clean($request->validate(['name' => 'required|string'])['name']);
        $request->merge(['name' => $name]);
        $request->validate(['name' => 'required|string|max:180']);
        $row = $student === null ? new RosterStudent(['class_group_id' => $group->id]) : RosterStudent::where('class_group_id', $group->id)->findOrFail($student);
        $row->fill(['display_name' => $name, 'normalized_name' => mb_strtolower($name)])->save();

        return back()->with('status', 'Список обновлён.');
    }

    public function example()
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['ФИО', 'Группа'], ['Иванова Анна Петровна', 'ПИ-31'], ['Смирнов Павел Олегович', 'ПИ-31']]);
        foreach (['A', 'B'] as $col) {
            $book->getActiveSheet()->getColumnDimension($col)->setAutoSize(true);
        }

        return response()->streamDownload(fn () => (new Writer($book))->save('php://output'), 'comolator.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function sheet(string $path): array
    {
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            throw new \RuntimeException;
        }
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $size += $zip->statIndex($i)['size'];
            if ($size > 8000000) {
                throw new \RuntimeException;
            }
        }
        $zip->close();
        $reader = new Xlsx;
        $info = $reader->listWorksheetInfo($path);
        if (count($info) !== 1 || $info[0]['totalRows'] > 1001 || $info[0]['totalColumns'] > 20) {
            throw new \RuntimeException;
        }
        $reader->setReadDataOnly(true);

        return $reader->load($path)->getSheet(0)->toArray('', false, false);
    }

    public function preview(Request $request)
    {
        $request->validate(['file' => 'required|file|max:2048|extensions:xlsx']);
        try {
            $data = $this->sheet($request->file('file')->getPathname());
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'Проверьте XLSX. Нужен один лист до 1000 записей и 20 столбцов, без защиты.']);
        }
        $headers = array_map(fn ($v) => mb_strtolower($this->clean((string) $v)), array_shift($data) ?? []);
        $a = array_keys($headers, 'фио');
        $b = array_keys($headers, 'группа');
        if (count($a) !== 1 || count($b) !== 1) {
            throw ValidationException::withMessages(['file' => 'В первой строке нужны столбцы «ФИО» и «Группа» без повторов.']);
        }
        $owner = $request->user()->id;
        $seen = [];
        $rows = [];
        foreach ($data as $i => $line) {
            $name = $this->clean((string) ($line[$a[0]] ?? ''));
            $group = $this->clean((string) ($line[$b[0]] ?? ''));
            $error = match (true) {
                $name === '' || $group === '' => 'Заполните ФИО и группу',
                mb_strlen($name) > 180 || mb_strlen($group) > 80 => 'Слишком длинное значение',
                is_numeric($name) || preg_match('/^[=+@-]/u', $name) || preg_match('/^[=+@-]/u', $group) => 'Проверьте ФИО и группу, формулы не поддерживаются',
                default => null
            };
            $key = $group."\0".mb_strtolower($name);
            $duplicate = ! $error && (isset($seen[$key]) || DB::table('roster_students as s')->join('class_groups as g', 'g.id', '=', 's.class_group_id')->where('g.teacher_id', $owner)->where('g.name', $group)->where('s.normalized_name', mb_strtolower($name))->exists());
            $seen[$key] = true;
            $rows[] = ['line' => $i + 2, 'name' => mb_substr($name, 0, 180), 'group' => mb_substr($group, 0, 80), 'duplicate' => $duplicate, 'error' => $error];
        }
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'В файле нет студентов.']);
        }
        $key = bin2hex(random_bytes(16));
        $request->session()->put('roster_preview', compact('owner', 'key', 'rows'));

        return back()->with('preview', compact('key', 'rows'));
    }

    public function commit(Request $request)
    {
        $request->validate(['selected' => 'required|array|min:1', 'selected.*' => 'integer|distinct']);
        $preview = $request->session()->get('roster_preview');
        if (! $preview || $preview['owner'] !== $request->user()->id || $preview['key'] !== $request->input('key')) {
            throw ValidationException::withMessages(['file' => 'Загрузите файл заново. Предпросмотр устарел.']);
        }
        $selected = $request->input('selected');
        DB::transaction(function () use ($selected, $preview) {
            foreach ($selected as $line) {
                $row = $preview['rows'][$line - 2] ?? null;
                if (! $row || $row['error']) {
                    throw ValidationException::withMessages(['file' => 'Нельзя сохранить строки с ошибками.']);
                }
                $group = ClassGroup::firstOrCreate(['teacher_id' => $preview['owner'], 'name' => $row['group']]);
                RosterStudent::create(['class_group_id' => $group->id, 'display_name' => $row['name'], 'normalized_name' => mb_strtolower($row['name'])]);
            }
        }, 3);
        $request->session()->forget('roster_preview');

        return redirect('/groups')->with('status', 'Добавлено записей — '.count($selected).'.');
    }
}
