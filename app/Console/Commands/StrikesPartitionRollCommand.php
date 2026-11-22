<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Retention\StrikePartitions;
use Illuminate\Console\Command;

/** Close the finished month of option_chain_strikes into its own partition (docs/TODO.md 6g). Idempotent. */
class StrikesPartitionRollCommand extends Command
{
    protected $signature = 'market:strikes-partition-roll';

    protected $description = 'Split the finished month of option_chain_strikes off the open partition (monthly; safe to repeat)';

    public function handle(): int
    {
        $made = StrikePartitions::roll();
        $this->line($made === null ? 'Nothing to roll: '.implode(', ', StrikePartitions::partitions() ?: ['not partitioned'])
            : "Partition {$made} closed.");

        return self::SUCCESS;
    }
}
