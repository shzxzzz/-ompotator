<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\Participant;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ClassroomQueue
{
    private const STALE = 'Очередь уже изменилась. Проверьте обновлённый список.';

    public function __construct(private Classroom $room) {}

    private function entries(): Builder
    {
        return DB::table('active_queue_entries')->where('classroom_id', $this->room->id);
    }

    private function reasons(): Builder
    {
        return DB::table('queue_reasons')->where('teacher_id', $this->room->teacher_id);
    }

    public function snapshot(?Participant $actor): ?array
    {
        if ($this->room->status !== 'active') {
            return null;
        }
        $state = ['open' => $this->room->queue_open, 'epoch' => $this->room->queue_epoch,
            'reasons' => $this->reasons()->orderBy('id')->get(['id', 'label', 'revision'])];
        if ($actor) {
            $mine = $this->entries()->where('participant_id', $actor->id)->first(['id', 'state', 'reason_snapshot as reason', 'position']);

            return $state + ['mine' => $mine, 'revision' => $actor->queue_revision, 'notice' => $actor->queue_notice];
        }
        $list = DB::table('active_queue_entries as e')->join('participants as p', 'p.id', '=', 'e.participant_id')
            ->where('e.classroom_id', $this->room->id)->orderBy('e.position')
            ->get(['e.id', 'e.state', 'e.reason_snapshot as reason', 'p.name_snapshot as name', 'p.group_snapshot as group']);

        return $state + ['version' => $this->room->queue_version, 'waiting' => $list->where('state', 'waiting')->values(), 'called' => $list->firstWhere('state', 'called')];
    }

    // Runs inside the room transaction, after checking the current user or guest session.
    public function apply(Request $request, ?Participant $actor): void
    {
        $action = $request->validate(['action' => 'required|string'])['action'];
        if ($actor) {
            abort_unless(in_array($action, ['join', 'leave'], true), 403);
            $mine = $this->entries()->where('participant_id', $actor->id)->first();
            if ($action === 'join') {
                if ($mine) {
                    return;
                }
                $data = $request->validate(['reason' => 'required|integer', 'reasonRevision' => 'required|integer', 'revision' => 'required|integer', 'epoch' => 'required|integer']);
                abort_unless($this->room->queue_open && $this->room->queue_epoch === (int) $data['epoch'], 409, 'Запись изменилась. Проверьте, открыта ли очередь.');
                abort_if($actor->queue_revision !== (int) $data['revision'], 409, self::STALE);
                $reason = $this->reasons()->where('revision', $data['reasonRevision'])->find($data['reason']);
                abort_unless(is_object($reason), 409, 'Причина изменилась. Выберите её заново.');
                $this->entries()->insert(['classroom_id' => $this->room->id, 'participant_id' => $actor->id, 'reason_snapshot' => $reason->label,
                    'position' => $this->entries()->where('state', 'waiting')->count() + 1]);
                $actor->forceFill(['queue_notice' => null, 'queue_revision' => $actor->queue_revision + 1])->save();
            } else {
                if (! $mine) {
                    return;
                }
                $this->checkTarget($request, $mine);
                $this->remove($mine, null);
                $actor->refresh();
            }
        } elseif (in_array($action, ['add', 'edit', 'delete'], true)) {
            $this->changeReason($request, $action);

            return;
        } elseif ($action === 'toggle') {
            $data = $request->validate(['open' => 'required|boolean', 'epoch' => 'required|integer']);
            if ($this->room->queue_open === $request->boolean('open')) {
                return;
            }
            abort_if((int) $data['epoch'] !== $this->room->queue_epoch, 409, self::STALE);
            $this->room->queue_open = $request->boolean('open');
            $this->room->queue_epoch++;
        } elseif (in_array($action, ['finish', 'skip'], true)) {
            $called = $this->entries()->where('state', 'called')->first();
            $this->checkTarget($request, $called);
            $this->remove($called, $action === 'finish' ? 'finished' : 'skipped');
        } else {
            abort_unless(in_array($action, ['call', 'order'], true), 403);
            $v = $request->validate(['version' => 'required|integer']);
            abort_if((int) $v['version'] !== $this->room->queue_version, 409, self::STALE);
            $ids = $this->entries()->where('state', 'waiting')->orderBy('position')->pluck('id')->all();
            if ($action === 'call') {
                abort_if(! $ids || $this->entries()->where('state', 'called')->exists(), 409, self::STALE);
                $this->entries()->where('id', array_shift($ids))->update(['state' => 'called', 'position' => 0]);
                $this->entries()->where('state', 'waiting')->decrement('position');
            } else {
                $order = $request->validate(['order' => 'required|array|list', 'order.*' => 'integer|distinct'])['order'];
                $order = array_map('intval', $order);
                $sorted = $order;
                sort($sorted);
                sort($ids);
                abort_if($sorted !== $ids, 409, self::STALE);
                foreach ($order as $i => $id) {
                    $this->entries()->where('id', $id)->where('position', '!=', $i + 1)->update(['position' => $i + 1]);
                }
            }
        }
        $this->room->queue_version++;
        $this->room->save();
        RoomUpdates::changed($this->room);
    }

    private function checkTarget(Request $request, ?object $entry): void
    {
        $data = $request->validate(['id' => 'required|integer']);
        abort_if($entry?->id !== (int) $data['id'], 409, self::STALE);
    }

    private function remove(object $entry, ?string $notice): void
    {
        $this->entries()->where('id', $entry->id)->delete();
        if ($entry->state === 'waiting') {
            $this->entries()->where('position', '>', $entry->position)->decrement('position');
        }
        DB::table('participants')->where('id', $entry->participant_id)->update(['queue_notice' => $notice]);
    }

    private function changeReason(Request $request, string $action): void
    {
        $id = null;
        $query = $this->reasons();
        if ($action !== 'add') {
            $data = $request->validate(['id' => 'required|integer', 'revision' => 'required|integer']);
            $id = (int) $data['id'];
            $query->where('id', $id)->where('revision', $data['revision']);
            abort_unless($query->exists(), 409, 'Справочник изменился. Проверьте причины.');
        }
        if ($action === 'delete') {
            $query->delete();
        } else {
            $label = $request->validate(['label' => 'required|string|max:80'], ['label.required' => 'Введите причину обращения.', 'label.max' => 'Допускается до 80 символов.'])['label'];
            foreach ($this->reasons()->get() as $row) {
                if ($row->id !== $id && mb_strtolower($row->label) === mb_strtolower($label)) {
                    throw ValidationException::withMessages(['label' => 'Такая причина уже есть.']);
                }
            }
            if ($id === null) {
                $this->reasons()->insert(['teacher_id' => $this->room->teacher_id, 'label' => $label]);
            } else {
                $query->increment('revision', 1, ['label' => $label]);
            }
        }
        // The catalogue is shared by this teacher's active classrooms.
        foreach (Classroom::where('teacher_id', $this->room->teacher_id)->where('status', 'active')->get() as $room) {
            RoomUpdates::changed($room);
        }
        $this->room->refresh();
    }
}
