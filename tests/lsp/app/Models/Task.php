<?php

namespace App\Models;

/** A to-do item. */
class Task
{
    public const PRIORITIES = ['low', 'normal', 'high'];

    public function __construct(
        public string $title = '',
        public bool $done = false,
        public int $id = 0,
    ) {
    }

    /** Mark the task as done and return it (fluent). */
    public function finish(): static
    {
        $this->done = true;
        return $this;
    }

    public function label(string $prefix = '- ', int $width = 40): string
    {
        return str_pad($prefix . $this->title, $width);
    }
}
