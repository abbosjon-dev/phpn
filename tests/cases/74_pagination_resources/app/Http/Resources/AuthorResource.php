<?php

namespace App\Http\Resources;

use Phpn\Http\Request;
use Phpn\JsonResource;

class AuthorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['name' => $this->name, 'email' => $this->whenHas('email')];
    }
}
