<?php

namespace App\Data;

use App\Models\Classroom;

class ClassroomData
{
    public static function forStudent(Classroom $room): array
    {
        return ['title' => $room->title, 'status' => $room->status, 'attendanceOpen' => (bool) $room->attendance_open, 'queueOpen' => (bool) $room->queue_open];
    }

    public static function forTeacher(Classroom $room): array
    {
        return ['id' => $room->id, ...self::forStudent($room), 'createdAt' => $room->created_at?->toIso8601String()];
    }
}
