<?php

namespace Tests\Unit\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Services\TotpGenerator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TotpGeneratorTest extends TestCase
{
    // RFC 6238 reference secret "12345678901234567890" in base32.
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    #[DataProvider('rfc6238Vectors')]
    public function test_matches_rfc6238_reference_vectors(int $timestamp, string $expected): void
    {
        $this->assertSame($expected, (new TotpGenerator())->generate(self::RFC_SECRET, $timestamp));
    }

    /**
     * Six-digit truncations of the published RFC 6238 SHA-1 test vectors.
     *
     * @return array<string, array{int, string}>
     */
    public static function rfc6238Vectors(): array
    {
        return [
            't=59'          => [59, '287082'],
            't=1111111109'  => [1111111109, '081804'],
            't=1111111111'  => [1111111111, '050471'],
            't=1234567890'  => [1234567890, '005924'],
            't=2000000000'  => [2000000000, '279037'],
        ];
    }

    public function test_code_is_stable_within_a_30s_window(): void
    {
        $totp = new TotpGenerator();

        // 990–1019 is one 30s window (counter 33).
        $this->assertSame(
            $totp->generate(self::RFC_SECRET, 990),
            $totp->generate(self::RFC_SECRET, 1019),
        );
    }

    public function test_code_changes_across_window_boundary(): void
    {
        $totp = new TotpGenerator();

        // 1019 (counter 33) vs 1020 (counter 34).
        $this->assertNotSame(
            $totp->generate(self::RFC_SECRET, 1019),
            $totp->generate(self::RFC_SECRET, 1020),
        );
    }

    public function test_ignores_spaces_and_lowercase_in_secret(): void
    {
        $totp = new TotpGenerator();

        $this->assertSame(
            $totp->generate(self::RFC_SECRET, 59),
            $totp->generate('gezd gnbv gy3t qojq gezd gnbv gy3t qojq', 59),
        );
    }

    public function test_empty_secret_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TotpGenerator())->generate('   ');
    }
}
