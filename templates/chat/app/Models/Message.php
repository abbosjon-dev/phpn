<?php

namespace App\Models;

use Phpn\Model;

class Message extends Model
{
    const RULES = ['author' => 'required|string|max:40', 'text' => 'required|string|max:1000'];
    const FILLABLE = ['author', 'text'];

    public int $room_id = 0;
    public string $author = '';
    public string $text = '';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function room(): ?Room
    {
        return $this->belongsTo(Room::class);
    }
}
