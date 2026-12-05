<?php

namespace App\Models;

use Phpn\Model;

/** an account on the server: auth()->attempt() / auth()->verify() check "email" + "password" (a password_hash()) */
class User extends Model
{
    const FILLABLE = ['name', 'email', 'password'];
    /** never in JSON responses */
    const HIDDEN = ['password'];
    const RULES = ['name' => 'required|string|max:100', 'email' => 'required|email|max:200'];

    public string $name = '';
    public string $email = '';
    public string $password = '';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    /** the user's tasks (tasks.user_id) */
    public function tasks(): \Phpn\ModelQuery
    {
        return $this->hasMany(Task::class);
    }
}
