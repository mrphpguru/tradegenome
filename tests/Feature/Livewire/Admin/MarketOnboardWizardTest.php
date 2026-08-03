<?php

namespace Tests\Feature\Livewire\Admin;

use App\Livewire\Admin\MarketDataControlCenter;
use App\Livewire\Admin\MarketOnboardWizard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class MarketOnboardWizardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('instrument_master')->insert([
            'source' => 'smartapi',
            'exchange' => 'NSE',
            'instrument_token' => '9001',
            'symbol' => 'INFY-EQ',
            'name' => 'INFY',
            'instrument_type' => 'EQ',
            'expiry_date' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_wizard_searches_and_onboards_infy_cash(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->set('onboardQuery', 'INFY')
            ->assertSet('suggestions', fn ($s) => count($s) >= 1)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', [
                'cash' => true,
                'index' => false,
                'continuous' => false,
                'futures_current_month' => false,
                'future_expiries' => [],
                'options_current_month' => false,
                'option_expiries' => [],
                'strike_mode' => 'atm_band',
                'strike_count' => 10,
                'spot_history_mode' => 'forward',
                'backfill_years' => 5,
            ])
            ->assertSet('onboardProposal', fn ($p) => is_array($p) && isset($p['summary']))
            ->assertSee('Save & start collecting')
            ->call('confirmOnboard', [
                'cash' => true,
                'index' => false,
                'continuous' => false,
                'futures_current_month' => false,
                'future_expiries' => [],
                'options_current_month' => false,
                'option_expiries' => [],
                'strike_mode' => 'atm_band',
                'strike_count' => 10,
                'spot_history_mode' => 'forward',
                'backfill_years' => 5,
            ])
            ->assertHasNoErrors();

        $this->assertDatabaseHas('products', ['code' => 'INFY_CASH']);
        $this->assertDatabaseHas('collection_policies', ['fact_type' => 'bars', 'is_active' => 1]);
    }

    public function test_page_shows_onboard_copy_not_slice_a_readonly(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketDataControlCenter::class)
            ->assertSee('Market Data')
            ->assertSee('Currently collecting')
            ->assertDontSee('Slice A · Read-only');
    }

    /** The wizard must speak the admin theme (slate + primary), not its own inverted palette. */
    public function test_it_uses_the_admin_theme_not_a_local_palette(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->set('onboardQuery', 'INFY')
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', ['cash' => true])
            ->assertSee('Save & start collecting')
            ->assertSee('bg-primary-600')
            ->assertDontSee('bg-gray-900')
            ->assertDontSee('bg-emerald-700');
    }

    public function test_selecting_resolves_the_venue_the_employee_clicked(): void
    {
        $this->seedInstrument(['exchange' => 'BSE', 'instrument_token' => '9002', 'symbol' => 'INFY', 'instrument_type' => '']);
        $this->seedInstrument(['exchange' => 'BFO', 'instrument_token' => '9003', 'symbol' => 'INFY26AUGFUT', 'instrument_type' => 'FUTSTK', 'expiry_date' => '2026-08-27']);

        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'BSE')
            ->assertSet('selected', fn ($s) => $s['venue'] === 'BSE');
    }

    /** Renders the futures/options branches of the wizard, which cash-only INFY never reaches. */
    public function test_it_renders_the_derivative_sections_when_they_exist(): void
    {
        $this->seedInstrument([
            'exchange' => 'NFO', 'instrument_token' => '9010', 'symbol' => 'INFY25AUG26FUT',
            'instrument_type' => 'FUTSTK', 'expiry_date' => '2026-08-25',
        ]);
        $this->seedInstrument([
            'exchange' => 'NFO', 'instrument_token' => '9011', 'symbol' => 'INFY25AUG261500CE',
            'instrument_type' => 'OPTSTK', 'expiry_date' => '2026-08-25',
        ]);

        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->assertSee('Front month, rolling')
            ->assertSee('Keep rolling as expiries pass')
            ->assertSee('25 Aug 2026')
            ->assertSee('set depth per expiry')
            ->assertSee('Near money')
            ->assertHasNoErrors();
    }

    /**
     * The results list overflows the card by design. A clipping wrapper, or a wizard that is not
     * lifted above the cards below it, makes suggestions unreachable rather than merely ugly.
     */
    public function test_the_suggestion_list_is_not_clipped_by_its_card(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $html = Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->set('onboardQuery', 'INFY')
            ->html();

        $root = substr($html, 0, strpos($html, '</div>') ?: 400);
        $this->assertStringNotContainsString('overflow-hidden', $root);
        $this->assertStringContainsString('relative z-20', $root);
    }

    public function test_editing_an_instrument_prefills_what_is_already_collected(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', ['cash' => true])
            ->call('confirmOnboard', ['cash' => true])
            ->assertHasNoErrors();

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('editInstrument', 'INFY', 'NSE')
            ->assertSet('prefill.cash', true)
            ->assertSet('prefill.index', false)
            ->assertSee('Edit what we collect')
            ->assertSee('already collecting');
    }

    /** Reaching a collecting instrument through search must show the same state as Edit does. */
    public function test_searching_an_already_collecting_instrument_also_prefills(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', ['cash' => true])
            ->call('confirmOnboard', ['cash' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->assertSet('prefill.cash', true);
    }

    public function test_a_fresh_instrument_is_not_in_edit_mode(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->assertSet('prefill', null)
            ->assertSee('Onboard an instrument');
    }

    public function test_the_collecting_list_offers_an_edit_action(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', ['cash' => true])
            ->call('confirmOnboard', ['cash' => true]);

        Livewire::actingAs($admin)
            ->test(MarketDataControlCenter::class)
            ->assertSee('Edit')
            ->call('editInstrument', 'INFY', 'NSE')
            ->assertDispatched('edit-instrument');
    }

    public function test_the_collecting_list_can_be_searched_and_sorted(): void
    {
        $this->seedInstrument([
            'exchange' => 'NSE', 'instrument_token' => '9100', 'symbol' => 'ACC-EQ', 'name' => 'ACC',
            'instrument_type' => 'EQ',
        ]);

        $admin = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', ['cash' => true])
            ->call('confirmOnboard', ['cash' => true]);

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'ACC', 'NSE')
            ->call('proposeOnboard', ['cash' => true])
            ->call('confirmOnboard', ['cash' => true]);

        $page = Livewire::actingAs($admin)->test(MarketDataControlCenter::class);

        $page->assertSee('Search instrument, package, venue')
            ->assertSee('Infy')
            ->assertSee('ACC');

        $page->set('collectingSearch', 'INFY');
        $names = array_column($page->viewData('collectingRows'), 'name');
        $this->assertSame(['Infy'], $names);

        $page->call('clearCollectingSearch');
        $this->assertCount(2, $page->viewData('collectingRows'));

        $page->call('sortCollectingBy', 'name')
            ->assertSet('collectingSort', 'name')
            ->assertSet('collectingDirection', 'desc');
        $this->assertSame(['Infy', 'ACC'], array_column($page->viewData('collectingRows'), 'name'));

        $page->call('sortCollectingBy', 'status')
            ->assertSet('collectingSort', 'status')
            ->assertSet('collectingDirection', 'asc');

        $page->call('sortCollectingBy', 'drop table')
            ->assertSet('collectingSort', 'status');
    }

    /** Cash + futures + options on one name is one instrument, so it is one row. */
    public function test_an_instrument_with_several_packages_is_a_single_row(): void
    {
        $this->seedInstrument([
            'exchange' => 'NFO', 'instrument_token' => '9030', 'symbol' => 'INFY28AUG26FUT',
            'instrument_type' => 'FUTSTK', 'expiry_date' => '2026-08-28',
        ]);
        $this->seedInstrument([
            'exchange' => 'NFO', 'instrument_token' => '9031', 'symbol' => 'INFY28AUG261500CE',
            'instrument_type' => 'OPTSTK', 'expiry_date' => '2026-08-28',
        ]);

        $admin = User::factory()->create(['is_super_admin' => true]);

        $picks = [
            'cash' => true,
            'futures_expiries' => ['2026-08-28'],
            'option_expiries' => ['2026-08-28'],
            'option_expiry_scopes' => [['slot' => 1, 'strike_mode' => 'atm_band', 'atm_band' => 10]],
        ];

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', $picks)
            ->call('confirmOnboard', $picks);

        $rows = Livewire::actingAs($admin)
            ->test(MarketDataControlCenter::class)
            ->viewData('collectingRows');

        $this->assertCount(1, $rows);
        $this->assertSame('Infy', $rows[0]['name']);
        $this->assertGreaterThan(1, $rows[0]['total']);
        $this->assertSame('ON', $rows[0]['status']);
    }

    /** The per-expiry depths must survive the round trip into the stored capture spec. */
    public function test_it_saves_a_different_strike_depth_per_expiry(): void
    {
        $this->seedInstrument([
            'exchange' => 'NFO', 'instrument_token' => '9020', 'symbol' => 'INFY25AUG261500CE',
            'instrument_type' => 'OPTSTK', 'expiry_date' => '2026-08-25',
        ]);
        $this->seedInstrument([
            'exchange' => 'NFO', 'instrument_token' => '9021', 'symbol' => 'INFY29SEP261500CE',
            'instrument_type' => 'OPTSTK', 'expiry_date' => '2026-09-29',
        ]);

        $admin = User::factory()->create(['is_super_admin' => true]);

        $picks = [
            'options_current_month' => true,
            'option_expiries' => ['2026-08-25', '2026-09-29'],
            'option_expiry_scopes' => [
                ['slot' => 1, 'strike_mode' => 'full_chain'],
                ['slot' => 2, 'strike_mode' => 'atm_band', 'atm_band' => 20],
            ],
        ];

        Livewire::actingAs($admin)
            ->test(MarketOnboardWizard::class)
            ->call('selectSuggestion', 'INFY', 'NSE')
            ->call('proposeOnboard', $picks)
            ->set('acknowledgeOnboardBudget', true)
            ->call('confirmOnboard', $picks)
            ->assertHasNoErrors();

        $capture = json_decode(
            DB::table('collection_policies')->where('fact_type', 'option_chain')->value('selector'),
            true,
        )['capture'];

        $this->assertSame('full_chain', $capture['expiry_scopes'][0]['strike_mode']);
        $this->assertSame(20, $capture['expiry_scopes'][1]['atm_band']);
        $this->assertNotEmpty($capture['session']);
    }

    /** @param array<string, mixed> $overrides */
    private function seedInstrument(array $overrides): void
    {
        DB::table('instrument_master')->insert(array_merge([
            'source' => 'smartapi',
            'exchange' => 'NSE',
            'instrument_token' => '9999',
            'symbol' => 'X-EQ',
            'name' => 'INFY',
            'instrument_type' => '',
            'expiry_date' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }
}
