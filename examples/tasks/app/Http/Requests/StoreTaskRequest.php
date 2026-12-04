<?php

namespace App\Http\Requests;

use Phpn\FormRequest;

/** POST /api/tasks — validated before TaskController::store() runs (422 with per-field errors) */
class StoreTaskRequest extends FormRequest
{
    public function rules(): array
    {
        return ['title' => 'required|string|max:200', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date'];
    }

    public function messages(): array
    {
        return ['priority.in' => 'priority must be low, normal or high'];
    }
}
