<?php

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Inertia;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

Route::redirect('/', '/classrooms');
Route::get('/account-help', fn () => Inertia::render('AccountHelp'))->name('account.help');
Route::middleware('guest:web')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
});
Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->middleware('auth:web')->name('logout');
Route::middleware(['auth', 'teacher.session'])->group(function () {
    foreach (['classrooms', 'groups', 'questions', 'tests', 'archive'] as $section) {
        Route::get('/'.$section, [WorkspaceController::class, 'index'])->name($section);
    }
    Route::post('/topics', [QuestionController::class, 'topic']);
    Route::patch('/topics/{topic}', [QuestionController::class, 'topic']);
    Route::delete('/topics/{topic}', [QuestionController::class, 'removeTopic']);
    Route::get('/questions/new', [QuestionController::class, 'editor']);
    Route::get('/questions/{question}', [QuestionController::class, 'editor']);
    Route::post('/questions', [QuestionController::class, 'save']);
    Route::patch('/questions/{question}', [QuestionController::class, 'save']);
    Route::delete('/questions/{question}', [QuestionController::class, 'remove']);
    Route::get('/tests/new', [TemplateController::class, 'editor']);
    Route::get('/tests/{template}', [TemplateController::class, 'editor']);
    Route::post('/tests', [TemplateController::class, 'save']);
    Route::patch('/tests/{template}', [TemplateController::class, 'save']);
    Route::delete('/tests/{template}', [TemplateController::class, 'remove']);
    Route::get('/profile', [WorkspaceController::class, 'profile'])->name('profile');
    Route::patch('/profile', [WorkspaceController::class, 'updateProfile'])->middleware('throttle:10,1')->name('profile.update');
    Route::get('/api/classrooms/{classroom}', [WorkspaceController::class, 'room']);
    Route::get('/api/groups/{group}', [WorkspaceController::class, 'group']);
});

Route::middleware(['auth', 'teacher.session'])->group(function () {
    Route::post('/groups', [GroupController::class, 'save']);
    Route::patch('/groups/{group}', [GroupController::class, 'save']);
    Route::get('/groups/{group}', [GroupController::class, 'show']);
    Route::post('/groups/{group}/students', [GroupController::class, 'student']);
    Route::patch('/groups/{group}/students/{student}', [GroupController::class, 'student']);
    Route::get('/roster/example', [GroupController::class, 'example']);
    Route::post('/roster/preview', [GroupController::class, 'preview']);
    Route::post('/roster/import', [GroupController::class, 'commit'])->block(15, 10);
    Route::get('/classrooms/{room}/reviews/{run}', [AttendanceController::class, 'report'])->whereNumber('run')->name('teacher.reviews');
    Route::delete('/classrooms/{room}', [RoomController::class, 'remove']);
    Route::post('/classrooms/{room}/finish', [RoomController::class, 'finish']);
    Route::get('/classrooms/{room}/reports/{kind}/{format}', [AttendanceController::class, 'download'])->where('kind', 'attendance|[0-9]+')->whereIn('format', ['pdf', 'xlsx']);
    Route::post('/classrooms', [RoomController::class, 'create']);
    Route::get('/classrooms/{room}', [RoomController::class, 'show']);
    Route::post('/classrooms/{room}/transfer/{ticket}', [RoomController::class, 'decide']);
});
Route::get('/join/{room:public_code}', [RoomController::class, 'guest']);
// Read-only guest polling authenticates the encrypted room cookie on every request.
// Keep the full web session on navigation, periodic renewal and all mutations.
Route::get('/join/{room:public_code}/attendance/state', [AttendanceController::class, 'read'])
    ->name('guest.attendance.state')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        HandleInertiaRequests::class,
    ]);
Route::post('/join/{room:public_code}', [RoomController::class, 'join'])->middleware('throttle:guest-entry');

foreach (['teacher' => '/classrooms/{room}/attendance', 'guest' => '/join/{room:public_code}/attendance'] as $role => $path) {
    Route::prefix($path)->name($role.'.attendance.')->middleware($role === 'teacher' ? ['auth', 'teacher.session'] : [])->group(function () {
        Route::get('/', [AttendanceController::class, 'read'])->name('read');
        Route::post('/', [AttendanceController::class, 'write'])->name('write');
        Route::post('/tests', [AttendanceController::class, 'test'])->name('tests');
        Route::post('/queue', [AttendanceController::class, 'queue'])->name('queue');
        Route::post('/subscribe', [AttendanceController::class, 'subscribe'])->name('subscribe');
    });
}
