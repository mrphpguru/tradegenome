<?php

namespace App\Domain\Seeds\Support;

final class DeterministicUuid
{
    public const NAMESPACE = '8b2b9c0e-2f7f-5b1a-9d4a-d1f6b3e7a201';

    public static function from(string $scenario, string $entity, int $ordinal): string
    {
        $name = sprintf('sd1:%s:%s:%d', $scenario, $entity, $ordinal);

        return self::uuidV5(self::NAMESPACE, $name);
    }

    public static function hash(string $scenario, string $entity, int $ordinal): string
    {
        return str_replace('-', '', self::from($scenario, $entity, $ordinal));
    }

    private static function uuidV5(string $namespace, string $name): string
    {
        $nhex = str_replace('-', '', $namespace);
        $nbin = '';

        for ($i = 0, $len = strlen($nhex); $i < $len; $i += 2) {
            $nbin .= chr((int) hexdec($nhex[$i].$nhex[$i + 1]));
        }

        $hash = sha1($nbin.$name);

        return sprintf(
            '%08s-%04s-%04x-%04x-%12s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            (hexdec(substr($hash, 12, 4)) & 0x0fff) | 0x5000,
            (hexdec(substr($hash, 16, 4)) & 0x3fff) | 0x8000,
            substr($hash, 20, 12),
        );
    }
}
