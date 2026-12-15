<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Classroom extends Model
{
    protected $table = 'classrooms';

    protected $fillable = ['teacher_id', 'public_code', 'title', 'status', 'admission_mode', 'attendance_open', 'queue_open', 'version', 'ended_at'];

    protected $attributes = ['status' => 'active', 'admission_mode' => 'free', 'attendance_open' => false, 'queue_open' => false, 'version' => 1];

    protected function casts(): array
    {
        return ['attendance_epoch' => 'integer', 'version' => 'integer', 'attendance_open' => 'boolean', 'queue_open' => 'boolean', 'ended_at' => 'datetime'];
    }
}
