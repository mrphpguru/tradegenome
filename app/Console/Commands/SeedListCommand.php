<?php

namespace App\Console\Commands;

use App\Domain\Seeds\Sets\SeedRegistry;
use App\Domain\Seeds\Support\EnvironmentGuard;
use Illuminate\Console\Command;

class SeedListCommand extends Command
{
    protected $signature = 'seed:list';

    protected $description = 'List every registered SD-1 persona and scenario.';

    public function handle(SeedRegistry $registry): int
    {
        EnvironmentGuard::assertNotProduction();

        $this->info('SD-1 Canonical Personas');
        $personaRows = [];
        foreach ($registry->personas() as $persona) {
            $personaRows[] = [$persona->id(), $persona->name(), $persona->email(), $persona->description()];
        }
        $this->table(['id', 'name', 'email', 'description'], $personaRows);

        $this->newLine();
        $this->info('SD-1 Canonical Scenarios');
        $scenarioRows = [];
        foreach ($registry->scenarios() as $scenario) {
            $scenarioRows[] = [
                $scenario->id(),
                implode(',', $scenario->tags()),
                $scenario->description(),
            ];
        }
        $this->table(['id', 'tags', 'description'], $scenarioRows);

        return self::SUCCESS;
    }
}
