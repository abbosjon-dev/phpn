<?php

namespace App\Controllers;

class InfoController
{
    // GET /api
    public function index(): array
    {
        return [
            'name' => '__APP_TITLE__',
            'version' => '1.0',
            'endpoints' => [
                'GET /api/projects?q=&archived=&page=&per=', 'GET /api/projects/{id}', 'POST /api/projects',
                'PATCH /api/projects/{id}', 'DELETE /api/projects/{id}', 'GET /api/projects/{id}/tasks?done=',
                'POST /api/projects/{id}/tasks', 'GET /api/tasks/{id}', 'PATCH /api/tasks/{id}', 'DELETE /api/tasks/{id}',
            ],
        ];
    }
}
