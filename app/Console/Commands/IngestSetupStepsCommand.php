<?php

namespace App\Console\Commands;

use App\Domain\Strategy\Services\SetupStepIngest;
use Illuminate\Console\Command;

/** Sentinel's setup steps into strategy_setup_steps (doc 96 W2b); --verify proves the table equals the outbox files. */
class IngestSetupStepsCommand extends Command
{
    protected $signature = 'strategy:ingest-setup-steps {--verify : compare every stored step with its outbox line; exit 1 on any difference}';

    protected $description = 'Copy Sentinel strategy setup steps (forming to SL / target) into strategy_setup_steps';

    public function handle(SetupStepIngest $ingest): int
    {
        $bad = false;
        foreach ($ingest->markets() as $market) {
            if ($this->option('verify')) {
                $v = $ingest->verify($market);
                $bad = $bad || $v['missing'] || $v['different'] || $v['extra'];
                $this->line(sprintf('%-8s file %5d · table %5d · missing %d · different %d · extra %d', $market, $v['file'], $v['table'], $v['missing'], $v['different'], $v['extra']));

                continue;
            }
            $r = $ingest->ingest($market);
            if ($r['inserted'] || $r['broken'] || $this->getOutput()->isVerbose()) {
                $this->line(sprintf('%-8s read %5d · inserted %4d%s', $market, $r['read'], $r['inserted'], $r['broken'] ? " · {$r['broken']} unreadable lines" : ''));
            }
        }

        return $bad ? self::FAILURE : self::SUCCESS;
    }
}
