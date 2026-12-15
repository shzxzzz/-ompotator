<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::ignoreRoutes();
        $this->app->singleton(LogoutResponse::class, fn () => new class implements LogoutResponse
        {
            public function toResponse($request)
            {
                return redirect('/login');
            }
        });
    }

    public function boot(): void
    {
        Fortify::loginView(function () {
            Inertia::clearHistory();

            return Inertia::render('Login');
        });
        Fortify::authenticateUsing(function (Request $request): ?User {
            $request->merge(['remember' => false]);
            $user = User::where('email', Str::lower(trim((string) $request->input('email'))))->first();

            return $user && Hash::check((string) $request->input('password'), $user->password) ? $user : null;
        });
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(Str::lower(trim((string) $request->input('email'))).'|'.$request->ip()));
    }
}
