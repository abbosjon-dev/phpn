<?php

namespace App\Controllers;

class HomeController
{
    // GET / — the API answers JSON; the admin is the app (phpn run)
    public function index(): array
    {
        return ['name' => '__APP_TITLE__', 'api' => '/api', 'app' => 'phpn run main.php'];
    }
}
