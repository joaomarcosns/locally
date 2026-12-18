<?php

namespace App\Rules;

use App\Support\IcuMessage;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class IcuMessageRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && $error = IcuMessage::error($value)) {
            $fail($error);
        }
    }
}
