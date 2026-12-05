<?php

namespace App\Controllers;

use App\Models\Room;
use Phpn\Http\Response;

class PageController
{
    // GET / — what the server is and how to connect
    public function home(): Response
    {
        return view('web/Home', ['rooms' => Room::query()->orderBy('name')->get()]);
    }
}
