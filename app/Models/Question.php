<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Question extends Model
{
    use SoftDeletes;

    protected $table = 'questions';

    protected $fillable = ['teacher_id', 'topic_id', 'type', 'text', 'options_json', 'key_json', 'explanation'];

    protected $hidden = ['key_json', 'explanation'];

    protected function casts(): array
    {
        return ['options_json' => 'array', 'key_json' => 'array'];
    }
}
