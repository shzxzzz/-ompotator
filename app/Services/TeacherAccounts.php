<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class TeacherAccounts
{
    public function create(string $name, string $email, string $password, string $confirmation): User
    {
        $data = ['name' => trim($name), 'email' => mb_strtolower(trim($email)), 'password' => $password, 'password_confirmation' => $confirmation];
        Validator::make($data, ['name' => ['required', 'string', 'max:100'], 'email' => ['required', 'email', 'max:254', Rule::unique('users')], 'password' => ['required', 'confirmed', Password::defaults()]])->validate();

        return User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $password]);
    }

    public function reset(User $user, string $password, string $confirmation): void
    {
        Validator::make(['password' => $password, 'password_confirmation' => $confirmation], ['password' => ['required', 'confirmed', Password::defaults()]])->validate();
        DB::transaction(function () use ($user, $password): void {
            $current = User::findOrFail($user->id);
            $current->password = $password;
            $current->session_version++;
            $current->remember_token = null;
            $current->save();
        });
    }
}
