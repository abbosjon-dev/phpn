<?php
// JSON API for the app: every route here is under /api ('api' middleware group, server.php)

use App\Controllers\AccountController;
use App\Controllers\AuthController;
use App\Controllers\TaskController;
use Phpn\Push;
use Phpn\Route;

Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
Route::put('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
Route::patch('/tasks/{task}', [TaskController::class, 'toggle'])->name('tasks.toggle');
Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');

// accounts (docs/server/auth.md): the app gets an API token (Authorization: Bearer)
Route::middleware('throttle:10,1,login')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->name('api.register');
    Route::post('/login', [AuthController::class, 'login'])->name('api.login');
});
Route::middleware('auth')->group(function () {
    Route::get('/me', [AuthController::class, 'me'])->name('api.me');
    Route::post('/logout', [AuthController::class, 'logout'])->name('api.logout');
});

// forgotten password (an e-mailed link) and two-factor setup for signed-in users
Route::middleware('throttle:10,1,password')->group(function () {
    Route::post('/forgot-password', [AccountController::class, 'forgot'])->name('api.password.forgot');
    Route::post('/reset-password', [AccountController::class, 'reset'])->name('api.password.reset');
});
Route::prefix('/two-factor')->middleware('auth')->name('two-factor.')->group(function () {
    Route::post('', [AccountController::class, 'enableTwoFactor'])->name('enable');
    Route::post('/confirm', [AccountController::class, 'confirmTwoFactor'])->name('confirm');
    Route::delete('', [AccountController::class, 'disableTwoFactor'])->middleware('2fa')->name('disable');
});

// the VAPID public key the app subscribes with (Web Push, UnifiedPush)
Route::get('/push/key', fn (): array => ['publicKey' => Push::$vapid !== null ? \Phpn\Jwt::b64(Push::$vapid['publicKey']) : ''])->name('push.key');
