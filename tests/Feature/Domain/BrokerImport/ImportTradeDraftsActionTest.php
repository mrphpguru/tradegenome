<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerImport\Actions\ImportTradeDraftsAction;
use App\Domain\BrokerImport\DTOs\ImportLegDraft;
use App\Domain\BrokerImport\DTOs\ImportTradeDraft;
use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Domain\BrokerImport\Enums\BrokerSource;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportTradeDraftsActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_materializes_one_group_per_draft_with_executions_and_legs(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();
        $tradingDate = CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata');

        $drafts = [
            new ImportTradeDraft(
                name: 'NIFTY 23500 Synthetic',
                legs: [
                    new ImportLegDraft($this->niftyRow(23500, 'CALL', 65, '202.80', 65, '216.60', '897.00'), Direction::Long),
                    new ImportLegDraft($this->niftyRow(23500, 'PUT', 65, '230.80', 65, '242.50', '760.50'), Direction::Short),
                ],
                strategyVersionId: $version->id,
            ),
        ];

        $result = $action(
            drafts: $drafts,
            userId: $version->strategy->user_id,
            tradingDate: $tradingDate,
        );

        $this->assertNotEmpty($result->batchId);
        $this->assertCount(1, $result->executionGroupIds);
        $this->assertCount(2, $result->strategyExecutionIds);
        $this->assertSame(4, $result->tradeLegCount);

        $group = ExecutionGroup::find($result->executionGroupIds[0]);
        $this->assertSame('NIFTY 23500 Synthetic', $group->label);
        $this->assertSame($version->id, $group->strategy_version_id);

        $executions = StrategyExecution::whereIn('id', $result->strategyExecutionIds)->get();
        foreach ($executions as $execution) {
            $this->assertSame(ExecutionStatus::Closed, $execution->status);
            $this->assertSame($result->batchId, $execution->import_batch_id);
            $this->assertSame('kotak_neo_positions', $execution->imported_from);
            $this->assertSame('2026-05-20 09:15:00', $execution->opened_at->format('Y-m-d H:i:s'));
            $this->assertSame('2026-05-20 15:30:00', $execution->closed_at->format('Y-m-d H:i:s'));
            $this->assertCount(2, $execution->legs);
        }
    }

    public function test_long_direction_maps_buy_avg_to_entry_and_sell_avg_to_exit(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();

        $row = $this->niftyRow(23500, 'CALL', 65, '202.80', 65, '216.60', '897.00');
        $result = $action(
            drafts: [new ImportTradeDraft('long-call', [new ImportLegDraft($row, Direction::Long)], $version->id)],
            userId: $version->strategy->user_id,
            tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $legs = TradeLeg::where('strategy_execution_id', $result->strategyExecutionIds[0])->orderBy('executed_at')->get();
        $this->assertCount(2, $legs);

        $this->assertSame(LegKind::Entry, $legs[0]->kind);
        $this->assertSame(LegSide::Buy, $legs[0]->side);
        $this->assertSame('202.80000000', (string) $legs[0]->price);

        $this->assertSame(LegKind::Exit, $legs[1]->kind);
        $this->assertSame(LegSide::Sell, $legs[1]->side);
        $this->assertSame('216.60000000', (string) $legs[1]->price);
    }

    public function test_short_direction_maps_sell_avg_to_entry_and_buy_avg_to_exit(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();

        $row = $this->niftyRow(23500, 'PUT', 65, '230.80', 65, '242.50', '760.50');
        $result = $action(
            drafts: [new ImportTradeDraft('short-put', [new ImportLegDraft($row, Direction::Short)], $version->id)],
            userId: $version->strategy->user_id,
            tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $legs = TradeLeg::where('strategy_execution_id', $result->strategyExecutionIds[0])->orderBy('executed_at')->get();

        $this->assertSame(LegSide::Sell, $legs[0]->side);
        $this->assertSame('242.50000000', (string) $legs[0]->price);
        $this->assertSame(LegSide::Buy, $legs[1]->side);
        $this->assertSame('230.80000000', (string) $legs[1]->price);
    }

    public function test_csv_realized_pnl_is_stored_verbatim_not_recomputed(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();

        // Use the 23650 CALL row where leg-derived (3.42 * 195 = 666.90) differs
        // from broker-reported P&L (666.25) due to avg-price rounding.
        $row = $this->niftyRow(23650, 'CALL', 195, '203.65', 195, '207.07', '666.25');
        $result = $action(
            drafts: [new ImportTradeDraft('rounding-divergence', [new ImportLegDraft($row, Direction::Long)], $version->id)],
            userId: $version->strategy->user_id,
            tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $execution = StrategyExecution::find($result->strategyExecutionIds[0]);
        $this->assertSame('666.25000000', (string) $execution->realized_pnl);
    }

    public function test_fires_opened_and_closed_workflow_events(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();

        $result = $action(
            drafts: [new ImportTradeDraft('evt', [
                new ImportLegDraft($this->niftyRow(23500, 'CALL', 65, '100', 65, '110', '650'), Direction::Long),
            ], $version->id)],
            userId: $version->strategy->user_id,
            tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $events = WorkflowEvent::query()
            ->where('subject_type', 'execution')
            ->where('subject_id', $result->strategyExecutionIds[0])
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $events);
        $this->assertSame('execution.opened', $events[0]->event_type);
        $this->assertSame('execution.closed', $events[1]->event_type);
    }

    public function test_contract_note_row_uses_data_aware_timestamps_and_source(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();

        $row = new NormalizedRow(
            symbolRaw: 'NIFTY 23500 CALL 26 MAY NSE',
            underlying: 'NIFTY', strike: 23500, optType: 'CALL',
            expiry: CarbonImmutable::parse('2026-05-26', 'Asia/Kolkata'),
            exchange: 'NSE', product: '',
            buyQty: 75, buyAvgPrice: '202.80', sellQty: 75, sellAvgPrice: '216.60',
            realizedPnl: '1035.00', status: 'CLOSE', unparseable: false,
            unparseableReason: null,
            openedAt: CarbonImmutable::parse('2026-05-20 09:17:05', 'Asia/Kolkata'),
            closedAt: CarbonImmutable::parse('2026-05-20 09:45:12', 'Asia/Kolkata'),
            direction: Direction::Long,
        );

        $result = $action(
            drafts: [new ImportTradeDraft('note-long', [new ImportLegDraft($row, Direction::Long)], $version->id)],
            userId: $version->strategy->user_id,
            tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
            source: BrokerSource::KotakNeoContractNote,
        );

        $execution = StrategyExecution::find($result->strategyExecutionIds[0]);
        $this->assertSame('kotak_neo_contract_note', $execution->imported_from);
        $this->assertSame('2026-05-20 09:17:05', $execution->opened_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-20 09:45:12', $execution->closed_at->format('Y-m-d H:i:s'));

        $legs = TradeLeg::where('strategy_execution_id', $execution->id)->orderBy('executed_at')->get();
        $this->assertSame('2026-05-20 09:17:05', $legs[0]->executed_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-20 09:45:12', $legs[1]->executed_at->format('Y-m-d H:i:s'));
        $this->assertSame('Imported from Kotak Neo contract note', $legs[0]->notes);
    }

    public function test_throws_when_drafts_array_is_empty(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();

        $this->expectException(\InvalidArgumentException::class);

        $action(
            drafts: [],
            userId: $version->strategy->user_id,
            tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );
    }

    public function test_unparseable_row_in_draft_aborts_whole_batch(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();
        $beforeGroups = ExecutionGroup::count();
        $beforeExecutions = StrategyExecution::count();

        $bad = new NormalizedRow(
            symbolRaw: 'WEIRDSYM', underlying: null, strike: null, optType: null,
            expiry: null, exchange: null, product: 'NRML',
            buyQty: 10, buyAvgPrice: '5.00', sellQty: 10, sellAvgPrice: '10.00',
            realizedPnl: '50.00', status: 'CLOSE', unparseable: true,
        );

        try {
            $action(
                drafts: [new ImportTradeDraft('bad-trade', [new ImportLegDraft($bad, Direction::Long)], $version->id)],
                userId: $version->strategy->user_id,
                tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
            );
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $this->assertSame($beforeGroups, ExecutionGroup::count(), 'Transaction must roll back the group.');
        $this->assertSame($beforeExecutions, StrategyExecution::count(), 'Transaction must roll back executions.');
    }

    public function test_each_draft_can_carry_its_own_strategy_version(): void
    {
        $action = app(ImportTradeDraftsAction::class);

        $user = User::factory()->create();
        $nseStrategy = Strategy::create(['user_id' => $user->id, 'name' => 'NIFTY intraday']);
        $nseVersion = StrategyVersion::create([
            'strategy_id' => $nseStrategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
        $mcxStrategy = Strategy::create(['user_id' => $user->id, 'name' => 'NATURALGAS swing']);
        $mcxVersion = StrategyVersion::create([
            'strategy_id' => $mcxStrategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);

        $nseRow = $this->niftyRow(23500, 'CALL', 65, '202.80', 65, '216.60', '897.00');
        $mcxRow = new NormalizedRow(
            symbolRaw: 'NATURALGAS 300 CALL 22 MAY MCX',
            underlying: 'NATURALGAS', strike: 300, optType: 'CALL',
            expiry: CarbonImmutable::parse('2026-05-22', 'Asia/Kolkata'),
            exchange: 'MCX', product: 'NRML',
            buyQty: 1250, buyAvgPrice: '10.00', sellQty: 1250, sellAvgPrice: '10.12',
            realizedPnl: '150.00', status: 'CLOSE', unparseable: false,
        );

        $result = $action(
            drafts: [
                new ImportTradeDraft('NSE trade', [new ImportLegDraft($nseRow, Direction::Long)], $nseVersion->id),
                new ImportTradeDraft('MCX trade', [new ImportLegDraft($mcxRow, Direction::Long)], $mcxVersion->id),
            ],
            userId: $user->id,
            tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $this->assertCount(2, $result->executionGroupIds);

        $groups = ExecutionGroup::whereIn('id', $result->executionGroupIds)->orderBy('id')->get();
        $this->assertSame($nseVersion->id, $groups[0]->strategy_version_id);
        $this->assertSame($mcxVersion->id, $groups[1]->strategy_version_id);

        $executions = StrategyExecution::whereIn('id', $result->strategyExecutionIds)->orderBy('id')->get();
        $this->assertSame($nseVersion->id, $executions[0]->strategy_version_id);
        $this->assertSame($mcxVersion->id, $executions[1]->strategy_version_id);
    }

    private function makeStrategyVersion(): StrategyVersion
    {
        $user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name' => 'Scalping EMA Mean Reverse',
        ]);
        return StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
            'is_active' => true,
            'effective_from' => now(),
        ]);
    }

    private function niftyRow(int $strike, string $opt, int $buyQty, string $buyAvg, int $sellQty, string $sellAvg, string $pnl): NormalizedRow
    {
        return new NormalizedRow(
            symbolRaw: "NIFTY {$strike} {$opt} 26 MAY NSE",
            underlying: 'NIFTY',
            strike: $strike,
            optType: $opt,
            expiry: CarbonImmutable::parse('2026-05-26', 'Asia/Kolkata'),
            exchange: 'NSE',
            product: 'NRML',
            buyQty: $buyQty,
            buyAvgPrice: $buyAvg,
            sellQty: $sellQty,
            sellAvgPrice: $sellAvg,
            realizedPnl: $pnl,
            status: 'CLOSE',
            unparseable: false,
        );
    }
}
