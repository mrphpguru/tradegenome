<?php

namespace Tests\Feature\Domain\Account;

use App\Livewire\Account\AccountOverview;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** ACC-1 extras (mockup 94): one INR total, open positions from Sentinel, and the CSV export. */
class AccountExtrasTest extends TestCase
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
        $ms = fn (string $utc) => (int) CarbonImmutable::parse($utc, 'UTC')->getTimestampMs();
        $this->postJson('/internal/sentinel/account/sync', [
            'broker' => 'coindcx',
            'read_at' => $ms('2026-11-19 09:59:00'),
            'wallets' => [
                ['currency' => 'INR', 'balance' => '1000', 'locked' => '0', 'available' => '1000', 'wallet_id' => 'w-inr'],
                ['currency' => 'USDT', 'balance' => '10', 'locked' => '0', 'available' => '10', 'wallet_id' => 'w-usdt'],
            ],
            'transactions' => [
                ['currency' => 'INR', 'transaction_type' => 'credit', 'amount' => '1000', 'reason' => 'by_universal_wallet', 'created_at' => $ms('2026-11-01 04:30:00')],
                ['currency' => 'USDT', 'transaction_type' => 'credit', 'amount' => '10', 'reason' => 'by_universal_wallet', 'created_at' => $ms('2026-11-02 04:30:00')],
            ],
        ], ['X-Sentinel-Key' => self::KEY])->assertOk();
    }

    private function portfolio(array $body): void
    {
        Http::fake(['*/api/portfolio' => Http::response($body)]);
    }

    public function test_every_account_is_added_up_in_inr_at_coindcx_rate_with_open_positions(): void
    {
        $this->portfolio(['enabled' => true, 'rate' => '90.5', 'checked_ms' => 1763546400000, 'total_inr' => '-452.50',
            'positions' => [['market' => 'Gold', 'margin' => 'USDT', 'side' => 'long', 'qty' => '0.02', 'entry' => '4100',
                'pnl_inr' => '-452.50', 'pnl_usdt' => '-5', 'at_sl_usdt' => '-10']]]);

        Livewire::actingAs($this->user)->test(AccountOverview::class)
            ->assertSee('Everything, in INR')->assertSee('₹1,905.00')   // 1,000 + 10 × 90.5
            ->assertSee('Open now · 1 position')->assertSee('Gold')->assertSee('−₹452.50')->assertSee('-0.50R')
            ->assertSee('Open trades are not in the total until they close');
    }

    public function test_sentinel_down_shows_inr_only_and_says_so(): void
    {
        Http::fake(['*/api/portfolio' => Http::response('', 500)]);

        Livewire::actingAs($this->user)->test(AccountOverview::class)
            ->assertSee('₹1,000.00')->assertSee('Not in the total (no price to convert): USDT')
            ->assertSee('Sentinel is not answering, so open positions are not shown');
    }

    public function test_the_export_is_every_ledger_line_of_this_user_only(): void
    {
        $this->portfolio(['enabled' => false, 'reason' => 'no key']);
        $other = User::factory()->create();

        $res = Livewire::actingAs($this->user)->test(AccountOverview::class)->call('exportCsv');
        $res->assertFileDownloaded('tradegenome-account-2026-11-19.csv');
        $csv = base64_decode($res->effects['download']['content']);
        $lines = array_values(array_filter(explode("\n", $csv)));
        $this->assertSame('account,currency,time,type,kind,market,amount,fee,note,reference', $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('2026-11-01 10:00:00', $csv);   // IST

        $mine = Livewire::actingAs($other)->test(AccountOverview::class)->call('exportCsv');
        $this->assertCount(1, array_filter(explode("\n", base64_decode($mine->effects['download']['content']))));
    }
}
