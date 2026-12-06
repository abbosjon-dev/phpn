<?php

namespace App\Http\Resources;

use Phpn\Http\Request;
use Phpn\ResourceCollection;

/** a collection with its own shape */
class ArticleCollection extends ResourceCollection
{
    public string $collects = ArticleResource::class;

    public function toArray(Request $request): array
    {
        return ['items' => $this->collection, 'count' => $this->count()];
    }
}
