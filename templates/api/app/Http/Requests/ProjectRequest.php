<?php

namespace App\Http\Requests;

use Phpn\FormRequest;

/** POST /api/projects (name required) and PATCH /api/projects/{id} (every field optional) */
class ProjectRequest extends FormRequest
{
    public function rules(): array
    {
        $required = $this->request->method === 'POST' ? 'required|' : '';
        return ['name' => $required . 'string|min:2|max:100', 'description' => 'string|max:2000', 'archived' => 'bool'];
    }

    public function messages(): array
    {
        return ['name.required' => 'Give the project a name'];
    }
}
