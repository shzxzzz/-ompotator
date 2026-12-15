<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassroomRoster extends Model
{
    protected $table = 'classroom_roster';

    protected $fillable = ['classroom_id', 'classroom_group_id', 'source_roster_id', 'name_snapshot', 'group_snapshot'];

    public $timestamps = false;
}
