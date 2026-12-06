<?php
// HTML pages ('web' middleware group)

use App\Controllers\PageController;
use Phpn\Route;

Route::get('/', [PageController::class, 'home'])->name('home');
