<?php

namespace App\Models;

use Phpn\Model;

class Post extends Model
{
    const SOFT_DELETES = true;

    public int $user_id = 0;
    public string $title = '';
    public string $slug = '';
    public ?string $body = null;
    public int $views = 0;
    public bool $published = false;
    public float $price = 0.0;
    public ?array $meta = null;
    public ?string $due = null;
    public float $rating = 0.0;
    public ?string $category = null;
    public ?int $editor_id = null;
    public ?int $created_at = null;
    public ?int $updated_at = null;
    public ?int $deleted_at = null;

    public function author(): ?User
    {
        return $this->belongsTo(User::class);
    }
}
