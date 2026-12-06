<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerImport\Decryption\Contracts\ContractNoteDecryptor;
use App\Domain\BrokerImport\Decryption\FakeDecryptor;
use App\Domain\BrokerImport\Exceptions\ContractNoteDecryptionException;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\BrokerImport\BrokerImportWorkflow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class BrokerImportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_workflow_imports_real_positions_csv(): void
    {
        $user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Scalping EMA Mean Reverse',
        ]);
        $version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        $this->actingAs($user);

        $csv = file_get_contents(base_path('tests/Fixtures/BrokerImport/KotakNeoPositions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->assertSet('step', 'compose');

        $this->assertCount(8, $component->get('parsedRows'));

        // Auto-pair by strike should produce 4 trades (one per strike with CALL+PUT)
        $component->call('autoPairByStrike');
        $this->assertCount(4, $component->get('trades'));

        // Strategy is now per-card — assign the same one to all four.
        foreach (range(0, 3) as $i) {
            $component->call('setTradeStrategy', $i, (string) $version->id);
        }

        // Run the import
        $component->call('import')->assertSet('step', 'done');

        // DB assertions
        $this->assertSame(4, ExecutionGroup::where('user_id', $user->id)->count(), '4 ExecutionGroups (one per synthetic-strike trade)');
        $this->assertSame(8, StrategyExecution::where('user_id', $user->id)->count(), '8 StrategyExecutions (one per option position)');
        $this->assertSame(16, TradeLeg::query()->whereIn(
            'strategy_execution_id',
            StrategyExecution::where('user_id', $user->id)->pluck('id')
        )->count(), '16 TradeLegs (open+close per execution)');

        foreach (StrategyExecution::where('user_id', $user->id)->get() as $execution) {
            $this->assertSame(ExecutionStatus::Closed, $execution->status);
            $this->assertNotNull($execution->import_batch_id);
            $this->assertSame('kotak_neo_positions', $execution->imported_from);
            $this->assertSame($version->id, $execution->strategy_version_id);
            $this->assertNotNull($execution->execution_group_id);
        }

        // All groups should be under the chosen strategy version
        foreach (ExecutionGroup::where('user_id', $user->id)->get() as $group) {
            $this->assertSame($version->id, $group->strategy_version_id);
        }
    }

    public function test_reimporting_the_same_csv_flags_every_row_already_imported(): void
    {
        $user = User::factory()->create();
        $version = $this->makeVersion($user);
        $this->actingAs($user);

        $csv = file_get_contents(base_path('tests/Fixtures/BrokerImport/KotakNeoPositions.csv'));

        // First import — compose all rows and commit.
        $first = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', UploadedFile::fake()->createWithContent('positions.csv', $csv))
            ->call('parseAndContinue')
            ->call('autoPairByStrike');
        foreach (range(0, 3) as $i) {
            $first->call('setTradeStrategy', $i, (string) $version->id);
        }
        $first->call('import')->assertSet('step', 'done');

        $this->assertSame(8, StrategyExecution::where('user_id', $user->id)->whereNotNull('dedup_key')->count());

        // Second upload of the identical file — every row is already imported.
        $second = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', UploadedFile::fake()->createWithContent('positions.csv', $csv))
            ->call('parseAndContinue')
            ->assertSet('step', 'compose')
            ->assertSee('Nothing new to import')
            ->assertSee('already imported');

        foreach ($second->get('parsedRows') as $row) {
            $this->assertTrue($row['already_imported'], "{$row['symbol_raw']} should be flagged already imported");
        }

        // Composing from already-imported rows yields nothing, so no second batch.
        $second->set('selectedRowIndexes', [0, 1, 2, 3, 4, 5, 6, 7])->call('newTradeFromSelected');
        $this->assertCount(0, $second->get('trades'));
        $this->assertSame(8, StrategyExecution::where('user_id', $user->id)->count());
    }

    public function test_rejects_non_kotak_csv_with_friendly_error(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $file = UploadedFile::fake()->createWithContent('bogus.csv', "header_a,header_b\n1,2\n");

        Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->assertSet('step', 'upload')
            ->assertSet('parserError', fn ($v) => is_string($v) && str_contains($v, 'Kotak Neo Positions'));
    }

    public function test_creates_new_strategy_inline_for_a_specific_trade_card(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $csv = file_get_contents(base_path('tests/Fixtures/BrokerImport/KotakNeoPositions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->call('autoPairByStrike');

        // Pick the first card and create a strategy for it inline.
        $component
            ->call('openCreateStrategyForTrade', 0)
            ->set('newStrategyName', 'Iron Condor Daily')
            ->call('createStrategyForTrade');

        $strategy = Strategy::where('user_id', $user->id)->first();
        $this->assertNotNull($strategy);
        $this->assertSame('Iron Condor Daily', $strategy->name);

        $version = StrategyVersion::where('strategy_id', $strategy->id)->first();
        $this->assertNotNull($version);
        $this->assertSame(1, $version->version_number);

        // Newly-created strategy attached to card 0 only.
        $this->assertSame($version->id, $component->get('trades.0.strategy_version_id'));
        $this->assertNull($component->get('trades.1.strategy_version_id'));

        // Create mode reset after success.
        $this->assertNull($component->get('creatingStrategyForTradeIndex'));
        $this->assertSame('', $component->get('newStrategyName'));
    }

    public function test_new_trade_from_selected_creates_a_trade_with_long_legs(): void
    {
        $user = User::factory()->create();
        $version = $this->makeVersion($user);
        $this->actingAs($user);

        $csv = file_get_contents(base_path('tests/Fixtures/BrokerImport/KotakNeoPositions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->set('selectedRowIndexes', [0, 4])
            ->call('newTradeFromSelected');

        $trades = $component->get('trades');
        $this->assertCount(1, $trades);
        $this->assertCount(2, $trades[0]['legs']);
        $this->assertSame('long', $trades[0]['legs'][0]['direction']);
        $this->assertSame('long', $trades[0]['legs'][1]['direction']);
        $this->assertSame([], $component->get('selectedRowIndexes'));
    }

    public function test_set_leg_direction_changes_direction(): void
    {
        $user = User::factory()->create();
        $version = $this->makeVersion($user);
        $this->actingAs($user);

        $csv = file_get_contents(base_path('tests/Fixtures/BrokerImport/KotakNeoPositions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->call('autoPairByStrike')
            ->call('setLegDirection', 0, 0, 'short');

        $this->assertSame('short', $component->get('trades.0.legs.0.direction'));
    }

    public function test_import_blocked_when_any_trade_has_no_strategy(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $csv = file_get_contents(base_path('tests/Fixtures/BrokerImport/KotakNeoPositions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->call('autoPairByStrike');

        // None of the trade cards have a strategy assigned — import must refuse.
        $component->call('import');

        $this->assertSame('compose', $component->get('step'));
        $this->assertNotNull($component->get('importError'));
        $this->assertSame(0, ExecutionGroup::count());
    }

    public function test_mixed_strategy_import_two_strategies_one_csv(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $nseStrategy = Strategy::create(['user_id' => $user->id, 'name' => 'NSE intraday']);
        $nseVersion = StrategyVersion::create([
            'strategy_id' => $nseStrategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
        $mcxStrategy = Strategy::create(['user_id' => $user->id, 'name' => 'NATURALGAS swing']);
        $mcxVersion = StrategyVersion::create([
            'strategy_id' => $mcxStrategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);

        $csv = file_get_contents(base_path('tests/Fixtures/BrokerImport/KotakNeoPositions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->call('autoPairByStrike');

        $this->assertCount(4, $component->get('trades'));

        // Half the cards get the NSE strategy; the other half the MCX one.
        $component->call('setTradeStrategy', 0, (string) $nseVersion->id);
        $component->call('setTradeStrategy', 1, (string) $nseVersion->id);
        $component->call('setTradeStrategy', 2, (string) $mcxVersion->id);
        $component->call('setTradeStrategy', 3, (string) $mcxVersion->id);

        $component->call('import')->assertSet('step', 'done');

        $groups = ExecutionGroup::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertSame($nseVersion->id, $groups[0]->strategy_version_id);
        $this->assertSame($nseVersion->id, $groups[1]->strategy_version_id);
        $this->assertSame($mcxVersion->id, $groups[2]->strategy_version_id);
        $this->assertSame($mcxVersion->id, $groups[3]->strategy_version_id);
    }

    public function test_contract_note_pdf_path_imports_with_data_aware_timestamps(): void
    {
        $user = User::factory()->create();
        $version = $this->makeVersion($user);
        $this->actingAs($user);

        $text = implode("\n", [
            'CONTRACT NOTE',
            'Contract Note No. : 9999999 Trade Date 20/05/2026',
            'Derivative Segment Summary',
            'OPTIDX NIFTY 26/MAY/26 23500 CE B 75 202.8000 0.1538 202.9538 15210.00',
            'OPTIDX NIFTY 26/MAY/26 23500 CE S -75 216.6000 0.1538 216.4462 -16245.00',
            'Cl. Corp. NCL Cl. Segment : FO Cl. Book Type : FUTURES Settlement Date : 21/05/2026 Product : DEFAULT',
            'NSEF 1000000074816476 09:17:052072139 09:17:05',
            'OPTIDX NIFTY 26/MAY/26 23500',
            'CE',
            'B 75 202.8000 0.1538 202.9538 15210.00',
            'NSEF 1000000082166975 09:45:122200838 09:45:12',
            'OPTIDX NIFTY 26/MAY/26 23500',
            'CE',
            'S 75 216.6000 0.1538 216.4462 16245.00',
            'Net Payin and Payout Summary',
        ]);
        $this->app->bind(ContractNoteDecryptor::class, fn () => FakeDecryptor::returning($text));

        $pdf = UploadedFile::fake()->create('note.pdf', 20, 'application/pdf');

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'pdf')
            ->set('pdfFile', $pdf)
            ->set('password', 'Fixture@123')
            ->call('parseContractNote')
            ->assertSet('step', 'compose')
            ->assertSet('importSource', 'kotak_neo_contract_note')
            ->assertSet('password', '')          // cleared after use
            ->assertSet('tradingDate', '2026-05-20'); // derived from the note

        $this->assertCount(1, $component->get('parsedRows'));

        $component
            ->set('selectedRowIndexes', [0])
            ->call('newTradeFromSelected')
            ->call('setTradeStrategy', 0, (string) $version->id)
            ->call('import')
            ->assertSet('step', 'done');

        $execution = StrategyExecution::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('kotak_neo_contract_note', $execution->imported_from);
        $this->assertSame(Direction::Long, $execution->direction);
        $this->assertSame('2026-05-20 09:17:05', $execution->opened_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-20 09:45:12', $execution->closed_at->format('Y-m-d H:i:s'));
    }

    public function test_wrong_pdf_password_stays_on_upload_and_clears_password(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->app->bind(
            ContractNoteDecryptor::class,
            fn () => FakeDecryptor::failingWith(ContractNoteDecryptionException::wrongPassword()),
        );

        $pdf = UploadedFile::fake()->create('note.pdf', 20, 'application/pdf');

        Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'pdf')
            ->set('pdfFile', $pdf)
            ->set('password', 'wrong-one')
            ->call('parseContractNote')
            ->assertSet('step', 'upload')
            ->assertSet('password', '')
            ->assertSet('parserError', fn ($v) => is_string($v) && str_contains($v, 'password'));
    }

    private function makeVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Test Strategy',
        ]);
        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
