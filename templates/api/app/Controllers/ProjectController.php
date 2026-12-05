<?php

namespace App\Controllers;

use App\Http\Requests\ProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use Phpn\Http\Response;

class ProjectController
{
    // GET /api/projects?q=web&archived=0&page=1&per=20
    public function index(string $q = '', string $archived = '', int $page = 1, int $per = 20): array
    {
        $query = Project::query()->search('name', trim($q))->latest();
        if ($archived !== '') {
            $query = $query->where('archived', in_array($archived, ['1', 'true'], true));
        }
        $p = $query->paginate($page, max(1, min(100, $per)));
        $url = '/api/projects' . ($q !== '' ? '?q=' . rawurlencode($q) : '');
        return ProjectResource::paginated($p, ProjectResource::collection($p->data), $url);
    }

    // GET /api/projects/1 -> with its tasks
    public function show(Project $project): array
    {
        return ['data' => ProjectResource::make($project, withTasks: true)];
    }

    // POST /api/projects -> 201
    public function store(ProjectRequest $req): Response
    {
        $project = Project::create($req->validated());
        return Response::json(['data' => ProjectResource::make($project)], 201)->header('Location', "/api/projects/{$project->id}");
    }

    // PATCH /api/projects/1 — only the fields sent change
    public function update(Project $project, ProjectRequest $req): array
    {
        return ['data' => ProjectResource::make($project->update($req->validated()))];
    }

    // DELETE /api/projects/1 -> 204 (its tasks go too)
    public function destroy(Project $project): bool
    {
        $project->delete();
        return true;
    }
}
