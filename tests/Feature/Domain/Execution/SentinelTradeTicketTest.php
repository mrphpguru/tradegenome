<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\Executions\PendingFeesForm;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Sentinel trade ticket (33_JOURNAL_TRADE_REVIEW.md §8): shared-secret, one journal account, open / exit fills
 * through the journal service, fees pending until the actual fee is entered.
 */
class SentinelTradeTicketTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';
    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-21 10:00:00');
        CarbonImmutable::setTestNow('2026-10-21 10:00:00');
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $s = Strategy::create(['user_id' => $this->user->id, 'name' => 'CoinDCX Natural Gas — Discretionary']);
        $this->version = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $this->user->id]);
    }

    private function h(string $key = self::KEY): array
    {
        return ['X-Sentinel-Key' => $key, 'Accept' => 'application/json'];
    }

    private function openTrade(array $over = []): int
    {
        return $this->postJson('/internal/sentinel/trades', array_merge(['strategy_version_id' => $this->version->id, 'symbol' => 'NATGASUSDT',
            'side' => 'long', 'quantity' => '2', 'price' => '3.214', 'executed_at' => '2026-10-21T09:14:00Z', 'stop' => '3.208',
            'environment' => 'live'], $over), $this->h())->assertCreated()->json('trade.id');
    }

    public function test_requests_without_the_key_or_with_the_ticket_off_are_refused(): void
    {
        $this->getJson('/internal/sentinel/strategies', $this->h('wrong'))->assertUnauthorized();
        config(['sentinel.journal.key' => '']);
        $this->getJson('/internal/sentinel/strategies', $this->h(''))->assertUnauthorized();
        $this->assertSame(0, StrategyExecution::count());
    }

    public function test_a_note_is_added_to_the_journal_entry_and_keeps_its_other_fields(): void
    {
        $id = $this->openTrade();
        $this->postJson("/internal/sentinel/trades/{$id}/note", ['text' => 'SL hit, entered late'], $this->h())->assertOk();
        $e = StrategyExecution::findOrFail($id);
        $e->journalEntry->update(['lessons' => 'Wait for the limit', 'confidence_rating' => 3]);
        $this->postJson("/internal/sentinel/trades/{$id}/note", ['text' => 'Second note'], $this->h())->assertOk();
        $entry = $e->fresh()->journalEntry;
        $this->assertSame("SL hit, entered late\nSecond note", $entry->execution_notes);
        $this->assertSame('Wait for the limit', $entry->lessons);
        $this->assertSame(3, $entry->confidence_rating);
        $this->postJson("/internal/sentinel/trades/{$id}/note", ['text' => 'x'], $this->h('wrong'))->assertUnauthorized();
        $other = User::factory()->create();
        config(['sentinel.journal.user_id' => $other->id]);
        $this->postJson("/internal/sentinel/trades/{$id}/note", ['text' => 'x'], $this->h())->assertNotFound();
    }

    public function test_lists_only_the_journal_accounts_active_strategies(): void
    {
        $other = Strategy::create(['user_id' => User::factory()->create()->id, 'name' => 'Not mine']);
        StrategyVersion::create(['strategy_id' => $other->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        $this->getJson('/internal/sentinel/strategies', $this->h())->assertOk()
            ->assertExactJson(['strategies' => [['version_id' => $this->version->id, 'name' => 'CoinDCX Natural Gas — Discretionary', 'version' => 1]]]);
    }

    public function test_open_partial_exit_and_close_with_fees_pending_then_entered(): void
    {
        $id = $this->openTrade();
        $e = StrategyExecution::findOrFail($id);
        $this->assertSame([ExecutionStatus::Open, 'USDT', 'utc', 'at_entry'], [$e->status, $e->currency, $e->time_basis, $e->plan_recorded]);
        $this->assertTrue($e->legs()->first()->fees_pending);
        $this->getJson('/internal/sentinel/trades/open?symbol=NATGAS-USDT', $this->h())->assertOk()
            ->assertJsonPath('trades.0.id', $id)->assertJsonPath('trades.0.open_quantity', '2.00000000');

        $this->postJson("/internal/sentinel/trades/{$id}/fills", ['quantity' => '1', 'price' => '3.220', 'executed_at' => '2026-10-21T09:25:00Z',
            'fee' => '0.0004', 'kind' => 'exit'], $this->h())->assertOk()->assertJsonPath('trade.status', 'open');
        $this->postJson("/internal/sentinel/trades/{$id}/fills", ['quantity' => '2', 'price' => '3.226', 'executed_at' => '2026-10-21T09:50:00Z',
            'kind' => 'exit'], $this->h())->assertStatus(422)->assertJsonPath('message', 'Only 1.00000000 is open.');
        $this->postJson("/internal/sentinel/trades/{$id}/fills", ['quantity' => '1', 'price' => '3.226', 'executed_at' => '2026-10-21T09:50:00Z',
            'kind' => 'target'], $this->h())->assertOk()->assertJsonPath('trade.status', 'closed');

        $e->refresh();
        $this->assertSame(['entry', 'partial_exit', 'target'], $e->legs->map(fn ($l) => $l->kind->value)->all());
        $this->assertSame([true, false, true], $e->legs->map(fn ($l) => $l->fees_pending)->all());
        $this->assertSame('0.01760000', (string) $e->realized_pnl);  // 0.006 + 0.012 - 0.0004 (two fees still pending)

        $this->actingAs($this->user);
        $this->get(route('executions.show', $e))->assertOk()->assertSee('Fees pending · 2 fills')->assertSee('before fees');
        foreach ($e->legs->where('fees_pending', true) as $leg) {
            Livewire::test(PendingFeesForm::class, ['execution' => $e])->set("fees.{$leg->id}", '0.0004')->call('save', $leg->id)->assertHasNoErrors();
        }
        $e->refresh();
        $this->assertSame('0.01680000', (string) $e->realized_pnl);
        $this->assertFalse($e->legs->contains('fees_pending', true));
    }

    public function test_refuses_another_users_trade_strategy_and_a_future_time(): void
    {
        $other = User::factory()->create();
        $s = Strategy::create(['user_id' => $other->id, 'name' => 'x']);
        $v = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        $this->postJson('/internal/sentinel/trades', ['strategy_version_id' => $v->id, 'symbol' => 'NATGASUSDT', 'side' => 'long', 'quantity' => '1',
            'price' => '3', 'executed_at' => '2026-10-21T09:00:00Z', 'environment' => 'live'], $this->h())->assertStatus(422);
        $this->postJson('/internal/sentinel/trades', ['strategy_version_id' => $this->version->id, 'symbol' => 'NATGASUSDT', 'side' => 'long',
            'quantity' => '1', 'price' => '3', 'executed_at' => '2026-10-21T11:00:00Z', 'environment' => 'live'], $this->h())->assertStatus(422);
        $this->assertSame(0, StrategyExecution::count());
    }
}
