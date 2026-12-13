<?php

namespace Tests\Feature\PublicLab;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LabSessionWatchTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->publishLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownLab();
        parent::tearDown();
    }

    public function test_a_finished_session_replays_a_day_late_and_today_never_shows(): void
    {
        $day = now('Asia/Kolkata')->subDays(2)->toDateString();
        $today = now('Asia/Kolkata')->toDateString();
        $this->get('/lab/gold/asiafvg/session')->assertOk()->assertSee('session replay')->assertSee('No setup: price did not sweep the box.')
            ->assertSee(route('publiclab.session.data', ['market' => 'gold', 'id' => 'asiafvg', 'date' => $day]), false)->assertSee('Not investment advice');
        $this->get("/lab/gold/asiafvg/session/{$today}")->assertNotFound();
        $this->get("/lab/session-data/gold/asiafvg/{$today}")->assertNotFound();

        $json = $this->get("/lab/session-data/gold/asiafvg/{$day}")->assertOk()->json();
        $this->assertSame('replay', $json['kind']);
        $this->assertCount(2, $json['bars']);
        $this->assertSame('Box complete', $json['story']['steps'][1]['step']);
        $this->assertSame('Session ends', end($json['story']['steps'])['step']);
        $this->get('/lab/gold/asiafvg')->assertSee('Replay the last session');
    }

    public function test_indian_markets_have_no_session_watch(): void
    {
        $day = now('Asia/Kolkata')->subDays(2)->toDateString();
        $this->get('/lab/nifty/orb/session')->assertNotFound();
        $this->get("/lab/session-data/nifty/orb/{$day}")->assertNotFound();
        $this->get('/lab/nifty/orb')->assertDontSee('Replay the last session');
    }
}
