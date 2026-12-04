<?php

namespace App\Controllers;

use App\Models\Task;
use Phpn\Http\Response;

/** web pages: views/web/*.tpl */
class PageController
{
    public function home(): Response
    {
        return view('web/Home', [
            'tasks' => Task::latest()->get(),
            'remaining' => Task::where('done', false)->count(),
        ]);
    }
}
