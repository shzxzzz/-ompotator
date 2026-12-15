<?php

namespace App\Providers;

use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\Question;
use App\Models\TestTemplate;
use App\Models\Topic;
use App\Models\User;
use App\Policies\TeacherOwnedPolicy;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach ([ClassGroup::class, Classroom::class, Topic::class, Question::class, TestTemplate::class] as $model) {
            Gate::policy($model, TeacherOwnedPolicy::class);
        }
        RateLimiter::for('guest-entry', fn ($request) => Limit::perMinute(15)->by($request->session()->getId()));
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers());
        Event::listen(Login::class, function (Login $event): void {
            if ($event->guard === 'web' && $event->user instanceof User && app()->bound('session')) {
                session()->put('teacher_version', $event->user->session_version);
                session()->put('teacher_last_activity', now()->timestamp);
            }
        });
    }
}
