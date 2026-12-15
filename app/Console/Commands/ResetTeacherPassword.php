<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TeacherAccounts;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ResetTeacherPassword extends Command
{
    protected $signature = 'teacher:reset-password {email}';

    protected $description = 'Восстановить пароль преподавателя и отозвать его сессии';

    public function handle(TeacherAccounts $accounts): int
    {
        $user = User::where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if (! $user) {
            $this->error('Преподаватель с таким email не найден.');

            return self::FAILURE;
        }
        try {
            $accounts->reset($user, (string) $this->secret('Новый пароль', false), (string) $this->secret('Повторите пароль', false));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        }
        $this->info('Пароль изменён. Все прежние сессии отозваны.');

        return self::SUCCESS;
    }
}
