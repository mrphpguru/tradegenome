<?php

namespace Tests\Unit\Domain\Seeds;

use App\Domain\Seeds\Support\DeterministicUuid;
use PHPUnit\Framework\TestCase;

class DeterministicUuidTest extends TestCase
{
    public function test_same_inputs_produce_same_uuid(): void
    {
        $a = DeterministicUuid::from('averaging_loser', 'execution', 1);
        $b = DeterministicUuid::from('averaging_loser', 'execution', 1);

        $this->assertSame($a, $b);
    }

    public function test_different_ordinal_produces_different_uuid(): void
    {
        $a = DeterministicUuid::from('averaging_loser', 'execution', 1);
        $b = DeterministicUuid::from('averaging_loser', 'execution', 2);

        $this->assertNotSame($a, $b);
    }

    public function test_different_scenario_produces_different_uuid(): void
    {
        $a = DeterministicUuid::from('averaging_loser', 'signal', 1);
        $b = DeterministicUuid::from('oversized_position', 'signal', 1);

        $this->assertNotSame($a, $b);
    }

    public function test_output_is_a_valid_uuid_v5_string(): void
    {
        $uuid = DeterministicUuid::from('averaging_loser', 'signal', 7);

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid,
        );
    }

    public function test_hash_strips_dashes(): void
    {
        $hash = DeterministicUuid::hash('averaging_loser', 'workflow_session', 3);

        $this->assertSame(32, strlen($hash));
        $this->assertStringNotContainsString('-', $hash);
    }
}
