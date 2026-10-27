<?php

namespace Tests\Unit\Console;

use App\Console\Commands\DbPullCommand;
use Tests\TestCase;

class DbPullSentinelProtectionTest extends TestCase
{
    public function test_config_protects_every_sentinel_table(): void
    {
        $cfg = config('dbpull');

        $this->assertContains('sentinel_', $cfg['ignore_prefixes']);
        foreach (['sentinel_raw_candles', 'sentinel_candle_observations', 'sentinel_facts', 'SENTINEL_FACTS',
            'Sentinel_Shadow_Observations', 'sentinel_schema_migrations'] as $table) {
            $this->assertTrue(DbPullCommand::isProtected($table, $cfg), $table);
        }
    }

    public function test_existing_behaviour_is_unchanged_for_other_tables(): void
    {
        $cfg = config('dbpull');

        foreach (['migrations', 'sessions', 'cache', 'jobs', 'failed_jobs'] as $ignored) {
            $this->assertTrue(DbPullCommand::isProtected($ignored, $cfg), $ignored);
        }
        foreach (['market_candles', 'forex_candles', 'users', 'option_chain_captures', 'sentinelx_other',
            'my_sentinel_table'] as $pulled) {
            $this->assertFalse(DbPullCommand::isProtected($pulled, $cfg), $pulled);
        }
    }

    public function test_the_trade_journal_and_everything_pointing_at_a_trade_stay_local(): void
    {
        $cfg = config('dbpull');

        foreach (['strategies', 'strategy_versions', 'execution_groups', 'strategy_executions', 'trade_legs', 'execution_reviews', 'execution_review_versions', 'execution_checklists',
            'execution_evidence', 'trade_screenshots', 'journal_entries', 'behavioral_signals', 'ai_insights',
            'legacy_trade_migrations'] as $table) {
            $this->assertTrue(DbPullCommand::isProtected($table, $cfg), $table);
        }
        foreach (['instruments', 'trade_plans', 'users'] as $pulled) {
            $this->assertFalse(DbPullCommand::isProtected($pulled, $cfg), $pulled);
        }
    }

    public function test_an_empty_prefix_never_protects_everything(): void
    {
        $this->assertFalse(DbPullCommand::isProtected('users', ['ignore' => [], 'ignore_prefixes' => ['']]));
        $this->assertFalse(DbPullCommand::isProtected('users', ['ignore' => []]));
    }
}
