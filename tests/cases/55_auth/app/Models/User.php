<?php

namespace App\Models;

use Phpn\Model;

class User extends Model
{
    const FILLABLE = ['name', 'email', 'password'];
    const HIDDEN = ['password'];
    const RULES = ['name' => 'required|max:100', 'email' => 'required|email'];

    public string $name = '';
    public string $email = '';
    public string $password = '';
    public bool $is_admin = false;
}
