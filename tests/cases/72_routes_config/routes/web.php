<?php

use App\Controllers\PageController;
use Phpn\Route;

Route::get('/', [PageController::class, 'home'])->name('home');
Route::view('/about', 'web/About', ['title' => 'About us'])->name('about');
Route::redirect('/old-about', '/about', 301);
Route::match(['GET', 'POST'], '/contact', [PageController::class, 'contact'])->name('contact');

Route::prefix('/admin')->middleware('role:admin,owner')->name('admin.')->group(function () {
    Route::get('/users/{user}', [PageController::class, 'user'])->name('users.show');
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/{year}/{month}', [PageController::class, 'report'])->name('monthly');
    });
});
