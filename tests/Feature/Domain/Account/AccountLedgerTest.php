<?php

namespace Tests\Feature\Domain\Account;

use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Models\AccountTransaction;
use App\Domain\Account\Models\TradingAccount;
use App\Domain\Account\Services\AccountStatementBuilder;
use App\Domain\Account\Support\Money;
use App\Livewire\Account\AccountOverview;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** ACC-1 (docs/ACC-1_ACCOUNT_LEDGER.md): broker wallet entries → the account ledger → the capital journey. */
class AccountLedgerTest extends TestCase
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

    private function entry(string $utc, string $type, string $amount, string $reason, string $cur = 'INR'): array
    {
        return ['currency' => $cur, 'transaction_type' => $type, 'amount' => $amount, 'reason' => $reason, 'created_at' => $this->ms($utc)];
    }

    /** Sep: bring in 5,000 then 45,000; trade −11,650.5; Oct: no money moved, +1,000.25 then a withdrawal of 2,000. */
    private function payload(array $extra = []): array
    {
        return [
            'broker' => 'coindcx',
            'read_at' => $this->ms('2026-11-19 09:59:00'),
            'wallets' => [['currency' => 'INR', 'balance' => '37349.75', 'locked' => '0', 'available' => '37349.75', 'wallet_id' => 'w-inr']],
            'transactions' => array_merge([
                $this->entry('2026-08-31 03:05:00', 'credit', '5000', 'by_universal_wallet'),
                $this->entry('2026-09-29 07:38:00', 'credit', '45000.0', 'by_universal_wallet'),
                $this->entry('2026-09-30 10:00:00', 'debit', '11650.5', 'by_futures_order'),
                $this->entry('2026-10-02 10:00:00', 'credit', '1000.25', 'by_futures_order'),
                $this->entry('2026-10-31 19:00:00', 'debit', '2000', 'by_universal_wallet'),  // 1 Nov 00:30 IST
            ], $extra),
        ];
    }

    private function send(array $body, string $key = self::KEY)
    {
        return $this->postJson('/internal/sentinel/account/sync', $body, ['X-Sentinel-Key' => $key]);
    }

    public function test_the_sync_needs_the_sentinel_key(): void
    {
        $this->send($this->payload(), 'wrong')->assertUnauthorized();
        $this->assertSame(0, AccountTransaction::query()->count());
    }

    public function test_entries_are_stored_once_with_their_kind_and_sign(): void
    {
        $this->send($this->payload())->assertOk()->assertJson(['account' => ['accounts' => 1, 'received' => 5, 'added' => 5]]);
        $this->send($this->payload())->assertOk()->assertJson(['account' => ['added' => 0]]);

        $rows = AccountTransaction::query()->orderBy('occurred_at')->get();
        $this->assertSame([TransactionKind::Deposit, TransactionKind::Deposit, TransactionKind::Trading, TransactionKind::Trading,
            TransactionKind::Withdrawal], $rows->pluck('kind')->all());
        $this->assertSame(0, bccomp('-11650.5', $rows[2]->amount, 12));
        $this->assertSame(0, bccomp('-2000', $rows[4]->amount, 12));
        $account = TradingAccount::query()->sole();
        $this->assertSame(['coindcx', 'futures', 'INR', 'w-inr'], [$account->broker, $account->product, $account->currency, $account->external_id]);
    }

    public function test_two_equal_entries_in_the_same_millisecond_stay_two(): void
    {
        $twin = $this->entry('2026-10-05 10:00:00', 'debit', '10', 'by_futures_order');
        $this->send($this->payload([$twin, $twin]))->assertOk()->assertJson(['account' => ['added' => 7]]);
        $this->send($this->payload([$twin, $twin]))->assertJson(['account' => ['added' => 0]]);
        $this->send($this->payload([$twin, $twin, $twin]))->assertJson(['account' => ['added' => 1]]);
    }

    public function test_an_unknown_reason_is_kept_as_other_never_guessed(): void
    {
        $this->send($this->payload([$this->entry('2026-10-10 10:00:00', 'credit', '5', 'by_promo')]))->assertOk();
        $row = AccountTransaction::query()->where('broker_reason', 'by_promo')->sole();
        $this->assertSame(TransactionKind::Other, $row->kind);
    }

    public function test_the_statement_adds_up_month_by_month_and_checks_the_broker(): void
    {
        $this->send($this->payload())->assertOk();
        $id = TradingAccount::query()->value('id');
        $st = app(AccountStatementBuilder::class)->forAccount($this->user->id, $id, 'Asia/Kolkata');

        $s = $st->summary;
        $this->assertSame(0, bccomp('50000', $s->broughtIn, 12));
        $this->assertSame(0, bccomp('2000', $s->takenOut, 12));
        $this->assertSame(0, bccomp('-10650.25', $s->result, 12));
        $this->assertSame(0, bccomp('37349.75', $s->balance, 12));
        $this->assertSame('-21.30', $s->resultPct);  // −10,650.25 / 50,000, truncated (−21.3005)
        $this->assertTrue($st->check->matches);

        $this->assertSame(['2026-08', '2026-09', '2026-10', '2026-11'], array_map(fn ($m) => $m->month, $st->months));
        [$aug, $sep, $oct, $nov] = $st->months;
        $this->assertSame(0, bccomp('5000', $aug->closing, 12));
        $this->assertSame(0, bccomp('5000', $sep->opening, 12));
        $this->assertSame('-23.30', $sep->resultPct);  // −11,650.5 / (5,000 + 45,000)
        $this->assertSame(0, bccomp('39349.75', $oct->closing, 12));
        $this->assertSame(0, bccomp('2000', $nov->takenOut, 12));  // 1 Nov in IST, though 31 Oct in UTC
        $this->assertSame(0, $nov->entries);
        $this->assertCount(3, $st->flows);
    }

    public function test_a_balance_that_differs_from_the_broker_is_shown(): void
    {
        $body = $this->payload();
        $body['wallets'][0]['balance'] = '37000';
        $this->send($body)->assertOk();
        $st = app(AccountStatementBuilder::class)->forAccount($this->user->id, TradingAccount::query()->value('id'), 'Asia/Kolkata');
        $this->assertFalse($st->check->matches);
        $this->assertSame(0, bccomp('-349.75', $st->check->difference, 12));
    }

    public function test_another_users_account_is_not_readable(): void
    {
        $this->send($this->payload())->assertOk();
        $other = User::factory()->create();
        $this->assertNull(app(AccountStatementBuilder::class)->forAccount($other->id, TradingAccount::query()->value('id'), 'UTC'));
    }

    public function test_money_display_truncates_and_groups_rupees_in_lakhs(): void
    {
        $this->assertSame('₹23,768.56', Money::format('23768.56846', 'INR'));
        $this->assertSame('−₹32,231.43', Money::format('-32231.4316', 'INR'));
        $this->assertSame('₹12,34,567.00', Money::format('1234567', 'INR'));
        $this->assertSame('+9.86 USDT', Money::format('9.8658', 'USDT', true));
        $this->assertSame('₹0.00', Money::format('-0.001', 'INR', true));
    }

    public function test_the_page_shows_the_journey_in_descriptive_words(): void
    {
        $this->send($this->payload())->assertOk();
        $html = Livewire::actingAs($this->user)->test(AccountOverview::class)
            ->assertSee('Your capital')->assertSee('₹50,000.00')->assertSee('−₹10,650.25')->assertSee('₹37,349.75')
            ->assertSee('Matches')->assertSee('Nov 2026')->assertSee('Taken out')->html();

        foreach (['should', 'because', 'bad', 'good', 'aggressive', 'disciplined', 'mistake', 'tend', 'habit', 'reckless', 'careless'] as $word) {
            $this->assertDoesNotMatchRegularExpression('/\b'.$word.'\b/i', strip_tags($html), "forbidden word: {$word}");
        }
    }

    public function test_the_page_is_behind_login_and_says_when_there_is_no_account(): void
    {
        $this->get('/admin/account')->assertRedirect('/login');
        $this->actingAs($this->user)->get('/admin/account')->assertOk()->assertSee('No trading account yet');
    }
}
