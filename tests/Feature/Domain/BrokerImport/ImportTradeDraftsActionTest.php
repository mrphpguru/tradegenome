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
            ),
        ];

        $result = $action(
            drafts: $drafts,
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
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
            drafts: [new ImportTradeDraft('long-call', [new ImportLegDraft($row, Direction::Long)])],
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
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
            drafts: [new ImportTradeDraft('short-put', [new ImportLegDraft($row, Direction::Short)])],
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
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
            drafts: [new ImportTradeDraft('rounding-divergence', [new ImportLegDraft($row, Direction::Long)])],
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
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
            ])],
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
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

    public function test_throws_when_drafts_array_is_empty(): void
    {
        $action = app(ImportTradeDraftsAction::class);
        $version = $this->makeStrategyVersion();

        $this->expectException(\InvalidArgumentException::class);

        $action(
            drafts: [],
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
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
                drafts: [new ImportTradeDraft('bad-trade', [new ImportLegDraft($bad, Direction::Long)])],
                userId: $version->strategy->user_id,
                strategyVersionId: $version->id,
                tradingDate: CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
            );
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $this->assertSame($beforeGroups, ExecutionGroup::count(), 'Transaction must roll back the group.');
        $this->assertSame($beforeExecutions, StrategyExecution::count(), 'Transaction must roll back executions.');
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
