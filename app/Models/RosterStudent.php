<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RosterStudent extends Model
{
    protected $table = 'roster_students';

    protected $fillable = ['class_group_id', 'display_name', 'normalized_name', 'external_label'];
}
