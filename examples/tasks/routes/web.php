<?php
// HTML pages: the 'web' middleware group (server.php: csrf) applies to every route here

use App\Controllers\AccountController;
use App\Controllers\PageController;
use Phpn\Route;

Route::get('/', [PageController::class, 'home'])->name('home');

// session login for the web page (a cookie); the forgotten-password link and the two-factor step
Route::middleware('guest')->group(function () {
    Route::get('/login', [PageController::class, 'loginForm'])->name('login');
    Route::post('/login', [PageController::class, 'login'])->middleware('throttle:10,1,login');
    Route::get('/forgot-password', [AccountController::class, 'forgotForm'])->name('password.request');
    Route::post('/forgot-password', [AccountController::class, 'sendLink'])->middleware('throttle:5,1,forgot')->name('password.email');
    Route::get('/reset-password', [AccountController::class, 'resetForm'])->name('password.reset');
    Route::post('/reset-password', [AccountController::class, 'resetPassword'])->middleware('throttle:10,1,reset')->name('password.update');
    Route::get('/two-factor', [AccountController::class, 'challengeForm'])->name('two-factor.challenge');
    Route::post('/two-factor', [AccountController::class, 'challenge'])->middleware('throttle:10,1,two-factor');
});
Route::post('/logout', [PageController::class, 'logout'])->name('logout');
