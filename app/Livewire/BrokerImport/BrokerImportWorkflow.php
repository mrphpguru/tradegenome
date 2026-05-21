<?php

namespace App\Livewire\BrokerImport;

use App\Domain\BrokerImport\Actions\ImportTradeDraftsAction;
use App\Domain\BrokerImport\DTOs\ImportBatchResult;
use App\Domain\BrokerImport\DTOs\ImportLegDraft;
use App\Domain\BrokerImport\DTOs\ImportTradeDraft;
use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Domain\BrokerImport\Enums\BrokerSource;
use App\Domain\BrokerImport\Parsers\KotakNeoPositionsParser;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Phase IMP-1: broker import workflow.
 *
 * One Livewire component, three internal steps:
 *   upload  → file + strategy + trading date
 *   compose → trader composes trades from parsed rows
 *   done    → summary + links into the workspace
 *
 * See docs/IMP-1_BROKER_IMPORT.md for the canonical spec.
 */
#[Layout('layouts.app')]
#[Title('Import broker trades')]
class BrokerImportWorkflow extends Component
{
    use WithFileUploads;

    public string $step = 'upload';

    // --- Upload step state -------------------------------------------------
    public $csvFile = null;
    public ?int $strategyVersionId = null;
    public string $tradingDate;
    public bool $creatingNewStrategy = false;
    public string $newStrategyName = '';
    public ?string $parserError = null;

    // --- Parsed payload (Livewire serializes these between requests) -------
    /** @var array<int, array<string, mixed>> */
    public array $parsedRows = [];

    // --- Compose step state ------------------------------------------------
    /** @var array<int, array{name: string, legs: array<int, array{row_index: int, direction: string}>}> */
    public array $trades = [];
    /** @var array<int, int> */
    public array $selectedRowIndexes = [];

    // --- Done step state ---------------------------------------------------
    public ?int $resultGroupCount = null;
    public ?int $resultExecutionCount = null;
    public ?int $resultLegCount = null;
    public ?string $resultBatchId = null;
    public ?string $resultPnl = null;

    public function mount(): void
    {
        $this->tradingDate = now()->format('Y-m-d');
    }

    // -----------------------------------------------------------------------
    // Step 1: upload
    // -----------------------------------------------------------------------

    public function createNewStrategyToggle(): void
    {
        $this->creatingNewStrategy = ! $this->creatingNewStrategy;
        if (! $this->creatingNewStrategy) {
            $this->newStrategyName = '';
        }
    }

