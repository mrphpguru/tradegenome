<?php

namespace Tests\Feature\Console;

use App\Domain\MarketData\Time\ContextMode;
use App\Domain\MarketData\Time\MarketContextBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SnapshotCommentaryCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_scheduled_snapshot_declares_the_live_context(): void
    {
        $this->artisan('market:snapshot-commentary', ['--instrument' => 'NOSUCH'])
            ->expectsOutputToContain('no baseline/capture yet')
            ->assertSuccessful();

        $this->assertSame(ContextMode::Live, app(MarketContextBinding::class)->current()->mode);
    }
}
