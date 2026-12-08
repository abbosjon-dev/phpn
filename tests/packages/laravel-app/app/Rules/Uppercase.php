<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** a rule object: the first letter must be a capital */
class Uppercase implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || $value === '' || strtoupper($value[0]) !== $value[0]) {
            $fail('The :attribute must start with a capital letter.');
        }
    }
}