    public function createStrategy(): void
    {
        $this->validate([
            'newStrategyName' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        $strategy = Strategy::create([
            'user_id' => auth()->id(),
            'name'    => trim($this->newStrategyName),
        ]);

        $version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        $this->strategyVersionId = $version->id;
        $this->creatingNewStrategy = false;
        $this->newStrategyName = '';
    }

    public function parseAndContinue(KotakNeoPositionsParser $parser): void
    {
        $this->parserError = null;

        $this->validate([
            'csvFile'           => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'strategyVersionId' => ['required', 'integer', 'exists:strategy_versions,id'],
            'tradingDate'       => ['required', 'date', 'before_or_equal:today'],
        ]);

        $content = file_get_contents($this->csvFile->getRealPath());

        if (! $parser->recognizes($content)) {
            $this->parserError = 'This file does not look like a Kotak Neo Positions export. Check the header row, or wait for Trade Book support in IMP-2.';
            return;
        }

        $tradingDate = CarbonImmutable::parse($this->tradingDate, 'Asia/Kolkata');
        $rows = $parser->parse($content, $tradingDate);

        if ($rows === []) {
            $this->parserError = 'The CSV parsed without errors but had no importable rows (Total / carry-forward / non-closed positions are skipped).';
            return;
        }

        $this->parsedRows = array_map(fn (NormalizedRow $row) => $this->serializeRow($row), $rows);
        $this->trades = [];
        $this->selectedRowIndexes = [];
        $this->step = 'compose';
    }

    // -----------------------------------------------------------------------
    // Step 2: compose
    // -----------------------------------------------------------------------

    public function newTradeFromSelected(): void
    {
        $selected = array_values(array_unique(array_map('intval', $this->selectedRowIndexes)));
        if ($selected === []) {
            return;
        }

        // Filter out rows already assigned to another trade.
        $assignedRowIndexes = $this->assignedRowIndexes();
        $selected = array_values(array_filter($selected, fn ($i) => ! in_array($i, $assignedRowIndexes, true)));
        if ($selected === []) {
            return;
        }

        $legs = [];
        foreach ($selected as $rowIndex) {
            $legs[] = ['row_index' => $rowIndex, 'direction' => Direction::Long->value];
        }

        $this->trades[] = [
            'name' => $this->defaultTradeName(),
            'legs' => $legs,
        ];
        $this->selectedRowIndexes = [];
    }

    public function autoPairByStrike(): void
    {
        // Group rows that aren't yet assigned by (underlying, expiry, strike).
        // Each group with exactly 2 legs (one CALL + one PUT) becomes a synthetic-strike trade.
        $assigned = $this->assignedRowIndexes();
        $candidates = [];
        foreach ($this->parsedRows as $index => $row) {
            if ($row['unparseable'] || in_array($index, $assigned, true)) {
                continue;
            }
            $key = $row['underlying'].'|'.$row['expiry'].'|'.$row['strike'];
            $candidates[$key][$row['opt_type']] = $index;
        }

        foreach ($candidates as $key => $byOpt) {
            if (count($byOpt) === 2 && isset($byOpt['CALL'], $byOpt['PUT'])) {
                [, , $strike] = explode('|', $key);
                $this->trades[] = [
                    'name' => "Synthetic {$strike}",
                    'legs' => [
                        ['row_index' => $byOpt['CALL'], 'direction' => Direction::Long->value],
                        ['row_index' => $byOpt['PUT'],  'direction' => Direction::Short->value],
                    ],
                ];
            }
        }
    }

    public function setLegDirection(int $tradeIndex, int $legIndex, string $direction): void
    {
        if (! in_array($direction, [Direction::Long->value, Direction::Short->value], true)) {
            return;
        }
        if (isset($this->trades[$tradeIndex]['legs'][$legIndex])) {
            $this->trades[$tradeIndex]['legs'][$legIndex]['direction'] = $direction;
        }
    }

    public function removeLeg(int $tradeIndex, int $legIndex): void
    {
        if (! isset($this->trades[$tradeIndex]['legs'][$legIndex])) {
            return;
        }
        array_splice($this->trades[$tradeIndex]['legs'], $legIndex, 1);
        if ($this->trades[$tradeIndex]['legs'] === []) {
            $this->dissolveTrade($tradeIndex);
        }
    }

    public function dissolveTrade(int $tradeIndex): void
    {
        if (! isset($this->trades[$tradeIndex])) {
            return;
        }
        array_splice($this->trades, $tradeIndex, 1);
    }

    public function renameTrade(int $tradeIndex, string $name): void
    {
        if (! isset($this->trades[$tradeIndex])) {
            return;
        }
        $this->trades[$tradeIndex]['name'] = trim($name) === '' ? $this->defaultTradeName($tradeIndex) : trim($name);
    }

    public function backToUpload(): void
    {
        $this->step = 'upload';
        $this->parsedRows = [];
        $this->trades = [];
        $this->selectedRowIndexes = [];
    }

    public function import(ImportTradeDraftsAction $action): void
    {
        if ($this->trades === []) {
            return;
        }

        $drafts = [];
        foreach ($this->trades as $trade) {
            $legs = [];
            foreach ($trade['legs'] as $leg) {
                $row = $this->hydrateRow($this->parsedRows[$leg['row_index']]);
                $legs[] = new ImportLegDraft($row, Direction::from($leg['direction']));
            }
            $drafts[] = new ImportTradeDraft(name: $trade['name'], legs: $legs);
        }

        /** @var ImportBatchResult $result */
        $result = $action(
            drafts: $drafts,
            userId: auth()->id(),
            strategyVersionId: $this->strategyVersionId,
            tradingDate: CarbonImmutable::parse($this->tradingDate, 'Asia/Kolkata'),
            source: BrokerSource::KotakNeoPositions,
        );

        $this->resultBatchId = $result->batchId;
        $this->resultGroupCount = count($result->executionGroupIds);
        $this->resultExecutionCount = count($result->strategyExecutionIds);
        $this->resultLegCount = $result->tradeLegCount;
        $this->resultPnl = $this->totalPnl($drafts);
        $this->step = 'done';
    }

    // -----------------------------------------------------------------------
    // Render
    // -----------------------------------------------------------------------

    public function render()
    {
        return view('livewire.broker-import.broker-import-workflow', [
            'strategyVersions' => $this->loadStrategyVersionsForPicker(),
            'rowClusters'      => $this->clusterRows(),
            'assignedRowSet'   => $this->assignedRowIndexes(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * @return array<int, array{id: int, label: string}>
     */
    private function loadStrategyVersionsForPicker(): array
    {
        return StrategyVersion::query()
            ->whereHas('strategy', fn ($q) => $q->where('user_id', auth()->id()))
            ->with('strategy:id,name')
            ->orderByDesc('id')
            ->get()
            ->map(fn (StrategyVersion $v) => [
                'id'    => $v->id,
                'label' => sprintf('%s (v%d)', $v->strategy->name, $v->version_number),
            ])
            ->all();
    }

    /**
     * @return array<string, array<int, int>> cluster_key → row indexes
     */
    private function clusterRows(): array
    {
        $clusters = [];
        foreach ($this->parsedRows as $index => $row) {
            $key = $row['unparseable'] ? '__unparseable' : ($row['underlying'].' '.$row['expiry']);
            $clusters[$key][] = $index;
        }
        return $clusters;
    }

    /** @return array<int, int> */
    private function assignedRowIndexes(): array
    {
        $assigned = [];
        foreach ($this->trades as $trade) {
            foreach ($trade['legs'] as $leg) {
                $assigned[] = $leg['row_index'];
            }
        }
        return $assigned;
    }

    private function defaultTradeName(?int $atIndex = null): string
    {
        $n = $atIndex ?? count($this->trades) + 1;
        return "Trade #{$n}";
    }

    /** @param array<int, ImportTradeDraft> $drafts */
    private function totalPnl(array $drafts): string
    {
        $total = '0';
        foreach ($drafts as $draft) {
            $total = bcadd($total, $draft->netPnl(), 2);
        }
        return $total;
    }

    /** @return array<string, mixed> */
    private function serializeRow(NormalizedRow $row): array
    {
        return [
            'symbol_raw'         => $row->symbolRaw,
            'underlying'         => $row->underlying,
            'strike'             => $row->strike,
            'opt_type'           => $row->optType,
            'expiry'             => $row->expiry?->format('Y-m-d'),
            'exchange'           => $row->exchange,
            'product'            => $row->product,
            'buy_qty'            => $row->buyQty,
            'buy_avg_price'      => $row->buyAvgPrice,
            'sell_qty'           => $row->sellQty,
            'sell_avg_price'     => $row->sellAvgPrice,
            'realized_pnl'       => $row->realizedPnl,
            'status'             => $row->status,
            'unparseable'        => $row->unparseable,
            'unparseable_reason' => $row->unparseableReason,
        ];
    }

    /** @param array<string, mixed> $data */
    private function hydrateRow(array $data): NormalizedRow
    {
        return new NormalizedRow(
            symbolRaw: $data['symbol_raw'],
            underlying: $data['underlying'],
            strike: $data['strike'],
            optType: $data['opt_type'],
            expiry: $data['expiry'] ? CarbonImmutable::parse($data['expiry'], 'Asia/Kolkata') : null,
            exchange: $data['exchange'],
            product: $data['product'],
            buyQty: $data['buy_qty'],
            buyAvgPrice: $data['buy_avg_price'],
            sellQty: $data['sell_qty'],
            sellAvgPrice: $data['sell_avg_price'],
            realizedPnl: $data['realized_pnl'],
            status: $data['status'],
            unparseable: $data['unparseable'],
            unparseableReason: $data['unparseable_reason'],
        );
    }
}
