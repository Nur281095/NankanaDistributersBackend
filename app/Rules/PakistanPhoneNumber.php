<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PakistanPhoneNumber implements ValidationRule
{
    /**
     * Turns +92, 92 and 0092 forms, with spaces or dashes, into 03XXXXXXXXX.
     * Anything else is returned for validation to reject.
     */
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $compact = preg_replace('/[\s-]+/', '', $value);

        return preg_replace('/^(?:\+92|0092|92)(?=3[0-9]{9}$)/', '0', $compact);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^03[0-9]{9}$/', $value)) {
            $fail('The :attribute must be a valid Pakistani mobile number (e.g. 03001234567).');
        }
    }
}
