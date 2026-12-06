<?php

namespace App\Http\Resources;

use Phpn\Http\Request;
use Phpn\JsonResource;

class ArticleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug(),
            'author' => AuthorResource::make($this->whenLoaded('author')),
            'notes' => $this->whenLoaded('notes', fn ($notes) => $notes->pluck('text')),
            'notesCount' => $this->whenCounted('notes'),
            'labels' => LabelResource::collection($this->whenLoaded('labels')),
            'secret' => $this->when($request->query('admin') === '1', fn () => $this->secret),
            'state' => $this->when($this->published, 'live', 'draft'),
            $this->mergeWhen($this->published, ['badge' => 'new', 'stars' => $this->whenNotNull(null)]),
            $this->merge(['kind' => 'article']),
        ];
    }

    public function with(Request $request): array
    {
        return ['version' => 2];
    }
}
