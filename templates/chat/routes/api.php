<?php
// rooms and messages: every route here is under /api

use App\Controllers\ChatController;
use Phpn\Route;

Route::get('/rooms', [ChatController::class, 'rooms'])->name('rooms.index');
Route::post('/rooms', [ChatController::class, 'createRoom'])->name('rooms.store');
Route::get('/rooms/{room}/messages', [ChatController::class, 'messages'])->name('rooms.messages.index');
Route::post('/rooms/{room}/messages', [ChatController::class, 'post'])->name('rooms.messages.store');
