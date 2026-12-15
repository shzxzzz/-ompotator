<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassroomGroup extends Model
{
    protected $table = 'classroom_groups';

    protected $fillable = ['classroom_id', 'source_group_id', 'group_name_snapshot'];

    public $timestamps = false;
}
