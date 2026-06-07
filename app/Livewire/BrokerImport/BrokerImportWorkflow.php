<?php

namespace App\Livewire\BrokerImport;

use App\Domain\BrokerImport\Actions\ImportTradeDraftsAction;
use App\Domain\BrokerImport\Decryption\Contracts\ContractNoteDecryptor;
use App\Domain\BrokerImport\DTOs\CarryForwardPosition;
use App\Domain\BrokerImport\DTOs\ImportBatchResult;
use App\Domain\BrokerImport\DTOs\ImportLegDraft;
use App\Domain\BrokerImport\DTOs\ImportTradeDraft;
use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Domain\BrokerImport\Enums\BrokerSource;
use App\Domain\BrokerImport\Exceptions\ContractNoteDecryptionException;
use App\Domain\BrokerImport\Exceptions\ContractNoteParseException;
use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerImport\Parsers\KotakNeoContractNoteParser;
use App\Domain\BrokerImport\Parsers\KotakNeoPositionsParser;
use App\Domain\BrokerImport\Services\FillAggregator;
use App\Domain\BrokerImport\Services\ImportDedupChecker;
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
    public string $uploadMode = 'csv';   // 'csv' (Positions) | 'pdf' (Contract note)
    public $csvFile = null;
    public string $tradingDate;
    public ?string $parserError = null;

    // --- Contract-note (PDF) upload state ----------------------------------
    public $pdfFile = null;
    // SECURITY: never persisted beyond the request that decrypts (see
    // parseContractNote + docs/IMP-2 §3). Bound deferred, cleared after use.
    public string $password = '';

    // BrokerSource value driving the import + downstream labels. Flips to the
    // contract-note source only when a PDF is parsed; CSV path stays default.
    public string $importSource = 'kotak_neo_positions';

    /** @var array<int, array{instrument: string, net_quantity: int, side: string}> */
    public array $carryForward = [];

    /** @var array<int, string> reconciliation discrepancies vs the broker's printed summary */
    public array $crossCheck = [];

    // --- Parsed payload (Livewire serializes these between requests) -------
    /** @var array<int, array<string, mixed>> */
    public array $parsedRows = [];

    // --- Compose step state ------------------------------------------------
    /** @var array<int, array{name: string, strategy_version_id: ?int, legs: array<int, array{row_index: int, direction: string}>}> */
    public array $trades = [];
    /** @var array<int, int> */
    public array $selectedRowIndexes = [];

    // --- Inline strategy creation (step 2) ---------------------------------
    // When set, identifies which trade card is currently in "create new
    // strategy" mode. Only one card can be in this state at a time.
    public ?int $creatingStrategyForTradeIndex = null;
    public string $newStrategyName = '';
    public ?string $importError = null;

    // --- Done step state ---------------------------------------------------
    public ?int $resultGroupCount = null;
    public ?int $resultExecutionCount = null;
    public ?int $resultLegCount = null;
    public ?string $resultBatchId = null;
    public ?string $resultPnl = null;

    public function mount(): void
    {
        $this->tradingDate = now()->format('Y-m-d');

        // Deep-link support: /admin/broker-import?mode=broker lands on the
        // "Fetch from broker" tab (the sidebar's Fetch link). csv/pdf accepted too.
        $mode = request()->query('mode');
        if (in_array($mode, ['csv', 'pdf', 'broker'], true)) {
            $this->uploadMode = $mode;
        }
    }

    // -----------------------------------------------------------------------
    // Step 1: upload
    // -----------------------------------------------------------------------

    public function parseAndContinue(KotakNeoPositionsParser $parser, ImportDedupChecker $dedup): void
    {
        $this->parserError = null;

        $this->validate([
            'csvFile'     => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'tradingDate' => ['required', 'date', 'before_or_equal:today'],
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

        $this->parsedRows = $this->markAndSerialize($rows, $tradingDate, $dedup);
        $this->importSource = BrokerSource::KotakNeoPositions->value;
        $this->carryForward = [];
        $this->trades = [];
        $this->selectedRowIndexes = [];
        $this->step = 'compose';
    }

    public function parseContractNote(
        ContractNoteDecryptor $decryptor,
        KotakNeoContractNoteParser $parser,
        FillAggregator $aggregator,
        ImportDedupChecker $dedup,
    ): void {
        $this->parserError = null;
        $this->carryForward = [];
        $this->crossCheck = [];

        $this->validate([
            'pdfFile'  => ['required', 'file', 'mimes:pdf', 'max:10240'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $text = $decryptor->extractText($this->pdfFile->getRealPath(), $this->password);
            $parsed = $parser->parse($text);
            $result = $aggregator->aggregate($parsed->fills, $parsed->summary);
        } catch (ContractNoteDecryptionException | ContractNoteParseException $e) {
            $this->parserError = $e->getMessage();

            return;
        } finally {
            // The password must never outlive the request that used it.
            $this->password = '';
        }

        if ($result->rows === []) {
            $this->parserError = $result->carryForward === []
                ? 'This contract note had no importable fills.'
                : 'This contract note has only carry-forward positions, which cannot be imported as closed trades.';

            return;
        }

        // Trade date is derived from the note (data-aware), not typed — resolve
        // it before computing dedup keys for the date-based discriminator.
        if ($result->rows[0]->openedAt !== null) {
            $this->tradingDate = $result->rows[0]->openedAt->format('Y-m-d');
        }

        $this->parsedRows = $this->markAndSerialize(
            $result->rows,
            CarbonImmutable::parse($this->tradingDate, 'Asia/Kolkata'),
            $dedup,
        );
        $this->carryForward = array_map(fn (CarryForwardPosition $cf) => [
            'instrument'   => $cf->instrument,
            'net_quantity' => $cf->netQuantity,
            'side'         => $cf->side->value,
        ], $result->carryForward);
        $this->crossCheck = $result->crossCheck;

        $this->importSource = BrokerSource::KotakNeoContractNote->value;
        $this->trades = [];
        $this->selectedRowIndexes = [];
        $this->step = 'compose';
    }

    /**
     * Automation path (SA-2b): pull the day's closed positions straight from
     * the connected broker as NormalizedRows — no CSV export/upload. They flow
     * into the same compose + dedup gate as a manual upload, so the trader
     * still composes and reflection stays human (auto-ingest only).
     */
    public function fetchFromBroker(
        BrokerExecutionFetcher $fetcher,
        BrokerSessionProvider $sessions,
        ImportDedupChecker $dedup,
    ): void {
        $this->parserError = null;

        $this->validate([
            'tradingDate' => ['required', 'date', 'before_or_equal:today'],
        ]);

        if (! $sessions->isConnected(auth()->id())) {
            $this->parserError = 'No connected broker. Connect a broker first — this needs a Trading API key (a Market Feeds key cannot read positions).';
            return;
        }

        $referenceDate = CarbonImmutable::parse($this->tradingDate, 'Asia/Kolkata');

        try {
            $rows = $fetcher->fetchClosedPositions(auth()->id(), $referenceDate);
        } catch (\Throwable $e) {
            $this->parserError = 'Broker fetch failed: '.$e->getMessage();
            return;
        }

        if ($rows === []) {
            $this->parserError = 'The broker returned no closed positions for '.$referenceDate->toDateString().'.';
            return;
        }

        $this->parsedRows = $this->markAndSerialize($rows, $referenceDate, $dedup);
        // Provenance comes from the active fetcher, not a hardcoded source — so a
        // Kotak fetch is labeled kotak_neo_positions, a SmartAPI fetch smartapi_positions.
        $this->importSource = $fetcher->source()->value;
        $this->carryForward = [];
        $this->crossCheck = [];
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

        // Filter out rows already assigned to another trade, or already
        // imported in a previous batch (the latter are never composable).
        $assignedRowIndexes = $this->assignedRowIndexes();
        $selected = array_values(array_filter(
            $selected,
            fn ($i) => ! in_array($i, $assignedRowIndexes, true)
                && empty($this->parsedRows[$i]['already_imported']),
        ));
        if ($selected === []) {
            return;
        }

        $legs = [];
        foreach ($selected as $rowIndex) {
            // Contract-note rows carry a known direction; CSV rows default to long.
            $direction = $this->parsedRows[$rowIndex]['direction'] ?? null;
            $legs[] = ['row_index' => $rowIndex, 'direction' => $direction ?: Direction::Long->value];
        }

        $this->trades[] = [
            'name'                => $this->defaultTradeName(),
            'strategy_version_id' => null,
            'legs'                => $legs,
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
            if ($row['unparseable'] || ! empty($row['already_imported']) || in_array($index, $assigned, true)) {
                continue;
            }
            $key = $row['underlying'].'|'.$row['expiry'].'|'.$row['strike'];
            $candidates[$key][$row['opt_type']] = $index;
        }

        foreach ($candidates as $key => $byOpt) {
            if (count($byOpt) === 2 && isset($byOpt['CALL'], $byOpt['PUT'])) {
                [, , $strike] = explode('|', $key);
                $this->trades[] = [
                    'name'                => "Synthetic {$strike}",
                    'strategy_version_id' => null,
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
        $this->cancelCreateStrategy();
    }

    public function renameTrade(int $tradeIndex, string $name): void
    {
        if (! isset($this->trades[$tradeIndex])) {
            return;
        }
        $this->trades[$tradeIndex]['name'] = trim($name) === '' ? $this->defaultTradeName($tradeIndex) : trim($name);
    }

    public function setTradeStrategy(int $tradeIndex, string $strategyVersionId): void
    {
        if (! isset($this->trades[$tradeIndex])) {
            return;
        }
        $this->trades[$tradeIndex]['strategy_version_id'] = $strategyVersionId === '' ? null : (int) $strategyVersionId;
        $this->importError = null;
    }

    public function openCreateStrategyForTrade(int $tradeIndex): void
    {
        if (! isset($this->trades[$tradeIndex])) {
            return;
        }
        $this->creatingStrategyForTradeIndex = $tradeIndex;
        $this->newStrategyName = '';
        $this->resetErrorBag('newStrategyName');
    }

    public function cancelCreateStrategy(): void
    {
        $this->creatingStrategyForTradeIndex = null;
        $this->newStrategyName = '';
        $this->resetErrorBag('newStrategyName');
    }

    public function createStrategyForTrade(): void
    {
        if ($this->creatingStrategyForTradeIndex === null) {
            return;
        }
        if (! isset($this->trades[$this->creatingStrategyForTradeIndex])) {
            $this->cancelCreateStrategy();
            return;
        }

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

        $this->trades[$this->creatingStrategyForTradeIndex]['strategy_version_id'] = $version->id;
        $this->cancelCreateStrategy();
    }

    public function backToUpload(): void
    {
        $this->step = 'upload';
        $this->parsedRows = [];
        $this->trades = [];
        $this->selectedRowIndexes = [];
        $this->carryForward = [];
        $this->crossCheck = [];
        $this->pdfFile = null;
        $this->password = '';
        $this->cancelCreateStrategy();
        $this->importError = null;
    }

    public function import(ImportTradeDraftsAction $action): void
    {
        $this->importError = null;

        if ($this->trades === []) {
            return;
        }

        foreach ($this->trades as $i => $trade) {
            if (empty($trade['strategy_version_id'])) {
                $this->importError = "Assign a strategy to every trade card before importing — '{$trade['name']}' is missing one.";
                return;
            }
        }

        $drafts = [];
        foreach ($this->trades as $trade) {
            $legs = [];
            foreach ($trade['legs'] as $leg) {
                $row = $this->hydrateRow($this->parsedRows[$leg['row_index']]);
                $legs[] = new ImportLegDraft($row, Direction::from($leg['direction']));
            }
            $drafts[] = new ImportTradeDraft(
                name: $trade['name'],
                legs: $legs,
                strategyVersionId: (int) $trade['strategy_version_id'],
            );
        }

        try {
            /** @var ImportBatchResult $result */
            $result = $action(
                drafts: $drafts,
                userId: auth()->id(),
                tradingDate: CarbonImmutable::parse($this->tradingDate, 'Asia/Kolkata'),
                source: BrokerSource::from($this->importSource),
            );
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // Backstop behind the compose-screen exclusion: a position in this
            // batch was already imported. Re-open the file to refresh which
            // rows are new.
            $this->importError = 'One or more of these positions were already imported. Re-upload the file to refresh which rows are new.';
            return;
        }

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
            'newRowCount'      => $this->newRowCount(),
            'brokerConnected'  => app(BrokerSessionProvider::class)->isConnected(auth()->id()),
        ]);
    }

    /** Parseable rows in this file that aren't already imported. */
    private function newRowCount(): int
    {
        return count(array_filter(
            $this->parsedRows,
            fn ($row) => empty($row['unparseable']) && empty($row['already_imported']),
        ));
    }

    /**
     * Serialize rows for the compose screen, flagging which positions already
     * exist for this user so they render greyed-out and uncomposable.
     *
     * @param  array<int, NormalizedRow>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function markAndSerialize(array $rows, CarbonImmutable $tradingDate, ImportDedupChecker $dedup): array
    {
        $keys = [];
        foreach ($rows as $i => $row) {
            $keys[$i] = $row->isParseable() ? $dedup->keyForRow($row, $tradingDate) : null;
        }

        $existing = array_flip($dedup->existingKeys(auth()->id(), array_values(array_filter($keys))));

        $serialized = [];
        foreach ($rows as $i => $row) {
            $alreadyImported = $keys[$i] !== null && isset($existing[$keys[$i]]);
            $serialized[] = $this->serializeRow($row, $alreadyImported);
        }

        return $serialized;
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
    private function serializeRow(NormalizedRow $row, bool $alreadyImported = false): array
    {
        return [
            'already_imported'   => $alreadyImported,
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
            'opened_at'          => $row->openedAt?->toIso8601String(),
            'closed_at'          => $row->closedAt?->toIso8601String(),
            'direction'          => $row->direction?->value,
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
            openedAt: ! empty($data['opened_at']) ? CarbonImmutable::parse($data['opened_at']) : null,
            closedAt: ! empty($data['closed_at']) ? CarbonImmutable::parse($data['closed_at']) : null,
            direction: ! empty($data['direction']) ? Direction::from($data['direction']) : null,
        );
    }
}
