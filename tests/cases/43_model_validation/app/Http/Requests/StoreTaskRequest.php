<?php

namespace App\Http\Requests;

use Phpn\FormRequest;

class StoreTaskRequest extends FormRequest
{
    public function rules(): array
    {
        return ['title' => 'required|max:20', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date', 'estimate' => 'int|min:1'];
    }

    public function authorize(): bool
    {
        return $this->request->header('x-role') !== 'guest';
    }

    public function messages(): array
    {
        return ['title.required' => 'Give the task a title', 'estimate' => 'estimate: whole hours, at least 1'];
    }
}
