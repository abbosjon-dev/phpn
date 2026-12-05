<?php

namespace App\Controllers;

use App\Models\Note;
use Phpn\Http\Request;

class NoteController
{
    public function index(): array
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
