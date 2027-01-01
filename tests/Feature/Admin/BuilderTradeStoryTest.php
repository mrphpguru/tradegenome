<?php

namespace Tests\Feature\Admin;

use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\Admin\BuilderTradeStory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 24 Dec 2026: a tested trade's Story is made by Sentinel's builder job (never a chart viewer) and says so meanwhile. */
class BuilderTradeStoryTest extends TestCase
{
    use RefreshDatabase;

    private function version(User $u): StrategyVersion
    {
        $s = Strategy::create(['user_id' => $u->id, 'name' => 'MACD flip']);

        return StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
            'ir' => ['name' => 'MACD flip', 'key' => 'k']]);
    }

    public function test_it_asks_the_builder_job_says_it_is_making_the_story_then_draws_it(): void
    {
        $u = User::factory()->create(['is_super_admin' => true]);
        $v = $this->version($u);
        $jobs = new class extends BuilderJobs
        {
            public array $asked = [];

            public bool $done = false;

            public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
            {
                $this->asked[] = [$version, $confMs, $market];

                return ['job' => 'j1'];
            }

            public function result(string $id): ?array
            {
                return $this->done ? ['ok' => true, 'story' => ['steps' => []], 'bars' => [[1, 1, 1, 1, 1]], 'tf_ms' => 900000] : null;
            }
        };
        $this->app->instance(BuilderJobs::class, $jobs);
        $c = Livewire::actingAs($u)->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 1770885000000])
            ->set('market', 'xau')->call('tick')
            ->assertSee('MACD flip')->assertSee("Making this trade's story");
        $this->assertSame([[$v->id, 1770885000000, 'xau']], $jobs->asked);
        $jobs->done = true;
        $c->call('tick')->assertSet('state', 'shown')->assertDispatched('builder-preview');
    }

    public function test_a_story_made_before_opens_at_once_and_a_failure_is_said_in_words(): void
    {
        $u = User::factory()->create(['is_super_admin' => true]);
        $v = $this->version($u);
        $this->app->instance(BuilderJobs::class, new class extends BuilderJobs
        {
            public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
            {
                return $confMs === 1 ? ['story' => ['ok' => true, 'story' => ['steps' => []], 'bars' => [], 'tf_ms' => 1]] : null;
            }
        });
        Livewire::actingAs($u)->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 1])->call('tick')->assertSet('state', 'shown');
        Livewire::actingAs($u)->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 2])->call('tick')
            ->assertSet('state', 'failed')->assertSet('note', 'Sentinel can\'t be reached right now. Try again in a minute.')->assertDispatched('builder-preview');
    }

    public function test_an_mcx_story_names_its_contract_and_its_place_among_the_tests_trades(): void
    {
        $u = User::factory()->create(['is_super_admin' => true]);
        $v = $this->version($u);
        $t = fn (int $i) => ['entry_ms' => 1770886800000 + $i * 86400000, 'conf_ms' => 1770885000000 + $i * 86400000, 'side' => 'sell', 'net_inr' => -412.0];
        $run = StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'mcx_crude', 'period' => 'all', 'kind' => 'official',
            'status' => TestRunStatus::Done, 'result' => ['trade_list' => [$t(0), $t(1), $t(2)]], 'requested_by' => $u->id]);
        $this->app->instance(BuilderJobs::class, new class extends BuilderJobs
        {
            public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
            {
                return ['story' => ['ok' => true, 'story' => ['steps' => []], 'bars' => [], 'tf_ms' => 900000, 'contract' => 'CRUDEOIL Oct future']];
            }
        });
        Livewire::actingAs($u)->withQueryParams(['market' => 'mcx_crude', 'run' => $run->id])
            ->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 1770885000000 + 86400000])->call('tick')
            ->assertSee('2 of 3')->assertSee('−₹412')->assertSee('aria-label="Trade 1"', false)->assertSee('aria-label="Trade 3"', false)->assertSee('MACD flip')->assertSee('/admin/system/strategy-builder', false)->assertDontSee('href="'.url()->previous().'"', false)
            ->assertSee('CRUDEOIL Oct future')
            ->assertSee('/system/strategy-builder/story/'.$v->id.'/'.(1770885000000 + 2 * 86400000).'?market=mcx_crude&amp;run='.$run->id, false);
    }

    /** Owner 30 Dec 2026 ("I am seeing each trade why it fails"): the result first, and the charges when they weighed on it. */
    public function test_the_first_line_says_how_the_trade_ended_and_what_the_charges_did(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2028-01-10'));  // split-guard-1: both trades on learning days, whatever today is
        $u = User::factory()->create(['is_super_admin' => true]);
        $v = $this->version($u);
        $run = StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'period' => 'all', 'kind' => 'official', 'status' => TestRunStatus::Done, 'requested_by' => $u->id,
            'result' => ['trade_list' => [
                ['entry_ms' => 1792759800000, 'conf_ms' => 1792759800000, 'side' => 'short', 'entry' => '4037.4100', 'stop' => '4040.6800', 'exit' => '4040.6800', 'exit_kind' => 'stop', 'net_pts' => '-4.1586', 'r' => -1.2717],
                ['entry_ms' => 1794930600000, 'conf_ms' => 1794930600000, 'side' => 'short', 'entry' => '3882.4300', 'stop' => '3895.4900', 'exit' => '3843.2500', 'exit_kind' => 'target', 'net_pts' => '38.3298', 'r' => 2.9349]]]]);
        $this->app->instance(BuilderJobs::class, new class extends BuilderJobs
        {
            public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
            {
                return ['story' => ['ok' => true, 'story' => ['steps' => []], 'bars' => [], 'tf_ms' => 300000]];
            }
        });
        $open = fn (int $conf) => Livewire::actingAs($u)->withQueryParams(['market' => 'xau', 'run' => $run->id])->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => $conf]);
        $open(1792759800000)->assertSee('Short, SL hit')->assertSee('−1.27R')->assertSee('1 of 2')->assertSee('Charges took 0.27R: the SL was only 3.27 points from the entry');
        $open(1794930600000)->assertSee('Short, TP hit')->assertSee('+2.93R')->assertDontSee('Charges took');
    }
}
