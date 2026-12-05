<?php

namespace App\Models;

use Phpn\Model;

/** synced: uuid (set by Phpn\Sync), soft deletes (deletions sync as tombstones) */
class Task extends Model
{
    const SOFT_DELETES = true;
    const RULES = ['title' => 'required|max:200', 'priority' => 'in:low,normal,high'];
    const FILLABLE = ['title', 'done', 'priority'];

    public string $title = '';
    public bool $done = false;
    public string $priority = 'normal';
    public ?int $created_at = null;
    public ?int $updated_at = null;
    public ?int $deleted_at = null;
}
