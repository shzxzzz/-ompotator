<?php

namespace App\Http\Controllers;

use App\Models\Classroom;
use App\Models\ClassroomRoster;
use App\Models\Participant;
use App\Services\ClassroomQueue;
use App\Services\RoomReport;
use App\Services\RoomUpdates;
use App\Services\SelfPacedTests;
use App\Services\TestReview;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AttendanceController
{
    // The teacher routes also require auth and teacher.session middleware.
    private function actor(Request $request, Classroom $room): ?Participant
    {
        if ($request->routeIs('teacher.attendance.*')) {
            Gate::authorize('view', $room);

            return null;
        }
        $token = $request->cookie('room_'.$room->id);
        abort_unless(is_string($token) && $token !== '', 403);
        $participant = Participant::where('classroom_id', $room->id)
            ->whereExists(fn ($q) => $q->from('guest_sessions')
                ->whereColumn('participant_id', 'participants.id')
                ->whereColumn('generation', 'participants.session_generation')
                ->where('state', 'active')->whereNull('revoked_at')
                ->where('expires_at', '>', now())->where('token_hash', hash('sha256', $token)))->first();
        abort_if(! $participant, 403);

        return $participant;
    }

    public function subscribe(Request $request, Classroom $room)
    {
        $this->actor($request, $room);
        $channel = 'private-room.'.$room->id;
        abort_unless($room->status === 'active' && $request->input('channel_name') === $channel, 403);
        $socket = $request->validate(['socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/D', 'max:64']]);

        return response(RoomUpdates::authorize($channel, $socket['socket_id']), 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }

    public function download(Classroom $room, string $kind, string $format)
    {
        Gate::authorize('view', $room);
        SelfPacedTests::expire($room->id);
        $data = DB::transaction(function () use ($room, $kind) {
            $room->refresh();
            if ($kind === 'attendance') {
                return RoomReport::attendance($room, $this->snapshot($room, null)['rows']);
            }
            $run = DB::table('test_runs')->where('classroom_id', $room->id)->where('id', $kind)->first();
            abort_unless($run !== null, 404);

            return RoomReport::results($room, TestReview::report($room, $run));
        });

        return RoomReport::download($data, $format, "room-{$room->id}-$kind");
    }

    public function report(Classroom $room, int $run)
    {
        Gate::authorize('view', $room);
        SelfPacedTests::expire($room->id);
        $report = DB::transaction(function () use ($room, $run) {
            $target = DB::table('test_runs')->where('classroom_id', $room->id)->where('id', $run)->first();
            abort_unless($target !== null, 404);

            return TestReview::report($room, $target);
        }, 5);

        return response()->json($report)->header('Cache-Control', 'private, no-store');
    }

    public function test(Request $request, Classroom $room)
    {
        $this->actor($request, $room);
        SelfPacedTests::expire($room->id);
        try {
            $state = DB::transaction(function () use ($request, $room) {
                DB::update('UPDATE classrooms SET version=version WHERE id=?', [$room->id]);
                $room->refresh();
                $actor = $this->actor($request, $room);
                abort_unless($room->status === 'active' || (! $actor && in_array($request->input('action'), ['grade', 'publish'], true)), 409, 'Занятие завершено.');
                (new SelfPacedTests($room, $request->boolean('quick')))->apply($request, $actor);

                return $this->snapshot($room, $actor);
            }, 5);
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 409) {
                throw $error;
            }
            $current = $this->read($request, $room);

            return response()->json(['message' => $error->getMessage(), 'current' => $current->getData(true)], 409)->header('Cache-Control', 'no-store');
        }

        return response()->json($state)->header('Cache-Control', 'no-store');
    }

    public function read(Request $request, Classroom $room)
    {
        SelfPacedTests::expire($room->id);
        [$state, $actor] = DB::transaction(function () use ($request, $room) {
            $room->refresh();
            $actor = $this->actor($request, $room);

            return [$this->snapshot($room, $actor), $actor];
        }, 5);

        // A heartbeat must not upgrade a SQLite read snapshot to a write transaction.
        if ($actor && $room->status === 'active' && (! $actor->last_seen_at || Carbon::parse($actor->last_seen_at)->lt(now()->subSeconds(10)))) {
            Participant::whereKey($actor->id)->where('session_generation', $actor->session_generation)
                ->whereIn('classroom_id', Classroom::where('status', 'active')->select('id'))
                ->update(['last_seen_at' => now()]);
        }

        return response()->json($state)->header('Cache-Control', 'private, no-store');
    }

    public function queue(Request $request, Classroom $room)
    {
        $state = DB::transaction(function () use ($request, $room) {
            // Reserve the SQLite writer before reading the ordering and session generation.
            DB::update('UPDATE classrooms SET queue_version=queue_version WHERE id=?', [$room->id]);
            $room->refresh();
            $actor = $this->actor($request, $room);
            abort_unless($room->status === 'active', 409, 'Занятие завершено.');
            (new ClassroomQueue($room))->apply($request, $actor);

            return $this->snapshot($room, $actor);
        }, 5);

        return response()->json($state)->header('Cache-Control', 'no-store');
    }

    public function write(Request $request, Classroom $room)
    {
        $state = DB::transaction(function () use ($request, $room) {
            DB::update('UPDATE classrooms SET version=version WHERE id=?', [$room->id]);
            $room->refresh();
            $actor = $this->actor($request, $room);
            abort_unless($room->status === 'active', 409, 'Занятие завершено.');
            if ($actor) {
                $d = $request->validate(['epoch' => 'required|integer', 'revision' => 'required|integer']);
                abort_unless($room->attendance_open && $room->attendance_epoch === (int) $d['epoch'], 409, 'Период отметки изменился. Проверьте состояние занятия.');
                $this->mark($room, $actor->classroom_roster_id, $actor->id, true, null, (int) $d['revision']);
            } elseif ($request->has('open')) {
                $d = $request->validate(['open' => 'required|boolean', 'epoch' => 'required|integer']);
                if ((bool) $room->attendance_open !== $request->boolean('open')) {
                    abort_if((int) $d['epoch'] !== $room->attendance_epoch, 409, 'Состояние уже изменилось. Проверьте отметку.');
                    $room->attendance_open = $request->boolean('open');
                    $room->attendance_epoch++;
                    $room->save();
                    RoomUpdates::changed($room);
                }
            } else {
                $d = $request->validate(['target' => 'required|in:seat,person', 'id' => 'required|integer', 'present' => 'required|boolean', 'revision' => 'required|integer']);
                $seat = null;
                $people = Participant::where('classroom_id', $room->id);
                if ($d['target'] === 'seat') {
                    $seat = ClassroomRoster::where('classroom_id', $room->id)->findOrFail($d['id'])->id;
                    $person = $people->where('classroom_roster_id', $seat)->value('id');
                } else {
                    $person = $people->whereNull('classroom_roster_id')->findOrFail($d['id'])->id;
                }
                $this->mark($room, $seat, $person, $request->boolean('present'), $request->user()->id, (int) $d['revision']);
            }

            return $this->snapshot($room, $actor);
        }, 5);

        return response()->json($state)->header('Cache-Control', 'no-store');
    }

    private function mark(Classroom $room, ?int $seat, ?int $person, bool $present, ?int $teacher, int $revision): void
    {
        $key = ['classroom_id' => $room->id] + ($seat !== null ? ['classroom_roster_id' => $seat] : ['participant_id' => $person]);
        $old = DB::table('attendance_marks')->where($key)->first();
        if ((bool) ($old->present ?? false) === $present) {
            return;
        }
        abort_if(($old->revision ?? 0) !== $revision, 409, 'Отметка уже изменена. Проверьте список.');
        DB::table('attendance_marks')->updateOrInsert($key, [
            'participant_id' => $person, 'present' => $present, 'marked_at' => $present ? now() : null,
            'source' => $teacher === null ? 'student' : 'teacher', 'changed_by_user_id' => $teacher, 'revision' => $revision + 1]);
        RoomUpdates::changed($room);
    }

    private function status(?object $mark): array
    {
        return ['present' => (bool) ($mark->present ?? false), 'revision' => $mark->revision ?? 0,
            'time' => isset($mark->marked_at) ? Carbon::parse($mark->marked_at)->timezone('Europe/Moscow')->format('H:i') : null];
    }

    private function snapshot(Classroom $room, ?Participant $actor): array
    {
        $state = ['open' => $room->status === 'active' && (bool) $room->attendance_open, 'closed' => $room->status !== 'active', 'epoch' => $room->attendance_epoch, 'version' => $room->version];
        $state['tests'] = (new SelfPacedTests($room))->view($actor);
        $state['quick'] = (new SelfPacedTests($room, true))->view($actor);
        $state['queue'] = (new ClassroomQueue($room))->snapshot($actor);
        $marks = DB::table('attendance_marks')->where('classroom_id', $room->id);
        if ($actor) {
            return $state + ['mine' => $this->status($marks->where('participant_id', $actor->id)->first())];
        }
        $index = $marks->get()->keyBy(fn ($m) => $m->classroom_roster_id ? 'seat'.$m->classroom_roster_id : 'person'.$m->participant_id);
        $people = Participant::where('classroom_id', $room->id)->orderBy('id')->get();
        $bySeat = $people->whereNotNull('classroom_roster_id')->keyBy('classroom_roster_id');
        $rows = [];
        foreach (ClassroomRoster::where('classroom_id', $room->id)->orderBy('id')->get() as $seat) {
            $rows[] = ['target' => 'seat', 'id' => $seat->id, 'name' => $seat->name_snapshot, 'group' => $seat->group_snapshot, 'participant' => $bySeat->get($seat->id)?->id, 'extra' => false] + $this->status($index->get('seat'.$seat->id));
        }
        foreach ($people->whereNull('classroom_roster_id') as $p) {
            $rows[] = ['target' => 'person', 'id' => $p->id, 'name' => $p->name_snapshot, 'group' => $p->group_snapshot, 'participant' => $p->id, 'extra' => (bool) $p->added_manually] + $this->status($index->get('person'.$p->id));
        }
        $key = fn ($r) => mb_strtolower($r['name']."\0".$r['group']);
        $counts = collect($rows)->countBy($key);
        $recent = $people->where('last_seen_at', '>=', now()->subSeconds(30)->toDateTimeString())->keyBy('id');
        foreach ($rows as $i => $row) {
            $rows[$i]['recent'] = $recent->has($row['participant']);
            $rows[$i]['duplicate'] = $counts[$key($row)] > 1;
        }
        $pending = DB::table('guest_sessions')->whereIn('participant_id', $people->pluck('id'))->where('state', 'pending')->where('expires_at', '>', now())->get(['id', 'participant_id']);

        return $state + ['rows' => $rows, 'pending' => $pending];
    }
}
