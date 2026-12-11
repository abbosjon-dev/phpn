<?php
// HTML pages ('web' middleware group)

use App\Controllers\AdminController;
use App\Controllers\BlogController;
use App\Controllers\FeedController;
use App\Http\Middleware\AdminAuth;
use Phpn\Route;

Route::get('/', [BlogController::class, 'index'])->name('home');
Route::get('/posts/{slug}', [BlogController::class, 'show'])->name('posts.show');
Route::post('/posts/{slug}/comments', [BlogController::class, 'comment'])->name('posts.comment');
Route::get('/tags/{slug}', [BlogController::class, 'tag'])->name('tags.show');
Route::get('/feed.xml', [FeedController::class, 'rss'])->name('feed');

// HTML forms only send GET and POST: updates are POST /admin/posts/{post}, deletes POST …/delete
Route::prefix('/admin')->middleware(AdminAuth::class)->name('admin.')->group(function () {
    Route::get('', [AdminController::class, 'index'])->name('index');
    Route::get('/posts/new', [AdminController::class, 'create'])->name('posts.create');
    Route::post('/posts', [AdminController::class, 'store'])->name('posts.store');
    Route::get('/posts/{post}/edit', [AdminController::class, 'edit'])->name('posts.edit');
    Route::post('/posts/{post}', [AdminController::class, 'update'])->name('posts.update');
    Route::post('/posts/{post}/delete', [AdminController::class, 'destroy'])->name('posts.destroy');
});
