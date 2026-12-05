<?php

namespace App\Http\Requests;

use Phpn\FormRequest;

/** POST /api/projects/{id}/tasks (title required) and PATCH /api/tasks/{id} (every field optional) */
class TaskRequest extends FormRequest
{
    public function rules(): array
    {
        $required = $this->request->method === 'POST' ? 'required|' : '';
        return ['title' => $required . 'string|max:200', 'priority' => 'in:low,normal,high', 'done' => 'bool', 'due' => 'nullable|date'];
    }
}
