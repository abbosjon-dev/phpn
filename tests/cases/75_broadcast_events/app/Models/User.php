<?php

namespace App\Models;

use Phpn\Model;

class User extends Model
{
    const FILLABLE = ['name', 'email', 'password'];
    const HIDDEN = ['password'];

    public string $name = '';
    public string $email = '';
    public string $password = '';
}
