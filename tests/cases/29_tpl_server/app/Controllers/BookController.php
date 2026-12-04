<?php

namespace App\Controllers;

use Phpn\Http\Request;
use Phpn\Http\Response;

class BookController
{
    public function __construct()
    {
        db()->table('book', id: 'pk', title: 'text', author: 'text', pages: 'int = 0', finished: 'bool = false');
    }

    public function index(int $page = 1, string $q = ''): array
    {
        return db()->book->search('title', $q)->oldest()->page($page, 2)->all();
    }

    public function store(Request $r): array
    {
        $d = $r->validate(title: 'required|max:40', author: 'required', pages: 'int');
        return db()->book->create($d);
    }

    public function show(int $id): ?array
    {
        return db()->book->find($id);
    }

    public function toggleFinished(int $id): array
    {
        $b = db()->book->findOrFail($id);
        db()->book->update($id, finished: !$b['finished']);
        return db()->book->find($id);
    }

    public function destroy(int $id): bool
    {
        db()->book->delete($id) || abort(404);
        return true;
    }

    public static function stats(): array
    {
        return ['total' => db()->book->count(), 'finished' => db()->book->where('finished', true)->count()];
    }

    public function home(): Response
    {
        return view('web/Home', ['books' => db()->book->oldest()->all(), 'title' => 'Books <reader\'s list>']);
    }
}
