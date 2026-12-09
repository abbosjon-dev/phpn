<?php

declare(strict_types=1);

namespace Blog;

/**
 * One page of results.
 * @template T
 */
final class Page
{
    public readonly int $lastPage;

    /** @param list<T> $items */
    public function __construct(
        public readonly array $items,
        public readonly int $page,
        public readonly int $perPage,
        public readonly int $total,
    ) {
        $this->lastPage = max(1, (int)ceil($total / $perPage));
    }

    /** a requested page number kept within 1..last page */
    public static function clamp(int $page, int $total, int $perPage): int
    {
        return min(max(1, $page), max(1, (int)ceil($total / $perPage)));
    }

    public function hasPrevious(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->page < $this->lastPage;
    }

    public function meta(): array
    {
        return ['page' => $this->page, 'per_page' => $this->perPage, 'total' => $this->total, 'last_page' => $this->lastPage];
    }
}
