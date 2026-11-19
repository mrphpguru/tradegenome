<?php

namespace Tests\Feature\Domain\Account;

use App\Domain\Account\DTOs\ManualEntryData;
use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Models\AccountTradeEntry;
use App\Domain\Account\Models\AccountTransaction;
use App\Domain\Account\Models\TradingAccount;
use App\Domain\Account\Services\AccountJourneyAssembler;
use App\Domain\Account\Services\AccountStatementBuilder;
use App\Domain\Account\Services\ManualAccountService;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\Account\AccountOverview;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/** ACC-1 §6: the P&L / fee / funding split, the balance curve, accounts kept by hand, and the trades behind the money. */
class AccountJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-19 10:00:00');
        CarbonImmutable::setTestNow('2026-11-19 10:00:00');
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $this->user->id]);
    }

    private function ms(string $utc): int
    {
        return (int) CarbonImmutable::parse($utc, 'UTC')->getTimestampMs();
    }

    private function fill(string $id, string $utc, string $stage, string $amount, string $fee, string $pair = 'B-XAU_USDT'): array
    {
        return ['fill_id' => $id, 'margin_currency_short_name' => 'INR', 'pair' => $pair, 'stage' => $stage, 'amount' => $amount,
            'fee_amount' => $fee, 'position_id' => 'p-'.$pair, 'created_at' => $this->ms($utc)];
    }

    /** Bring in 10,000 on 1 Nov; trading on 10 Nov −612.5 = fills (−400 −150 +20 funding) − fees (50 + 32.5). */
    private function payload(): array
    {
        $e = fn (string $utc, string $type, string $amount, string $reason) => ['currency' => 'INR', 'transaction_type' => $type,
            'amount' => $amount, 'reason' => $reason, 'created_at' => $this->ms($utc)];

        return [
            'broker' => 'coindcx',
            'read_at' => $this->ms('2026-11-19 09:00:00'),
            'wallets' => [['currency' => 'INR', 'balance' => '9387.5']],
            'transactions' => [
                $e('2026-11-01 04:00:00', 'credit', '10000', 'by_universal_wallet'),
                $e('2026-11-10 05:00:00', 'debit', '450', 'by_futures_order'),
                $e('2026-11-10 06:00:00', 'debit', '182.5', 'by_futures_order'),
                $e('2026-11-10 08:00:00', 'credit', '20', 'by_futures_order'),
            ],
            'trade_entries' => [
                $this->fill('f1', '2026-11-10 05:00:00', 'tpsl_exit', '-400', '50'),
                $this->fill('f2', '2026-11-10 06:00:00', 'liquidate', '-150', '32.5', 'B-NATGAS_USDT'),
                $this->fill('f3', '2026-11-10 08:00:00', 'funding', '20', '0'),
            ],
        ];
    }

    private function statement(?int $id = null)
    {
        return app(AccountStatementBuilder::class)->forAccount($this->user->id, $id ?? TradingAccount::query()->value('id'), 'Asia/Kolkata');
    }

    public function test_the_broker_breakdown_is_stored_once_and_splits_the_trading_result(): void
    {
        $this->postJson('/internal/sentinel/account/sync', $this->payload(), ['X-Sentinel-Key' => self::KEY])
            ->assertOk()->assertJson(['account' => ['added' => 4, 'trade_entries_added' => 3]]);
        $this->postJson('/internal/sentinel/account/sync', $this->payload(), ['X-Sentinel-Key' => self::KEY])
            ->assertJson(['account' => ['added' => 0, 'trade_entries_added' => 0]]);
        $this->assertSame(3, AccountTradeEntry::query()->count());

        $st = $this->statement();
        $sp = $st->split;
        $this->assertSame(0, bccomp('-550', $sp->pnl, 12));
        $this->assertSame(0, bccomp('-82.5', $sp->fees, 12));
        $this->assertSame(0, bccomp('20', $sp->funding, 12));
        $this->assertSame(0, bccomp('0', $sp->unsplit, 12));
        $this->assertSame([2, 1], [$sp->fills, $sp->liquidations]);
        $this->assertTrue($st->check->matches);

        $this->assertSame(['XAU', 'NATGAS'], array_map(fn ($m) => $m->market, $st->markets));  // XAU −430 before NATGAS −182.5
        $this->assertSame(0, bccomp('-430', $st->markets[0]->net, 12));
        $nov = $st->months[array_key_last($st->months)];
        $this->assertSame(0, bccomp('-82.5', $nov->split->fees, 12));
    }

    public function test_the_curve_has_a_point_per_day_with_balance_and_money_brought_in(): void
    {
        $this->postJson('/internal/sentinel/account/sync', $this->payload(), ['X-Sentinel-Key' => self::KEY])->assertOk();
        $curve = collect($this->statement()->curve)->keyBy('date');
        $this->assertCount(19, $curve);  // 1 – 19 Nov
        $this->assertSame(0, bccomp('10000', $curve['2026-11-09']->balance, 12));
        $this->assertSame(0, bccomp('9387.5', $curve['2026-11-10']->balance, 12));
        $this->assertSame(0, bccomp('10000', $curve['2026-11-19']->broughtIn, 12));
    }

    public function test_an_account_kept_by_hand_takes_entries_and_a_broker_account_does_not(): void
    {
        $svc = app(ManualAccountService::class);
        $a = $svc->openAccount($this->user->id, 'Trading cash', 'INR');
        $at = CarbonImmutable::parse('2026-11-02 10:00', 'Asia/Kolkata');
        $svc->addEntry(new ManualEntryData($this->user->id, $a->id, TransactionKind::Deposit, $at, '-5000'));      // sign from the kind
        $svc->addEntry(new ManualEntryData($this->user->id, $a->id, TransactionKind::Withdrawal, $at, '1000'));
        $svc->addEntry(new ManualEntryData($this->user->id, $a->id, TransactionKind::Trading, $at, '-250.5', 'Kotak options'));

        $st = $this->statement($a->id);
        $this->assertTrue($st->manual);
        $this->assertNull($st->check);
        $this->assertSame(0, bccomp('3749.5', $st->summary->balance, 12));
        $this->assertCount(3, $st->flows);

        try {
            $svc->openAccount($this->user->id, 'trading  CASH', 'INR');
            $this->fail('a second account with the same name');
        } catch (InvalidArgumentException) {
        }

        $this->postJson('/internal/sentinel/account/sync', $this->payload(), ['X-Sentinel-Key' => self::KEY])->assertOk();
        $broker = TradingAccount::query()->where('broker', 'coindcx')->value('id');
        $this->expectException(InvalidArgumentException::class);
        $svc->addEntry(new ManualEntryData($this->user->id, $broker, TransactionKind::Deposit, $at, '100'));
    }

    public function test_delete_takes_a_second_tap_and_never_touches_a_broker_entry(): void
    {
        $this->postJson('/internal/sentinel/account/sync', $this->payload(), ['X-Sentinel-Key' => self::KEY])->assertOk();
        $svc = app(ManualAccountService::class);
        $a = $svc->openAccount($this->user->id, 'Cash', 'INR');
        $t = $svc->addEntry(new ManualEntryData($this->user->id, $a->id, TransactionKind::Deposit, CarbonImmutable::now(), '500'));

        $c = Livewire::actingAs($this->user)->test(AccountOverview::class)->call('show', $a->id)
            ->call('deleteEntry', $t->id)->assertSee('Tap again to delete');
        $this->assertNotNull(AccountTransaction::query()->find($t->id));
        $c->call('deleteEntry', $t->id)->assertSee('Entry deleted.');
        $this->assertNull(AccountTransaction::query()->find($t->id));

        $brokerRow = AccountTransaction::query()->where('source', 'broker')->first();
        $this->expectException(InvalidArgumentException::class);
        $svc->deleteEntry($this->user->id, $brokerRow->id);
    }

    public function test_the_page_adds_an_account_and_an_entry(): void
    {
        Livewire::actingAs($this->user)->test(AccountOverview::class)
            ->set('addingAccount', true)->set('newAccountName', 'Bank set-aside')->call('openAccount')
            ->assertHasNoErrors()->assertSee('Bank set-aside')
            ->set('entryKind', 'deposit')->set('entryAt', '2026-11-03T09:30')->set('entryAmount', '₹12,000')->call('addEntry')
            ->assertHasNoErrors()->assertSee('₹12,000.00')->assertSee('Entry saved.');
        $this->assertSame(0, bccomp('12000', (string) AccountTransaction::query()->value('amount'), 12));
    }

    public function test_the_trades_behind_the_money_come_from_the_journal_by_setup(): void
    {
        $s = Strategy::create(['user_id' => $this->user->id, 'name' => 'CoinDCX Gold — Discretionary']);
        $v = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        foreach ([['t1', 20, 'INR', 'ema5'], ['t2', -10, 'INR', 'ema5'], ['t3', 5, 'USDT', 'ema5'], ['t4', -5, 'INR', null]] as [$id, $move, $w, $setup]) {
            $this->postJson('/internal/sentinel/trades/sync', array_filter(['key' => "dcx:B-XAU_USDT:{$id}", 'strategy_version_id' => $v->id,
                'symbol' => 'XAUUSDT', 'side' => 'long', 'stop' => '4090', 'wallet' => $w, 'setup' => $setup, 'fills' => [
                    ['order_id' => "{$id}a", 'kind' => 'entry', 'quantity' => '1', 'price' => '4100', 'fee' => '0', 'executed_at' => '2026-11-08T05:00:00Z'],
                    ['order_id' => "{$id}b", 'kind' => 'exit', 'quantity' => '1', 'price' => (string) (4100 + $move), 'fee' => '0', 'executed_at' => '2026-11-08T06:00:00Z'],
                ]]), ['X-Sentinel-Key' => self::KEY, 'Accept' => 'application/json'])->assertOk();
        }
        $this->postJson('/internal/sentinel/account/sync', $this->payload(), ['X-Sentinel-Key' => self::KEY])->assertOk();

        $st = $this->statement();
        $j = app(AccountJourneyAssembler::class)->forStatement($this->user->id, $st, 'coindcx', 'Asia/Kolkata');
        $this->assertSame([3, 1, 2], [$j->months['2026-11']->trades, $j->months['2026-11']->wins, $j->months['2026-11']->losses]);  // INR wallet only
        $setups = collect($j->setups)->keyBy('label');
        $this->assertSame([2, 1, 1, '50.0'], [$setups['EMA5']->trades, $setups['EMA5']->wins, $setups['EMA5']->losses, $setups['EMA5']->winRatePct]);
        $this->assertSame([3, 1], [$j->totalTrades, $j->untagged]);

        $html = Livewire::actingAs($this->user)->test(AccountOverview::class)
            ->assertSee('What trading did')->assertSee('By market')->assertSee('By setup')->assertSee('EMA5')
            ->assertSee('Balance, day by day')->assertSee('1 liquidation')->html();
        foreach (['should', 'because', 'bad', 'good', 'aggressive', 'disciplined', 'mistake', 'tend', 'habit', 'reckless', 'careless', 'poor', 'better', 'worse'] as $word) {
            $this->assertDoesNotMatchRegularExpression('/\b'.$word.'\b/i', strip_tags($html), "forbidden word: {$word}");
        }
    }
}
