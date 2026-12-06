<?php
// the API answers JSON; the admin itself is the app (phpn run)

use App\Controllers\HomeController;
use Phpn\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
