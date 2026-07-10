<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Util;

use RuntimeException;

/**
 * IdGenerator creates unique IDs for compiler entities.
 *
 * In Sprint 1, uses UUIDs. Later sprints may use hash-based IDs for determinism.
 */
final class IdGenerator
{
    /**
     * Generate a unique draft ID.
     */
    public static function draftId(): string
    {
        return 'draft_'.self::uuid();
    }

    /**
     * Generate a unique version ID.
     */
    public static function versionId(): string
    {
        return 'version_'.self::uuid();
    }

    /**
     * Generate a UUID (v4).
     */
    private static function uuid(): string
    {
        try {
            $bytes = random_bytes(16);

            // Set version to 4 (random)
            $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
            // Set variant to RFC 4122
            $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

            return sprintf(
                '%02x%02x%02x%02x-%02x%02x-%02x%02x-%02x%02x-%02x%02x%02x%02x%02x%02x',
                ord($bytes[0]), ord($bytes[1]), ord($bytes[2]), ord($bytes[3]),
                ord($bytes[4]), ord($bytes[5]), ord($bytes[6]), ord($bytes[7]),
                ord($bytes[8]), ord($bytes[9]), ord($bytes[10]), ord($bytes[11]),
                ord($bytes[12]), ord($bytes[13]), ord($bytes[14]), ord($bytes[15])
            );
        } catch (\Exception $e) {
            throw new RuntimeException('Failed to generate UUID: '.$e->getMessage());
        }
    }
}
