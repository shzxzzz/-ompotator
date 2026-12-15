<?php

use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;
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
    Route::get('/profile', [WorkspaceController::class, 'profile'])->name('profile');
    Route::patch('/profile', [WorkspaceController::class, 'updateProfile'])->middleware('throttle:10,1')->name('profile.update');
    Route::get('/api/classrooms/{classroom}', [WorkspaceController::class, 'room']);
    Route::get('/api/groups/{group}', [WorkspaceController::class, 'group']);
});
