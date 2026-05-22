<?php

namespace App\Console\Commands;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Sets\GoldenAnalyticalSet;
use App\Domain\Seeds\Support\EnvironmentGuard;
use App\Models\User;
use Illuminate\Console\Command;

class SeedGoldenSetCommand extends Command
{
    protected $signature = 'seed:golden-set
        {--reset : Wipe existing seed users before applying}
        {--anchor= : Optional Y-m-d clock anchor override}';

    protected $description = 'Apply the SD-1 Golden Analytical Set (5 personas + their scenarios).';

    public function handle(GoldenAnalyticalSet $set): int
    {
        EnvironmentGuard::assertNotProduction();

        $reset = (bool) $this->option('reset');
        $anchor = $this->option('anchor');

        $existing = User::query()
            ->where('email', 'like', '%'.GoldenAnalyticalSet::SEED_EMAIL_DOMAIN)
            ->count();

        if ($existing > 0 && ! $reset) {
            $this->error("Found {$existing} existing seed user(s). Re-run with --reset to wipe and re-seed.");
            return self::INVALID;
        }

        if ($reset) {
            $removed = $set->reset();
            $this->warn("Wiped {$removed} existing seed user(s) and their provenance.");
        }

        $clock = $anchor === null
            ? DeterministicClock::default()
            : DeterministicClock::withAnchor($anchor);

        $summary = $set->apply($clock);

        $rows = [];
        foreach ($summary as $personaId => $data) {
            $rows[] = [
                $personaId,
                $data['user_id'],
                $data['scenarios'] === [] ? '—' : implode(',', $data['scenarios']),
            ];
        }

        $this->info('Golden set applied.');
        $this->table(['persona', 'user_id', 'scenarios'], $rows);

        return self::SUCCESS;
    }
}
