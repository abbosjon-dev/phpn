<?php

declare(strict_types=1);

namespace Blog;

/** why an archive was refused: $reason (a key of the "import.zip_*" texts) and its values */
final class ZipError extends \RuntimeException
{
    /** @param array<string, string|int> $params */
    public function __construct(public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct("zip: $reason" . ($params ? ' ' . json_encode($params) : ''));
    }
}
