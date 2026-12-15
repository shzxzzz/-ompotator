<?php

namespace App\Console\Commands;

use App\Services\TeacherAccounts;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class CreateTeacher extends Command
{
    protected $signature = 'teacher:create';

    protected $description = 'Создать аккаунт преподавателя с закрытым вводом пароля';

    public function handle(TeacherAccounts $accounts): int
    {
        $name = $this->ask('Имя');
        $email = $this->ask('Email');
        $password = $this->secret('Пароль', false);
        $confirmation = $this->secret('Повторите пароль', false);
        try {
            $accounts->create((string) $name, (string) $email, (string) $password, (string) $confirmation);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        }
        $this->info('Аккаунт преподавателя создан.');

        return self::SUCCESS;
    }
}
