<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class TeacherOwnedPolicy
{
    public function view(User $user, Model $model): bool
    {
        return (int) $model->getAttribute('teacher_id') === $user->id;
    }
}
