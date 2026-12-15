<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\VerifyTeacherSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->alias(['teacher.session' => VerifyTeacherSession::class]);
        $middleware->prependToPriorityList(SubstituteBindings::class, VerifyTeacherSession::class);
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/classrooms');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->respond(function (Response $response) {
            if (! request()->expectsJson() && ! request()->is('api/*') && in_array($response->getStatusCode(), [403, 404, 419, 500, 503])) {
                return Inertia::render('Error', ['status' => $response->getStatusCode()])->toResponse(request())->setStatusCode($response->getStatusCode());
            }

            return $response;
        });
    })->create();
