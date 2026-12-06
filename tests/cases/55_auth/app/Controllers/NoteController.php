<?php

namespace App\Controllers;

use App\Models\Note;
use Phpn\Collection;
use Phpn\Http\Request;

class NoteController
{
    public function index(): Collection
    {
        return Note::where('user_id', auth()->id())->get();
    }

    public function store(Request $r): Note
    {
        return Note::createWith(['user_id' => auth()->id()], $r->validate(text: 'required'));
    }

    public function admin(): array
    {
        return ['admin' => true];
    }
}
