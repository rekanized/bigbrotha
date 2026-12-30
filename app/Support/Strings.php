<?php

namespace App\Support;

final class Strings
{
    public static function trimOrNull(mixed $value): ?string
    {
        $trimmed = is_string($value) ? trim($value) : '';

        return $trimmed === '' ? null : $trimmed;
    }
}
