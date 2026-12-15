<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TestTemplate extends Model
{
    use SoftDeletes;

    protected $table = 'test_templates';

    protected $fillable = ['teacher_id', 'title', 'composition', 'mode', 'settings_json'];

    protected function casts(): array
    {
        return ['settings_json' => 'array'];
    }
}
