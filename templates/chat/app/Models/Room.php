<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Room extends Model
{
    const RULES = ['name' => 'required|string|min:2|max:40|regex:/^[\w -]+$/'];
    const FILLABLE = ['name'];

    public string $name = '';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function messages(): ModelQuery
    {
        return $this->hasMany(Message::class);
    }

    /** the newest $n messages, oldest first (the order a chat shows them) */
    public function recent(int $n = 50, int $after = 0): array
    {
        $query = $this->messages()->latest()->limit($n);
        return array_reverse($after > 0 ? $query->where('id', '>', $after)->get() : $query->get());
    }
}
