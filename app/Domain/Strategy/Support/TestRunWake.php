<?php

namespace App\Domain\Strategy\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Tells Sentinel's public-lab loop to look at the test queue now (publiclab/wake.py) instead of at its next minute.
 * One note is enough, so the list never holds more than one. Without Redis the test starts at the minute check.
 */
final class TestRunWake
{
    public const NOTES = 'strategy-tests:wake';

    public static function ring(): void
    {
        DB::afterCommit(function () {
            try {
                Redis::rpush(self::NOTES, '1');
                Redis::ltrim(self::NOTES, -1, -1);
            } catch (Throwable) {
                // the minute check finds it
            }
        });
    }
}
