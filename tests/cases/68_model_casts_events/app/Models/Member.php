<?php

namespace App\Models;

use Phpn\Model;

class Member extends Model
{
    const HIDDEN = ['password'];
    const APPENDS = ['full_name'];
    const TIMESTAMPS = false;

    public string $first_name = '';
    public string $last_name = '';
    public string $email = '';
    public string $password = '';
    public bool $active = true;
    public int $logins = 0;

    /** accessor: $member->full_name */
    public function getFullNameAttribute(): string
    {
        return trim("$this->first_name $this->last_name");
    }

    /** accessor for a column: overrides the stored value when read through ->initials */
    public function getInitialsAttribute(): string
    {
        return strtoupper($this->first_name[0] . $this->last_name[0]);
    }

    /** mutators: run on create() / fill() / update(), not when rows are read */
    public function setEmailAttribute(string $v): string
    {
        return strtolower(trim($v));
    }

    public function setPasswordAttribute(string $v): string
    {
        return 'hashed:' . strrev($v);
    }
}
