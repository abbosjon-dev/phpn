<?php
// JSON API: every route here is under /api and in the 'api' middleware group (server.php)

use App\Controllers\InfoController;
use App\Controllers\ProjectController;
use App\Controllers\TaskController;
use App\Http\Middleware\RequireToken;
use Phpn\Route;

Route::get('', [InfoController::class, 'index'])->name('info');

Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
Route::get('/projects/{project}/tasks', [TaskController::class, 'index'])->name('projects.tasks.index');
Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');

// writing: "Authorization: Bearer <API_TOKEN>"
Route::middleware(RequireToken::class)->group(function () {
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
    Route::post('/projects/{project}/tasks', [TaskController::class, 'store'])->name('projects.tasks.store');
    Route::patch('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
    Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');
});
