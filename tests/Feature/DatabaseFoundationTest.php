<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\ClassroomGroup;
use App\Models\ClassroomRoster;
use App\Models\Participant;
use App\Models\RosterStudent;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_namesakes_are_distinct_and_source_deletion_preserves_snapshots(): void
    {
        $teacher = User::factory()->create();
        $group = ClassGroup::create(['teacher_id' => $teacher->id, 'name' => 'ИВТ-01']);
        $first = RosterStudent::create(['class_group_id' => $group->id, 'display_name' => 'Иван Иванов', 'normalized_name' => 'иван иванов']);
        $second = RosterStudent::create(['class_group_id' => $group->id, 'display_name' => 'Иван Иванов', 'normalized_name' => 'иван иванов']);
        $this->assertNotSame($first->id, $second->id);
        $room = Classroom::create(['teacher_id' => $teacher->id, 'title' => 'Пара', 'public_code' => bin2hex(random_bytes(32))]);
        $snapshotGroup = ClassroomGroup::create(['classroom_id' => $room->id, 'source_group_id' => $group->id, 'group_name_snapshot' => $group->name]);
        $roster = ClassroomRoster::create(['classroom_id' => $room->id, 'classroom_group_id' => $snapshotGroup->id, 'source_roster_id' => $first->id, 'name_snapshot' => $first->display_name, 'group_snapshot' => $group->name]);
        $participant = Participant::create(['classroom_id' => $room->id, 'classroom_roster_id' => $roster->id, 'name_snapshot' => $first->display_name, 'group_snapshot' => $group->name]);
        $group->delete();
        $this->assertNull($snapshotGroup->fresh()->source_group_id);
        $this->assertNull($roster->fresh()->source_roster_id);
        $this->assertSame('Иван Иванов', $participant->fresh()->name_snapshot);
        $this->assertSame('ИВТ-01', $roster->fresh()->group_snapshot);
        $this->assertSame([], DB::select('pragma foreign_key_check'));
    }

    public function test_duplicate_group_is_rejected_for_one_owner(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        ClassGroup::create(['teacher_id' => $user->id, 'name' => 'ИВТ-01']);
        ClassGroup::create(['teacher_id' => $other->id, 'name' => 'ИВТ-01']);
        $this->expectException(QueryException::class);
        ClassGroup::create(['teacher_id' => $user->id, 'name' => 'ИВТ-01']);
    }

    public function test_foreign_keys_reject_orphan_students(): void
    {
        $this->expectException(QueryException::class);
        RosterStudent::create(['class_group_id' => 999, 'display_name' => 'Тест', 'normalized_name' => 'тест']);
    }
}
