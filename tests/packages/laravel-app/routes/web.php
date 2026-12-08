<?php

use App\Http\Controllers\HomeController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\UserController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->group(function () {
    Route::get('/', [HomeController::class, 'index'])->name('home');
    Route::get('/posts/{post}', [HomeController::class, 'post'])->whereNumber('post')->name('posts.show');
    Route::get('/hello/{name?}', fn (Request $request, ?string $name = 'guest') => 'Hello, ' . e($name) . ' (' . $request->method() . ')');
    Route::get('/boom', fn () => collect([1, 2])->firstOrFail(fn ($v) => $v > 5));
    Route::redirect('/home', '/', 301);
});

Route::prefix('api')->middleware('api')->name('api.')->group(function () {
    Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
    Route::get('/stats', [UserController::class, 'stats']);
    // a resource registration: its routes are added when the pending registration is destroyed
    Route::apiResource('posts', PostController::class)->only(['index', 'update', 'destroy']);
    Route::post('/users/{user}/posts', [PostController::class, 'store'])->name('users.posts.store');
    Route::get('/admins/{admin}', fn (User $admin) => ['admin' => $admin->name]);
    Route::get('/routes', fn () => collect(Route::getRoutes()->getRoutes())
        ->map(fn ($r) => implode('|', $r->methods()) . ' ' . $r->uri() . ($r->getName() ? ' as ' . $r->getName() : ''))
        ->values());
});

// explicit binding: {admin} only matches administrators
Route::bind('admin', fn (string $value) => User::where('id', $value)->where('is_admin', true)->firstOrFail());
