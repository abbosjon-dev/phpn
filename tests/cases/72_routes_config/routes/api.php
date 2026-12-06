<?php
// every route here gets the /api prefix and the 'api' middleware group

use App\Controllers\NoteController;
use App\Http\Middleware\Stamp;
use Phpn\Route;

Route::apiResource('notes', NoteController::class);
Route::get('/ping', fn (): array => ['pong' => true])->name('ping')->middleware(Stamp::class);
Route::get('/config', fn (): array => ['name' => config('app.name'), 'limit' => config('features.limits.tasks')])->name('config');
