<?php

namespace App\Scopes;

use Phpn\Model;
use Phpn\ModelQuery;
use Phpn\Scope;

/** only approved comments, unless ->withoutGlobalScope(ApprovedScope::class) */
class ApprovedScope implements Scope
{
    public function apply(ModelQuery $query, Model $model): void
    {
        $query->where('approved', true);
    }
}
