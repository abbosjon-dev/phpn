<?php

namespace App\Models;

use Phpn\Model;

class User extends Model
{
    const FILLABLE = ['name', 'email', 'password'];
    const HIDDEN = ['password'];
    const TIMESTAMPS = false;

    public string $name = '';
    public string $email = '';
    public string $password = '';
    public ?int $email_verified_at = null;
}
