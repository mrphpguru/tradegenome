<?php

namespace App\Domain\Seeds\Support;

use RuntimeException;

final class EnvironmentGuard
{
    public static function assertNotProduction(): void
    {
        $env = (string) (function_exists('app') ? app()->environment() : ($_ENV['APP_ENV'] ?? 'production'));

        if ($env === 'production') {
            throw new RuntimeException(
                'SD-1 seeders refuse to run in production. APP_ENV='.$env,
            );
        }
    }
}
