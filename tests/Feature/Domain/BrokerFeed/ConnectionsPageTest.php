<?php

namespace Tests\Feature\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Credentials\BrokerCredential;
use App\Domain\BrokerFeed\Credentials\BrokerCredentialChange;
use App\Livewire\Connections\ConnectionsPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** Broker connections (docs/api-work/19_BROKER_CONNECTIONS.md): write-only keys, password, history, local-only read. */
final class ConnectionsPageTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';

    private User $user;

    private string $logs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['password' => Hash::make('secret-pw')]);
        $this->logs = sys_get_temp_dir().'/conn-'.uniqid();
        mkdir($this->logs);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $this->user->id, 'sentinel.logs_root' => $this->logs]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->logs.'/*') ?: []);
        rmdir($this->logs);
        parent::tearDown();
    }

    public function test_the_page_lists_every_key_with_its_status_and_the_ip(): void
    {
        file_put_contents($this->logs.'/keys_health.json', json_encode(['ip' => '49.37.3.187', 'checked_at' => '2026-11-30T12:00:00+00:00',
            'keys' => ['read' => ['ok' => false, 'why' => 'HTTP 401 Invalid credentials', 'since' => '2026-11-28T18:53:00+00:00'],
                'trade' => ['ok' => true, 'why' => null, 'since' => null]]]));
        $this->actingAs($this->user)->get('/admin/connections')->assertOk()->assertSee('Connections');
        Livewire::actingAs($this->user)->test(ConnectionsPage::class)
            ->assertSee('CoinDCX · read key')->assertSee('🔴 refused since 29 Nov 00:23 IST')->assertSee('HTTP 401 Invalid credentials')
            ->assertSee('🟢 works')->assertSee('49.37.3.187')->assertSee('Angel One SmartAPI')->assertSee('moves in phase 2');
    }

    public function test_a_key_is_saved_only_with_the_password_encrypted_and_never_shown_again(): void
    {
        $page = Livewire::actingAs($this->user)->test(ConnectionsPage::class)->call('edit', 'coindcx_read')
            ->set('values.key', 'AKEY-1234567890-wxyz')->set('values.secret', 'TOPSECRET-abcdef')
            ->set('password', 'wrong')->call('save')->assertHasErrors('password');
        $this->assertSame(0, BrokerCredential::query()->count());

        $page->set('values.key', 'AKEY-1234567890-wxyz')->set('values.secret', 'TOPSECRET-abcdef')
            ->set('password', 'secret-pw')->call('save')->assertHasNoErrors()
            ->assertSee('saved (····wxyz)')->assertSet('values', [])->assertSet('password', '')
            ->assertDontSee('TOPSECRET')->assertDontSee('AKEY-1234567890');
        $raw = (string) DB::table('broker_credentials')->value('fields');
        $this->assertStringNotContainsString('TOPSECRET', $raw, 'encrypted at rest');
        $this->assertSame(['key' => 'AKEY-1234567890-wxyz', 'secret' => 'TOPSECRET-abcdef'], BrokerCredential::query()->first()->fields);
        $c = BrokerCredentialChange::query()->first();
        $this->assertSame([null, 'wxyz', 'coindcx_read'], [$c->old_last4, $c->new_last4, $c->slot]);
        $this->assertStringNotContainsString('TOPSECRET', json_encode(BrokerCredentialChange::query()->get()->toArray()));
    }

    public function test_a_key_not_kept_here_yet_and_a_bad_paste_are_refused(): void
    {
        Livewire::actingAs($this->user)->test(ConnectionsPage::class)->call('edit', 'smartapi')->assertSet('editing', null);
        Livewire::actingAs($this->user)->test(ConnectionsPage::class)->call('edit', 'coindcx_trade')
            ->set('values.key', 'has space')->set('values.secret', 'x')->set('password', 'secret-pw')->call('save')
            ->assertHasErrors('values');
        $this->assertSame(0, BrokerCredential::query()->count());
    }

    public function test_sentinel_reads_a_key_only_from_this_machine_with_its_key(): void
    {
        BrokerCredential::query()->create(['slot' => 'coindcx_trade', 'fields' => ['key' => 'K1', 'secret' => 'S1'], 'key_last4' => 'K1']);
        $local = ['REMOTE_ADDR' => '127.0.0.1'];
        $this->withServerVariables($local)->getJson('/internal/sentinel/credentials/coindcx_trade')->assertStatus(401);
        $this->withServerVariables($local)->getJson('/internal/sentinel/credentials/coindcx_trade', ['X-Sentinel-Key' => self::KEY])
            ->assertOk()->assertExactJson(['slot' => 'coindcx_trade', 'fields' => ['key' => 'K1', 'secret' => 'S1']]);
        $this->withServerVariables(['REMOTE_ADDR' => '100.80.66.127'])
            ->getJson('/internal/sentinel/credentials/coindcx_trade', ['X-Sentinel-Key' => self::KEY])->assertNotFound();
        $this->withServerVariables($local)->getJson('/internal/sentinel/credentials/coindcx_read', ['X-Sentinel-Key' => self::KEY])->assertNotFound();
        $this->withServerVariables($local)->getJson('/internal/sentinel/credentials/smartapi', ['X-Sentinel-Key' => self::KEY])->assertNotFound();
    }
}
