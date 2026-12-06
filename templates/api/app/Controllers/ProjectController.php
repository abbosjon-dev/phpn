<?php

namespace App\Controllers;

use App\Http\Requests\ProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use Phpn\Http\Response;
use Phpn\JsonResource;

class ProjectController
{
    // GET /api/projects?q=web&archived=0&page=1&per=20
    // -> {"data": [...], "links": {"first", "last", "prev", "next"}, "meta": {"page", "perPage", "total", "lastPage", "from", "to"}}
    public function index(string $q = '', string $archived = '', int $per = 20): JsonResource
    {
        $query = Project::withTaskCounts()->search('name', trim($q))->latest();
        if ($archived !== '') {
            $query = $query->where('archived', in_array($archived, ['1', 'true'], true));
        }
        // paginate() without a page reads ?page= and keeps the other query parameters in the links
        return ProjectResource::collection($query->paginate(perPage: max(1, min(100, $per))));
    }

    // GET /api/projects/1 -> with its tasks
    public function show(Project $project): JsonResource
    {
        return ProjectResource::make($project->load('tasks')->loadTaskCounts());
    }

    // POST /api/projects -> 201
    public function store(ProjectRequest $req): Response
    {
        $project = Project::create($req->validated());
        return ProjectResource::make($project)->response(201)->header('Location', "/api/projects/{$project->id}");
    }

    // PATCH /api/projects/1 — only the fields sent change
    public function update(Project $project, ProjectRequest $req): JsonResource
    {
        return ProjectResource::make($project->update($req->validated())->loadTaskCounts());
    }

    // DELETE /api/projects/1 -> 204 (its tasks go too)
    public function destroy(Project $project): bool
    {
        $project->delete();
        return true;
    }
}
