<?php
// JSON for the reader app (main.php): every route here is under /api

use App\Controllers\ApiController;
use Phpn\Route;

Route::get('/posts', [ApiController::class, 'posts'])->name('api.posts.index');
Route::get('/posts/{slug}', [ApiController::class, 'post'])->name('api.posts.show');
Route::post('/posts/{slug}/comments', [ApiController::class, 'comment'])->name('api.posts.comment');
Route::get('/tags', [ApiController::class, 'tags'])->name('api.tags');
