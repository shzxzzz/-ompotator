<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\ClassroomGroup;
use App\Models\ClassroomRoster;
use App\Models\Participant;
use App\Models\RosterStudent;
use App\Services\ArchiveRetention;
use App\Services\RoomUpdates;
use App\Services\SelfPacedTests;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class RoomController
{
    public function create(Request $request)
    {
        $d = $request->validate(['title' => 'required|string|max:150', 'groups' => 'required|array|min:1', 'groups.*' => 'integer|distinct', 'mode' => 'required|in:free,roster'], ['groups.required' => 'Выберите группу.']);
        $id = DB::transaction(function () use ($request, $d) {
            $owner = $request->user()->id;
            $groups = ClassGroup::where('teacher_id', $owner)->whereIn('id', $d['groups'])->get();
            abort_unless($groups->count() === count($d['groups']), 403);
            $r = Classroom::create(['teacher_id' => $owner, 'title' => $d['title'], 'admission_mode' => $d['mode'], 'public_code' => bin2hex(random_bytes(24))]);
            foreach ($groups as $g) {
                $copy = ClassroomGroup::create(['classroom_id' => $r->id, 'source_group_id' => $g->id, 'group_name_snapshot' => $g->name]);
                foreach (RosterStudent::where('class_group_id', $g->id)->orderBy('id')->get() as $row) {
                    ClassroomRoster::create(['classroom_id' => $r->id, 'classroom_group_id' => $copy->id, 'source_roster_id' => $row->id, 'name_snapshot' => $row->display_name, 'group_snapshot' => $g->name]);
                }
            }

            return $r->id;
        }, 3);

        return redirect('/classrooms/'.$id);
    }

    private function info(Classroom $room): array
    {
        return ['live' => RoomUpdates::settings($room), 'title' => $room->title, 'mode' => $room->admission_mode, 'date' => $room->created_at->timezone('Europe/Moscow')->format('d.m.Y H:i'), 'groups' => ClassroomGroup::where('classroom_id', $room->id)->pluck('group_name_snapshot')];
    }

    public function show(Classroom $room)
    {
        Gate::authorize('view', $room);
        $url = url('/join/'.$room->public_code);
        $people = Participant::where('classroom_id', $room->id)->get(['id', 'name_snapshot', 'group_snapshot', 'added_manually']);
        $key = fn ($p) => mb_strtolower($p->name_snapshot."\0".$p->group_snapshot);
        $counts = $people->countBy($key);

        return Inertia::render('Room', [
            'room' => $this->info($room) + ['id' => $room->id, 'closed' => $room->status !== 'active', 'url' => $url],
            'qr' => fn () => (new SvgWriter)->write(new QrCode(data: $url, size: 480, margin: 44))->getDataUri(),
            'people' => $people->map(fn ($p) => $p->toArray() + ['duplicate' => $counts[$key($p)] > 1]),
            'pending' => DB::table('guest_sessions')->whereIn('participant_id', $people->pluck('id'))->where('state', 'pending')->where('expires_at', '>', now())->get(['id', 'participant_id']),
        ]);
    }

    public function remove(Request $request, Classroom $room)
    {
        Gate::authorize('view', $room);
        $request->validate(['confirmed' => 'required|accepted']);
        ArchiveRetention::remove($room);

        return redirect('/archive')->with('status', 'Занятие удалено.');
    }

    public function finish(Request $request, Classroom $room)
    {
        Gate::authorize('view', $room);
        $request->validate(['confirmed' => 'required|accepted'], ['confirmed.required' => 'Подтвердите завершение занятия.']);
        DB::transaction(function () use ($room) {
            DB::update('UPDATE classrooms SET version=version WHERE id=?', [$room->id]);
            if ($room->refresh()->status === 'ended') {
                return;
            }
            SelfPacedTests::closeAll($room);
            DB::table('guest_sessions')->whereIn('participant_id', Participant::where('classroom_id', $room->id)->select('id'))->where('state', 'pending')->update(['state' => 'rejected', 'updated_at' => now()]);
            // The clear_queue trigger also removes entries and participant notices.
            $room->update(['status' => 'ended', 'ended_at' => now(), 'attendance_open' => false, 'queue_open' => false]);
            RoomUpdates::changed($room);
        }, 5);

        return redirect('/classrooms/'.$room->id);
    }

    public function decide(Request $request, Classroom $room, int $ticket)
    {
        Gate::authorize('view', $room);
        $request->validate(['accept' => 'required|boolean']);
        DB::transaction(function () use ($ticket, $request, $room) {
            abort_unless($room->refresh()->status === 'active', 403);
            $row = DB::table('guest_sessions')->find($ticket);
            if (! is_object($row)) {
                abort(404);
            }
            $p = Participant::where('classroom_id', $room->id)->findOrFail($row->participant_id);
            if ($row->state !== 'pending' || $row->expires_at <= now()->toDateTimeString() || $row->generation !== $p->session_generation) {
                return;
            }
            $target = DB::table('guest_sessions')->where('id', $ticket);
            if (! $request->boolean('accept')) {
                $target->update(['state' => 'rejected', 'updated_at' => now()]);
                RoomUpdates::changed($room);

                return;
            }
            $p->increment('session_generation');
            DB::table('guest_sessions')->where('participant_id', $p->id)->whereIn('state', ['active', 'pending'])->where('id', '!=', $ticket)->update(['state' => 'revoked', 'revoked_at' => now(), 'updated_at' => now()]);
            $target->update(['state' => 'active', 'generation' => $p->session_generation, 'expires_at' => now()->addDays(365), 'updated_at' => now()]);
            RoomUpdates::changed($room);
        }, 5);

        return back();
    }

    private function session(Classroom $room, string $token): ?object
    {
        return DB::table('guest_sessions as s')->join('participants as p', 'p.id', '=', 's.participant_id')->where('p.classroom_id', $room->id)->where('s.token_hash', hash('sha256', $token))->select('s.id', 's.revoked_at', 's.state', 's.expires_at', 's.generation', 'p.session_generation', 'p.name_snapshot', 'p.group_snapshot')->first();
    }

    public function guest(Request $request, Classroom $room)
    {
        $cookie = 'room_'.$room->id;
        $token = $request->cookie($cookie);
        $s = $token ? $this->session($room, $token) : null;
        $state = $s->state ?? 'new';
        if ($s && $s->expires_at <= now()->toDateTimeString()) {
            $state = 'expired';
        }
        if ($s && $s->generation !== $s->session_generation && $state !== 'expired') {
            $state = 'revoked';
        }
        $canReadResults = $room->status !== 'active' && $state === 'active' && ! $s->revoked_at;
        if ($room->status !== 'active') {
            $state = 'closed';
        }
        $entry = in_array($state, ['new', 'expired', 'rejected'], true);
        $response = Inertia::render('Guest', [
            'canReadResults' => $canReadResults, 'ticket' => $state === 'pending' ? $s->id : null, 'room' => $this->info($room), 'state' => $state,
            'me' => $state === 'active' ? ['name' => $s->name_snapshot, 'group' => $s->group_snapshot] : null,
            'roster' => $entry && $room->admission_mode === 'roster' ? ClassroomRoster::where('classroom_id', $room->id)->orderBy('name_snapshot')->orderBy('id')->get(['id', 'name_snapshot', 'group_snapshot']) : [],
        ])->toResponse($request);
        if (! $token || in_array($state, ['expired', 'rejected'], true)) {
            $response->headers->setCookie(cookie($cookie, bin2hex(random_bytes(32)), 525600, '/', null, $request->isSecure(), true, false, 'lax'));
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function join(Request $request, Classroom $room)
    {
        $token = $request->cookie('room_'.$room->id);
        if (! $token) {
            throw ValidationException::withMessages(['name' => 'Разрешите cookie и повторите вход.']);
        }
        $d = $request->validate(['seat' => 'nullable|integer', 'name' => 'nullable|string|max:180', 'group' => 'required|string|max:80', 'restore' => 'boolean']);
        DB::transaction(function () use ($token, $d, $room) {
            // Reserve the SQLite writer before reading the session and roster.
            DB::update('UPDATE classrooms SET version=version WHERE id=?', [$room->id]);
            abort_unless($room->refresh()->status === 'active', 403);
            if ($this->session($room, $token)) {
                return;
            }
            $group = trim((string) preg_replace('/\s+/u', ' ', $d['group']));
            $name = trim((string) preg_replace('/\s+/u', ' ', $d['name'] ?? ''));
            $listed = $room->admission_mode === 'roster';
            $seat = $d['seat'] ?? null;
            $p = null;
            if ($listed && ! ClassroomGroup::where('classroom_id', $room->id)->where('group_name_snapshot', $group)->exists()) {
                throw ValidationException::withMessages(['group' => 'Выберите группу занятия.']);
            }
            if ($seat !== null) {
                abort_unless($listed, 403);
                $row = ClassroomRoster::where('classroom_id', $room->id)->where('group_snapshot', $group)->findOrFail($seat);
                $name = $row->name_snapshot;
                $p = Participant::where('classroom_id', $room->id)->where('classroom_roster_id', $seat)->first();
            } elseif ($name === '' || $group === '') {
                throw ValidationException::withMessages(['name' => 'Укажите ФИО и группу.']);
            } elseif ($d['restore'] ?? false) {
                $matches = Participant::where('classroom_id', $room->id)->where('name_snapshot', $name)->where('group_snapshot', $group)->get();
                if ($matches->count() !== 1) {
                    throw ValidationException::withMessages(['name' => 'Не удалось однозначно определить запись. Уточните данные у преподавателя.']);
                }
                $p = $matches->first();
            }
            $pending = $p !== null;
            $p ??= Participant::create(['classroom_id' => $room->id, 'classroom_roster_id' => $seat, 'name_snapshot' => $name, 'group_snapshot' => $group, 'added_manually' => $listed && $seat === null, 'session_generation' => 1, 'last_seen_at' => now()]);
            if (! $pending && $seat !== null) {
                DB::table('attendance_marks')->where('classroom_id', $room->id)->where('classroom_roster_id', $seat)->update(['participant_id' => $p->id]);
            }
            RoomUpdates::changed($room);
            DB::table('guest_sessions')->insert(['participant_id' => $p->id, 'generation' => $p->session_generation, 'token_hash' => hash('sha256', $token), 'state' => $pending ? 'pending' : 'active', 'expires_at' => $pending ? now()->addMinutes(10) : now()->addDays(365), 'created_at' => now(), 'updated_at' => now()]);
        }, 5);

        return redirect('/join/'.$room->public_code);
    }
}
