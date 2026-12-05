<?php

namespace App\Http\Resources;

use Phpn\Paginator;

/**
 * API resources turn models into the JSON clients see — the shape is decided here, not by the table, so columns can
 * change without breaking clients. Each resource has make() (one model) and collection() (a list).
 */
abstract class Resource
{
    /** a page: {"data": [...], "meta": {"page", "perPage", "total", "lastPage"}, "links": {"next", "prev"}} */
    public static function paginated(Paginator $p, array $data, string $url): array
    {
        $sep = str_contains($url, '?') ? '&' : '?';
        return [
            'data' => $data,
            'meta' => ['page' => $p->page, 'perPage' => $p->perPage, 'total' => $p->total, 'lastPage' => $p->lastPage],
            'links' => [
                'next' => $p->hasMore() ? "$url{$sep}page=" . ($p->page + 1) : null,
                'prev' => $p->page > 1 ? "$url{$sep}page=" . ($p->page - 1) : null,
            ],
        ];
    }

    /** unix seconds -> ISO 8601 (UTC), null stays null */
    public static function time(?int $ts): ?string
    {
        return $ts === null ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
