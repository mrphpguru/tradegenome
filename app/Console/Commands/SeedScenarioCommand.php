<?php

namespace App\Console\Commands;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Sets\SeedRegistry;
use App\Domain\Seeds\Support\EnvironmentGuard;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SeedScenarioCommand extends Command
{
    protected $signature = 'seed:scenario
        {--scenario= : Scenario id (see seed:list)}
        {--user= : Target user id (must exist)}
        {--anchor= : Optional Y-m-d clock anchor override}';

    protected $description = 'Run a single SD-1 scenario against an existing user.';

    public function handle(SeedRegistry $registry): int
    {
        EnvironmentGuard::assertNotProduction();

        $scenarioId = (string) $this->option('scenario');
        $userId     = (int) $this->option('user');
        $anchor     = $this->option('anchor');

        if ($scenarioId === '') {
            $this->error('--scenario is required (see seed:list).');
            return self::INVALID;
        }

        if ($userId <= 0) {
            $this->error('--user is required and must be a positive integer.');
            return self::INVALID;
        }

        $user = User::query()->find($userId);
        if ($user === null) {
            $this->error("User {$userId} not found.");
            return self::FAILURE;
        }

        try {
            $scenario = $registry->scenarioById($scenarioId);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::INVALID;
        }

        $clock = $anchor === null
            ? DeterministicClock::default()
            : DeterministicClock::withAnchor($anchor);

        DB::transaction(fn () => $scenario->build($user, $clock));

        $this->info("Applied scenario '{$scenarioId}' to user #{$user->id} ({$user->email}).");
        return self::SUCCESS;
    }
}
