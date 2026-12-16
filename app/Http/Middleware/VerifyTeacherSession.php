<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifyTeacherSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $version = $session->get('teacher_version');
        $lastActivity = $session->get('teacher_last_activity');
        $expired = ! is_numeric($lastActivity) || now()->timestamp - (int) $lastActivity >= config('session.lifetime') * 60;
        if ($version !== $request->user()?->session_version || $expired) {
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Сессия истекла. Войдите снова.'], 401);
            }

            return redirect('/login')->with('status', 'Сессия завершена. Войдите снова.');
        }
        if (! $request->routeIs('teacher.attendance.read', 'teacher.attendance.subscribe', 'teacher.reviews')) {
            $session->put('teacher_last_activity', now()->timestamp);
        }

        return $next($request);
    }
}
