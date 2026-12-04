<?php

namespace App\Controllers;

use App\Models\Vazifa;
use Phpn\Http\Response;

/** veb sahifalar: views/web/*.tpl */
class SahifaController
{
    public function bosh(): Response
    {
        Vazifa::jadval();
        $hammasi = db()->vazifa->latest()->all();
        return view('web/Bosh', [
            'vazifalar' => $hammasi,
            'qolgan' => count(filter($hammasi, fn ($v) => !$v['tayyor'])),
        ]);
    }
}
