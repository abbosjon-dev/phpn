<?php

namespace App\Http\Resources;

use Phpn\Http\Request;
use Phpn\JsonResource;

class LabelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['name' => $this->name, 'role' => $this->whenPivotLoaded('role')];
    }
}
