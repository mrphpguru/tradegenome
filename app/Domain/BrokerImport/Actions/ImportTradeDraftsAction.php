<?php

namespace App\Domain\BrokerImport\Actions;

use App\Domain\BrokerImport\DTOs\ImportBatchResult;
use App\Domain\BrokerImport\DTOs\ImportTradeDraft;
use App\Domain\BrokerImport\Enums\BrokerSource;
use App\Domain\BrokerImport\Services\ImportDedupChecker;
use App\Domain\Execution\DTOs\ExecutionGroupData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\ExecutionGroupRepository;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Repositories\Contracts\TradeLegRepository;
use App\Domain\Trades\Enums\Market;
use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Materializes trader-composed ImportTradeDrafts into native
 * ExecutionGroup → StrategyExecution → TradeLeg rows inside one
 * transaction. After commit, fires execution.opened + execution.closed
 * workflow events so imported executions look identical to natively-
 * captured ones downstream.
 *
 * realized_pnl is taken from the broker's CSV verbatim, not recomputed
 * from leg prices (Positions CSV avg-prices are rounded and don't carry
 * fees; the broker's reported P&L is authoritative for backfill). See
 * docs/IMP-1_BROKER_IMPORT.md §8 for the rationale.
 */
final class ImportTradeDraftsAction
{
    public function __construct(
        private readonly ExecutionGroupRepository $groups,
        private readonly StrategyExecutionRepository $executions,
        private readonly TradeLegRepository $legs,
        private readonly WorkflowEventRecorder $events,
    ) {}

    /**
     * @param array<int, ImportTradeDraft> $drafts
     */
    public function __invoke(
        array $drafts,
        int $userId,
        CarbonImmutable $tradingDate,
        BrokerSource $source = BrokerSource::KotakNeoPositions,
        ?string $batchId = null,
    ): ImportBatchResult {
        if ($drafts === []) {
            throw new InvalidArgumentException('Cannot import: no trade drafts supplied.');
        }

        $batchId ??= (string) Str::uuid();

        $groupIds = [];
        $executionIds = [];
        $legCount = 0;
        /** @var array<int, StrategyExecution> $createdExecutions */
        $createdExecutions = [];

        DB::transaction(function () use (
            $drafts, $userId, $tradingDate, $source, $batchId,
            &$groupIds, &$executionIds, &$legCount, &$createdExecutions,
        ) {
            foreach ($drafts as $draft) {
                if ($draft->legCount() === 0) {
                    throw new InvalidArgumentException("Trade '{$draft->name}' has no legs.");
                }

                $group = ($this->groups)->create(new ExecutionGroupData(
                    userId: $userId,
                    strategyVersionId: $draft->strategyVersionId,
                    decidedAt: $tradingDate,
                    label: $draft->name,
                ));
                $groupIds[] = $group->id;

                foreach ($draft->legs as $legDraft) {
                    if ($legDraft->row->unparseable) {
                        throw new InvalidArgumentException(
                            "Trade '{$draft->name}' contains an unparseable row: {$legDraft->row->symbolRaw}"
                        );
                    }

                    // Data-aware: contract-note rows carry real fill times;
                    // CSV rows leave these null and fall back to the session
                    // (per exchange — MCX runs a longer commodity session).
                    $exchange = $legDraft->row->exchange;
                    $openedAt = $legDraft->row->openedAt ?? $this->fallbackOpenedAt($tradingDate, $exchange);
                    $closedAt = $legDraft->row->closedAt ?? $this->fallbackClosedAt($tradingDate, $exchange);

                    $planData = new ExecutionPlanData(
                        userId: $userId,
                        strategyVersionId: $draft->strategyVersionId,
                        symbol: $legDraft->row->symbolRaw,
                        market: $this->marketFor($exchange),
                        direction: $legDraft->direction,
                        plannedAt: $openedAt,
                        executionGroupId: $group->id,
                    );

                    $execution = $this->executions->create($planData, ExecutionStatus::Closed);

                    $execution = $this->executions->update($execution, [
                        'opened_at'       => $openedAt,
                        'closed_at'       => $closedAt,
                        'realized_pnl'    => $legDraft->row->realizedPnl,
                        'import_batch_id' => $batchId,
                        'imported_from'   => $source->value,
                        'dedup_key'       => ImportDedupChecker::key(
                            $legDraft->row->symbolRaw,
                            $tradingDate,
                            $legDraft->row->openedAt,
                            $legDraft->row->closedAt,
                        ),
                    ]);
                    $executionIds[] = $execution->id;
                    $createdExecutions[] = $execution;

                    [$entryAttrs, $exitAttrs] = $this->buildLegAttributes($legDraft, $openedAt, $closedAt, $source);
                    $this->legs->create($execution->id, $entryAttrs);
                    $this->legs->create($execution->id, $exitAttrs);
                    $legCount += 2;
                }
            }
        });

        // Fire workflow events AFTER the transaction commits — per the
        // WorkflowEventRecorder contract, never inside the transaction.
        foreach ($createdExecutions as $execution) {
            $this->events->record('execution.opened', $execution->user_id, $execution, [
                'source' => $source->value,
                'batch'  => $batchId,
            ]);
            $this->events->record('execution.closed', $execution->user_id, $execution, [
                'source' => $source->value,
                'batch'  => $batchId,
            ]);
        }

        return new ImportBatchResult(
            batchId: $batchId,
            executionGroupIds: $groupIds,
            strategyExecutionIds: $executionIds,
            tradeLegCount: $legCount,
        );
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function buildLegAttributes(
        \App\Domain\BrokerImport\DTOs\ImportLegDraft $leg,
        CarbonImmutable $openedAt,
        CarbonImmutable $closedAt,
        BrokerSource $source,
    ): array {
        $row = $leg->row;
        $note = $this->importNote($source);

        if ($leg->direction === Direction::Long) {
            $entry = [
                'kind'        => LegKind::Entry->value,
                'side'        => LegSide::Buy->value,
                'quantity'    => $row->buyQty,
                'price'       => $row->buyAvgPrice,
                'fees'        => '0',
                'executed_at' => $openedAt,
                'notes'       => $note,
            ];
            $exit = [
                'kind'        => LegKind::Exit->value,
                'side'        => LegSide::Sell->value,
                'quantity'    => $row->sellQty,
                'price'       => $row->sellAvgPrice,
                'fees'        => '0',
                'executed_at' => $closedAt,
                'notes'       => $note,
            ];
        } else {
            $entry = [
                'kind'        => LegKind::Entry->value,
                'side'        => LegSide::Sell->value,
                'quantity'    => $row->sellQty,
                'price'       => $row->sellAvgPrice,
                'fees'        => '0',
                'executed_at' => $openedAt,
                'notes'       => $note,
            ];
            $exit = [
                'kind'        => LegKind::Exit->value,
                'side'        => LegSide::Buy->value,
                'quantity'    => $row->buyQty,
                'price'       => $row->buyAvgPrice,
                'fees'        => '0',
                'executed_at' => $closedAt,
                'notes'       => $note,
            ];
        }

        return [$entry, $exit];
    }

    private function importNote(BrokerSource $source): string
    {
        return match ($source) {
            BrokerSource::KotakNeoPositions    => 'Imported from Kotak Neo Positions CSV',
            BrokerSource::KotakNeoContractNote => 'Imported from Kotak Neo contract note',
            BrokerSource::SmartApiPositions    => 'Fetched from broker feed (SmartAPI)',
        };
    }

    /** Session open — used when the source provides no per-row timestamp. */
    private function fallbackOpenedAt(CarbonImmutable $tradingDate, ?string $exchange): CarbonImmutable
    {
        return strtoupper((string) $exchange) === 'MCX'
            ? $tradingDate->setTime(9, 0)
            : $tradingDate->setTime(9, 15);
    }

    /** Session close — used when the source provides no per-row timestamp. */
    private function fallbackClosedAt(CarbonImmutable $tradingDate, ?string $exchange): CarbonImmutable
    {
        return strtoupper((string) $exchange) === 'MCX'
            ? $tradingDate->setTime(23, 30)
            : $tradingDate->setTime(15, 30);
    }

    private function marketFor(?string $exchange): Market
    {
        return match (strtoupper((string) $exchange)) {
            'MCX'   => Market::MCX,
            'BSE'   => Market::BSE,
            default => Market::NSE,
        };
    }
}
