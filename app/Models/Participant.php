<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Participant extends Model
{
    protected $table = 'participants';

    protected $fillable = ['classroom_id', 'classroom_roster_id', 'name_snapshot', 'group_snapshot', 'added_manually', 'session_generation', 'last_seen_at'];
}
