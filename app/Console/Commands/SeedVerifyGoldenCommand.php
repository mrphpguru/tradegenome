<?php

namespace App\Console\Commands;

use App\Domain\Seeds\Support\EnvironmentGuard;
use App\Domain\Seeds\Verifiers\GoldenSetVerifier;
use Illuminate\Console\Command;

class SeedVerifyGoldenCommand extends Command
{
    protected $signature = 'seed:verify-golden';

    protected $description = 'Verify the SD-1 Golden Analytical Set invariants.';

    public function handle(GoldenSetVerifier $verifier): int
    {
        EnvironmentGuard::assertNotProduction();

        $result = $verifier->verify();

        foreach ($result['checks'] as $check) {
            $this->line('  ✓ '.$check);
        }

        if ($result['ok']) {
            $this->info('All golden-set invariants hold.');
            return self::SUCCESS;
        }

        foreach ($result['failures'] as $failure) {
            $this->error('  ✗ '.$failure);
        }

        $this->error('Golden-set verification failed.');
        return self::FAILURE;
    }
}
