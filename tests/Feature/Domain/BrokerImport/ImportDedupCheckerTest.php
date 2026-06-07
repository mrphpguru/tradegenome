<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerImport\Services\ImportDedupChecker;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportDedupCheckerTest extends TestCase
{
    use RefreshDatabase;

    private string $tz = 'Asia/Kolkata';

    public function test_key_is_stable_across_case_and_whitespace(): void
    {
        $date = CarbonImmutable::parse('2026-05-20', $this->tz);

        $a = ImportDedupChecker::key('NIFTY 23500 CALL 26 MAY NSE', $date);
        $b = ImportDedupChecker::key('  nifty   23500 call 26 may nse ', $date);

        $this->assertSame($a, $b);
    }

    public function test_key_differs_by_trading_date(): void
    {
        $symbol = 'NIFTY 23500 CALL 26 MAY NSE';

        $this->assertNotSame(
            ImportDedupChecker::key($symbol, CarbonImmutable::parse('2026-05-20', $this->tz)),
            ImportDedupChecker::key($symbol, CarbonImmutable::parse('2026-05-21', $this->tz)),
        );
    }

    public function test_timestamped_key_differs_from_date_key(): void
    {
        $date = CarbonImmutable::parse('2026-05-20', $this->tz);
        $opened = CarbonImmutable::parse('2026-05-20 09:17:05', $this->tz);
        $closed = CarbonImmutable::parse('2026-05-20 09:45:12', $this->tz);

        // Two intraday round-trips of the same symbol stay distinct because
        // their fill times differ — but both differ from the date-only key.
        $dateKey = ImportDedupChecker::key('X', $date);
        $timeKey = ImportDedupChecker::key('X', $date, $opened, $closed);

        $this->assertNotSame($dateKey, $timeKey);
    }

    public function test_existing_keys_only_returns_matches_for_that_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->execution($user, 'key-a');
        $this->execution($other, 'key-b');

        $checker = new ImportDedupChecker();

        $this->assertSame(['key-a'], $checker->existingKeys($user->id, ['key-a', 'key-b']));
        $this->assertSame([], $checker->existingKeys($user->id, ['key-z']));
    }

    public function test_unique_index_blocks_a_duplicate_key_for_one_user(): void
    {
        $user = User::factory()->create();
        $this->execution($user, 'dup');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->execution($user, 'dup');
    }

    public function test_null_keys_do_not_collide(): void
    {
        $user = User::factory()->create();

        // Native captures carry no dedup_key — many nulls must coexist.
        $this->execution($user, null);
        $this->execution($user, null);

        $this->assertSame(2, StrategyExecution::where('user_id', $user->id)->count());
    }

    private function execution(User $user, ?string $dedupKey): StrategyExecution
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S '.\Illuminate\Support\Str::random(8)]);
        $version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);

        return StrategyExecution::create([
            'user_id' => $user->id,
            'strategy_version_id' => $version->id,
            'symbol' => 'NIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'status' => ExecutionStatus::Closed->value,
            'dedup_key' => $dedupKey,
            'planned_at' => now(),
            'opened_at' => now(),
            'closed_at' => now(),
        ]);
    }
}
