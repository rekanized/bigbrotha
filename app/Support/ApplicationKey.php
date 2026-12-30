<?php

namespace App\Support;

final class ApplicationKey
{
    public static function resolve(): ?string
    {
        $configuredKey = trim((string) env('APP_KEY', ''));

        if ($configuredKey !== '') {
            return $configuredKey;
        }

        $keyFile = trim((string) env('APP_KEY_FILE', storage_path('app/private/app.key')));

        if ($keyFile === '' || ! is_file($keyFile) || ! is_readable($keyFile)) {
            return null;
        }

        return Strings::trimOrNull(@file_get_contents($keyFile));
    }
}
