<?php

namespace App\Domain\MarketData\Onboard;

use App\Domain\MarketData\Sessions\SessionCatalog;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\ControlCenter\MarketUniverseService;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Product;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\CanonicalKeyBuilder;
use App\Domain\MarketData\Identity\Services\PrimaryIdentityEnsurer;
use App\Domain\MarketData\MarketServices\StorageEstimator;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Employee onboard path: ticks → identity + collection_policies.
 * Providers stay internal. Current month is a role over dated instruments — never a `front` row.
 *
 * @see docs/api-work/MARKET_ONBOARD_PAGE.md
 */
final class MarketOnboardService
{
    /** CE+PE legs on a typical full board — the estimator's stand-in for "all strikes". */
    private const FULL_CHAIN_LEGS = 160;

    /**
     * Fact types the onboard wizard can express, and therefore the only ones it may switch off.
     * Anything else (today: `quotes`) is managed from the collecting list's Stop/Resume and must
     * survive an edit untouched.
     */
    private const WIZARD_MANAGED_FACTS = ['bars', 'option_chain'];

    public function __construct(
        private readonly CanonicalKeyBuilder $keys,
        private readonly MarketUniverseService $optionUniverse,
        private readonly StorageEstimator $estimator,
        private readonly PrimaryIdentityEnsurer $primaryIdentities,
    ) {}

    /**
     * Estimate impact without writing.
     *
     * @return array{summary: string, estimated_rows_per_day: int, estimated_bytes_per_day: int,
     *     requires_budget_ack: bool, packages: list<string>, request: array<string, mixed>}
     */
    public function propose(MarketOnboardRequest $request): array
    {
        $this->assertValid($request);

        $packages = $this->packageLabels($request);
        $instrumentCount = 0;
        if ($request->cash || $request->index || $request->continuous) {
            $instrumentCount += 1;
        }
        if ($request->futuresCurrentMonth || $request->futureExpiries !== []) {
            $instrumentCount += max(1, count($request->futureExpiries) + ($request->futuresCurrentMonth ? 1 : 0));
        }
        if ($request->wantsOptions()) {
            // Chain capture is product-scoped; estimator uses instrument count as a proxy for board size.
            $instrumentCount += $this->optionLegEstimate($request);
        }

        $sessionMinutes = $request->venue === 'MCX' ? 750 : 375;
        $rows = 0;
        $bytes = 0;

        if ($request->cash || $request->index || $request->continuous || $request->futuresCurrentMonth || $request->futureExpiries !== []) {
            $barsCount = max(1, ($request->cash || $request->index || $request->continuous ? 1 : 0)
                + count($request->futureExpiries)
                + ($request->futuresCurrentMonth ? 1 : 0));
            $est = $this->estimator->forPolicy(
                (object) ['is_active' => true, 'fact_type' => 'bars', 'granularity' => 'm1', 'cadence_seconds' => 60],
                $barsCount,
                $sessionMinutes,
            );
            $rows += $est['rows'];
            $bytes += $est['bytes'];
        }
        if ($request->wantsOptions()) {
            $est = $this->estimator->forPolicy(
                (object) ['is_active' => true, 'fact_type' => 'quotes', 'granularity' => null, 'cadence_seconds' => 60],
                $this->optionLegEstimate($request),
                $sessionMinutes,
            );
            $rows += $est['rows'];
            $bytes += $est['bytes'];
        }

        $budget = (int) config('marketdata.control_center.daily_row_budget', 12_000_000);
        $requiresBudget = $request->requiresBudgetAck() || $rows > (int) ($budget * 0.85);

        return [
            'summary' => $request->displayName.': '.implode(', ', $packages),
            'estimated_rows_per_day' => $rows,
            'estimated_bytes_per_day' => $bytes,
            'requires_budget_ack' => $requiresBudget,
            'packages' => $packages,
            'request' => $request->toArray(),
        ];
    }

    /**
     * Apply identity + policies. Idempotent.
     *
     * @return array{asset_id: int, packages_enabled: list<string>, policy_ids: list<int>}
     */
    public function apply(MarketOnboardRequest $request, int $userId, ?string $reason = null): array
    {
        $this->assertValid($request);

        return DB::transaction(function () use ($request, $userId, $reason) {
            $venue = $this->ensureVenue($request->venue);
            $schedule = $this->ensureSchedule($venue, $request);
            $asset = $this->ensureAsset($request);
            $policyIds = [];
            $packages = [];

            // Every onboarded underlying gets a durable TG identity (index / equity / continuous),
            // even when only futures or options are ticked — other tables join on this id.
            $identity = $this->primaryIdentities->ensure($asset, $venue, $schedule, $request->displayName);
            if ($identity !== null && in_array($identity->kind, [Instrument::KIND_INDEX, Instrument::KIND_SPOT, Instrument::KIND_EQUITY], true)) {
                $this->mapSmartApiCashOrIndex(
                    $identity,
                    $request,
                    $identity->kind === Instrument::KIND_EQUITY ? 'EQ' : 'INDEX',
                );
            }

            $historyDays = $request->spotHistoryMode === 'backfill'
                ? $request->backfillYears * 365
                : null;
            $backfill = $request->spotHistoryMode === 'backfill';

            if ($request->cash) {
                $product = $this->ensureProduct($venue, $schedule, $asset, $request->symbol.'_CASH', $request->displayName.' Cash', 'cash');
                $instrument = $this->ensureSeriesInstrument($asset, $product, $schedule, Instrument::KIND_EQUITY, $request);
                $this->mapSmartApiCashOrIndex($instrument, $request, 'EQ');
                $policyIds[] = $this->ensureBarsPolicy($product->id, $historyDays, $backfill, $userId, $reason);
                $this->ensureWatchSet($instrument, $backfill ? $request->backfillYears : 1);
                $packages[] = 'Cash';
            }

            if ($request->index) {
                $product = $this->ensureProduct($venue, $schedule, $asset, $request->symbol.'_IDX', $request->displayName.' Index', 'index');
                $instrument = $this->ensureSeriesInstrument($asset, $product, $schedule, Instrument::KIND_INDEX, $request);
                $this->mapSmartApiCashOrIndex($instrument, $request, 'INDEX');
                $this->mapFyersIndex($instrument, $request);
                $policyIds[] = $this->ensureBarsPolicy($product->id, $historyDays, $backfill, $userId, $reason);
                $this->ensureWatchSet($instrument, $backfill ? $request->backfillYears : 1);
                $packages[] = 'Index';
            }

            // A continuous series is NOT onboardable. It is a derived analytical projection over
            // dated contracts, not an instrument and not a storage destination — see migration
            // 2026_07_29_110000. Onboarding one previously minted a `*_CONT` product plus a
            // continuous_future instrument that borrowed the front contract's provider token, so
            // the "series" silently changed contract at every roll. Ticking the box now onboards
            // the dated futures instead; the front-month role is resolved at read time by
            // MarketServices\FrontMonthResolver.
            if ($request->continuous) {
                $packages[] = 'Continuous (not created — resolved from dated futures at read time)';
            }

            if ($request->futuresCurrentMonth || $request->futureExpiries !== []) {
                $futProduct = $this->ensureProduct($venue, $schedule, $asset, $request->symbol.'_FUT', $request->displayName.' Futures', 'future');
                $expiries = $request->futureExpiries;
                if ($request->futuresCurrentMonth) {
                    $front = $this->nearestFutureExpiry($request->symbol, $request->venue);
                    if ($front !== null && ! in_array($front, $expiries, true)) {
                        $expiries[] = $front;
                    }
                }
                sort($expiries);
                foreach ($expiries as $expiry) {
                    $this->ensureFutureInstrument($asset, $futProduct, $schedule, $request, $expiry);
                }
                $selector = [
                    'futures_contracts' => [
                        'current_month_role' => $request->futuresCurrentMonth,
                        'expiries' => array_values($expiries),
                    ],
                ];
                $policyIds[] = $this->ensureBarsPolicy($futProduct->id, null, false, $userId, $reason, $selector, prospective: true);
                foreach ($expiries as $expiry) {
                    $inst = Instrument::query()
                        ->where('product_id', $futProduct->id)
                        ->whereDate('expiry_date', $expiry)
                        ->first();
                    if ($inst) {
                        $this->ensureWatchSet($inst, 1);
                    }
                }
                if ($request->futuresCurrentMonth) {
                    $packages[] = 'Futures · Current month';
                }
                foreach ($request->futureExpiries as $expiry) {
                    $packages[] = 'Futures · '.CarbonImmutable::parse($expiry)->format('M Y');
                }
            }

            if ($request->wantsOptions()) {
                $capture = $this->optionCaptureSpec($request);
                $ensured = $this->optionUniverse->ensureOptionMarket($capture, enabled: true);
                $policyIds[] = (int) DB::table('collection_policies')
                    ->where('scope_type', 'product')
                    ->where('scope_id', $ensured['product_id'])
                    ->where('fact_type', 'option_chain')
                    ->value('id');

                DB::table('collection_policies')
                    ->where('scope_type', 'product')
                    ->where('scope_id', $ensured['product_id'])
                    ->where('fact_type', 'option_chain')
                    ->update([
                        'selector' => json_encode([
                            'capture' => $capture,
                            'strike_mode' => $request->strikeMode,
                            'atm_band' => $request->strikeCount,
                            'expiry_mode' => $capture['expiry_mode'],
                            'current_month' => $request->optionsCurrentMonth,
                            'expiries' => $request->optionExpiries,
                            'expiry_scopes' => $capture['expiry_scopes'],
                        ]),
                        'is_active' => true,
                        'live_enabled' => true,
                        'backfill_enabled' => false,
                        'is_prospective_only' => true,
                        'updated_at' => now(),
                    ]);

                if ($request->optionsCurrentMonth) {
                    $packages[] = 'Options · Current month';
                }
                foreach ($request->optionExpiries as $expiry) {
                    $packages[] = 'Options · '.CarbonImmutable::parse($expiry)->format('d M Y');
                }
            }

            $policyIds = array_values(array_filter($policyIds));

            if ($request->replaceExisting) {
                $this->deactivateUnselected($asset->id, $venue->id, $policyIds, $userId, $reason);
            }

            DB::table('policy_changes')->insert([
                'scope_type' => 'asset',
                'scope_id' => $asset->id,
                'summary' => ($request->replaceExisting ? 'Update ' : 'Onboard ')
                    .$request->displayName.': '.implode(', ', array_unique($packages)),
                'before' => json_encode([]),
                'after' => json_encode(['request' => $request->toArray(), 'packages' => $packages]),
                'rows_before' => 0,
                'rows_after' => 0,
                'warnings' => null,
                'reason' => $reason ?? 'Market onboard',
                'applied_by' => $userId,
                'applied_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'asset_id' => $asset->id,
                'packages_enabled' => array_values(array_unique($packages)),
                'policy_ids' => $policyIds,
            ];
        });
    }

    /**
     * What is collected for this instrument today, in the same shape the wizard posts back.
     *
     * This is what makes the onboard form editable: the page can only honestly claim "what you see
     * is what will be collected" if it can first show what IS collected. Returns null when nothing
     * is on, i.e. this is a fresh onboard rather than an edit.
     *
     * @return array<string, mixed>|null
     */
    public function currentSelection(string $symbol, string $venue): ?array
    {
        $rows = DB::table('collection_policies as cp')
            ->join('products as p', fn ($j) => $j->on('p.id', '=', 'cp.scope_id')->where('cp.scope_type', '=', 'product'))
            ->join('underlyings as u', 'u.id', '=', 'p.underlying_id')
            ->join('exchanges as e', 'e.id', '=', 'p.exchange_id')
            ->where('u.symbol', strtoupper($symbol))
            ->where('e.code', strtoupper($venue))
            ->where('cp.is_active', true)
            ->get(['cp.fact_type', 'cp.selector', 'cp.backfill_enabled', 'cp.history_depth_days', 'p.kind']);

        if ($rows->isEmpty()) {
            return null;
        }

        $picks = [
            'cash' => false,
            'index' => false,
            'continuous' => false,
            'futures_current_month' => false,
            'future_expiries' => [],
            'options_current_month' => false,
            'option_expiries' => [],
            'option_expiry_scopes' => [],
            'options_roll_mode' => 'monthly',
            'options_quarterly' => false,
            'quarterly_band' => 20,
            'options_monthly' => false,
            'monthly_band' => 20,
            'spot_history_mode' => 'forward',
            'backfill_years' => 5,
        ];

        foreach ($rows as $row) {
            $selector = json_decode((string) $row->selector, true) ?: [];

            if ($row->fact_type === 'option_chain') {
                $capture = $selector['capture'] ?? [];
                $scopes = $capture['expiry_scopes'] ?? [];
                $picks['options_current_month'] = (bool) ($capture['current_month'] ?? false);
                $picks['options_roll_mode'] = ($capture['expiry_mode'] ?? '') === 'next' ? 'next' : 'monthly';
                $picks['option_expiry_scopes'] = array_values($scopes);
                $picks['options_quarterly'] = (bool) (($capture['quarterly'] ?? [])['on'] ?? false);
                $picks['quarterly_band'] = (int) (($capture['quarterly'] ?? [])['atm_band'] ?? 20);
                $picks['options_monthly'] = (bool) (($capture['monthly'] ?? [])['on'] ?? false);
                $picks['monthly_band'] = (int) (($capture['monthly'] ?? [])['atm_band'] ?? 20);
                $picks['option_expiries'] = $picks['options_current_month']
                    ? array_values((array) ($capture['expiries'] ?? []))
                    : array_values(array_filter(array_column($scopes, 'date')));

                continue;
            }

            match ((string) $row->kind) {
                'cash' => $picks['cash'] = true,
                'index' => $picks['index'] = true,
                'continuous_future' => $picks['continuous'] = true,
                'future' => $picks = $this->mergeFutures($picks, $selector),
                default => null,
            };

            if (in_array((string) $row->kind, ['cash', 'index', 'continuous_future'], true) && $row->backfill_enabled) {
                $picks['spot_history_mode'] = 'backfill';
                // Round-trip the actual depth. The old `> 365 ? 5 : 1` collapsed every choice into
                // two, so re-opening a 3-year selection showed 5 and saving it silently widened
                // the request from 3 years to 5.
                $picks['backfill_years'] = max(1, min(5, (int) round(((int) $row->history_depth_days) / 365)));
            }
        }

        return $picks;
    }

    /**
     * @param  array<string, mixed>  $picks
     * @param  array<string, mixed>  $selector
     * @return array<string, mixed>
     */
    private function mergeFutures(array $picks, array $selector): array
    {
        // A futures PRODUCT carries several policies — bars holds the contract selection, quotes
        // holds none (selector NULL). This is dispatched on product kind, so both arrive here, and
        // blindly assigning let the selector-less sibling erase the real selection: whichever row
        // the query returned last won. That silently unticked "Front month, rolling" on a form
        // whose saved policy had current_month_role: true, and saving from it would have stopped
        // the futures policy the form failed to show.
        $fut = $selector['futures_contracts'] ?? null;
        if (! is_array($fut)) {
            return $picks;
        }

        $picks['futures_current_month'] = (bool) ($fut['current_month_role'] ?? false);
        $picks['future_expiries'] = array_values((array) ($fut['expiries'] ?? []));

        return $picks;
    }

    /**
     * Turn off every package for this instrument that the request did NOT ask for.
     *
     * Only runs for an edit (`replace_existing`), never a plain onboard — otherwise onboarding
     * options on an instrument that already collects cash would silently stop the cash.
     *
     * Deactivate, never delete: identical to the Stop button, so history survives an edit.
     *
     * @param  list<int>  $keepPolicyIds
     */
    private function deactivateUnselected(int $underlyingId, int $exchangeId, array $keepPolicyIds, int $userId, ?string $reason): void
    {
        $stale = DB::table('collection_policies as cp')
            ->join('products as p', fn ($j) => $j->on('p.id', '=', 'cp.scope_id')->where('cp.scope_type', '=', 'product'))
            ->where('p.underlying_id', $underlyingId)
            ->where('p.exchange_id', $exchangeId)
            ->where('cp.is_active', true)
            // Only facts this wizard can actually produce. It offers price history, futures and
            // option chains — it has no quotes control at all, so treating an unlisted quotes
            // policy as "deselected" stopped it on EVERY save, with no way for the operator to
            // keep it. Quotes is the sole source of open interest (the candle API carries none),
            // and OI cannot be backfilled, so each save silently destroyed unrecoverable data.
            // A fact the wizard cannot express is a fact it must not touch.
            ->whereIn('cp.fact_type', self::WIZARD_MANAGED_FACTS)
            ->whereNotIn('cp.id', $keepPolicyIds === [] ? [0] : $keepPolicyIds)
            ->pluck('cp.id')
            ->all();

        foreach ($stale as $policyId) {
            $this->setPackageCollecting((int) $policyId, false, $userId, $reason ?? 'Removed while editing — history kept');
        }
    }

    /**
     * Stop or resume a product-scoped policy without deleting history.
     */
    public function setPackageCollecting(int $policyId, bool $enabled, int $userId, ?string $reason = null): void
    {
        $policy = DB::table('collection_policies')->where('id', $policyId)->first();
        if ($policy === null) {
            throw new InvalidArgumentException("Unknown collection policy #{$policyId}");
        }

        DB::table('collection_policies')->where('id', $policyId)->update([
            'is_active' => $enabled,
            'live_enabled' => $enabled,
            'updated_at' => now(),
        ]);

        DB::table('policy_changes')->insert([
            'scope_type' => $policy->scope_type,
            'scope_id' => $policy->scope_id,
            'summary' => ($enabled ? 'Resume' : 'Stop').' '.$policy->fact_type.' #'.$policyId.' — history kept',
            'before' => json_encode(['is_active' => (bool) $policy->is_active, 'live_enabled' => (bool) ($policy->live_enabled ?? true)]),
            'after' => json_encode(['is_active' => $enabled, 'live_enabled' => $enabled]),
            'rows_before' => 0,
            'rows_after' => 0,
            'warnings' => null,
            'reason' => $reason ?? ($enabled ? 'Resume collecting' : 'Stop collecting — history kept'),
            'applied_by' => $userId,
            'applied_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Legs captured per cycle across every collected expiry.
     *
     * Each expiry carries its own scope, so a board of "current month full, next two narrow" is
     * estimated as the sum of its parts rather than one blanket figure.
     */
    private function optionLegEstimate(MarketOnboardRequest $request): int
    {
        $scopes = $request->optionExpiryScopes;
        if ($scopes === []) {
            return $request->strikeMode === 'full_chain'
                ? self::FULL_CHAIN_LEGS
                : max(1, $request->strikeCount) * 2;
        }

        $legs = 0;
        foreach ($scopes as $scope) {
            $legs += $scope->estimatedLegs(self::FULL_CHAIN_LEGS);
        }
        if ($request->optionsQuarterly) {  // up to two quarterly expiries (the quarter's last month), each ATM ±N
            $legs += 2 * (2 * $request->quarterlyBand + 1) * 2;
        }
        if ($request->optionsMonthly) {  // this month's and next month's monthly, each ATM ±N
            $legs += 2 * (2 * $request->monthlyBand + 1) * 2;
        }

        return max(1, $legs);
    }

    /**
     * The capture spec that live option-chain acquisition actually reads.
     *
     * `session` and `fut` are load-bearing, not decoration: {@see ActiveCollectionCatalog} skips
     * any policy with an empty `session`, and `atmReference()` destructures `fut` to find the
     * ATM strike. Writing null for either (as this did before 2026-08-03) produced a policy that
     * reported ON in the UI while capturing nothing at all.
     *
     * @return array<string, mixed>
     */
    private function optionCaptureSpec(MarketOnboardRequest $request): array
    {
        [$optSegment, $futSegment, $futType, $session] = $this->derivativeRouting($request);

        $rolling = $request->optionsCurrentMonth;
        $scopes = array_map(fn (OptionExpiryScope $s) => $s->toArray(), $request->optionExpiryScopes);

        return [
            'name' => $request->symbol,
            'opt' => $optSegment,
            'fut' => [$futSegment, $futType],
            'session' => $session,
            'expiry_mode' => $rolling
                ? ($request->optionsRollMode === 'next' ? 'next' : 'monthly_pinned')
                : 'fixed',
            'expiry_count' => max(1, count($scopes)),
            'expiry_scopes' => $scopes,
            'strike_mode' => $request->strikeMode,
            'atm_band' => $request->strikeCount,
            'expiries' => $request->optionExpiries,
            'current_month' => $rolling,
            'quarterly' => ['on' => $request->optionsQuarterly, 'atm_band' => $request->quarterlyBand],
            'monthly' => ['on' => $request->optionsMonthly, 'atm_band' => $request->monthlyBand],
        ];
    }

    /**
     * Where this underlying's derivatives live, and which scheduled capture run owns it.
     *
     * Sessions mirror `config/marketdata.php` `capture.underlyings` so an onboarded instrument
     * joins an existing scheduled run rather than needing a new one.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function derivativeRouting(MarketOnboardRequest $request): array
    {
        if ($request->venue === 'MCX') {
            return ['mcx_fo', 'mcx_fo', 'FUTCOM', 'mcx'];
        }

        if ($request->venue === 'BSE') {
            return ['bse_fo', 'bse_fo', 'IF', 'nse'];
        }

        return $request->marketType === CatalogueSuggestion::TYPE_INDEX
            ? ['nse_fo', 'nse_fo', 'FUTIDX', 'nse']
            : ['nse_fo', 'nse_fo', 'FUTSTK', 'nse_stk'];
    }

    private function assertValid(MarketOnboardRequest $request): void
    {
        if ($request->symbol === '') {
            throw new InvalidArgumentException('Symbol is required.');
        }
        if (! $request->wantsAnyPackage()) {
            throw new InvalidArgumentException('Tick at least one package to onboard.');
        }
        if ($request->marketType === CatalogueSuggestion::TYPE_COMMODITY && $request->cash) {
            throw new InvalidArgumentException('Commodities have no cash package.');
        }
        if ($request->cash && $request->index) {
            // Allowed only if somehow both — but equity vs index are separate markets; reject combo on one request.
            throw new InvalidArgumentException('Cash and Index are separate packages for different market types — pick one series.');
        }
    }

    /** @return list<string> */
    private function packageLabels(MarketOnboardRequest $request): array
    {
        $labels = [];
        if ($request->cash) {
            $labels[] = 'Cash';
        }
        if ($request->index) {
            $labels[] = 'Index';
        }
        if ($request->continuous) {
            $labels[] = 'Continuous';
        }
        if ($request->futuresCurrentMonth) {
            $labels[] = 'Futures · Current month';
        }
        if ($request->optionsQuarterly && $request->wantsOptions()) {
            $labels[] = "Options · Quarterly ATM ±{$request->quarterlyBand}";
        }
        if ($request->optionsMonthly && $request->wantsOptions()) {
            $labels[] = "Options · Monthly ATM ±{$request->monthlyBand}";
        }
        foreach ($request->futureExpiries as $d) {
            $labels[] = 'Futures · '.CarbonImmutable::parse($d)->format('M Y');
        }
        if ($request->optionsCurrentMonth) {
            $labels[] = 'Options · Current month ('.$request->strikeMode.')';
        }
        foreach ($request->optionExpiries as $d) {
            $labels[] = 'Options · '.CarbonImmutable::parse($d)->format('d M Y');
        }

        return $labels;
    }

    private function ensureVenue(string $code): Exchange
    {
        return Exchange::query()->firstOrCreate(
            ['code' => $code],
            [
                'name' => $code,
                'country' => 'IN',
                'timezone' => 'Asia/Kolkata',
                'currency' => 'INR',
                'market_group' => 'india',
                'is_active' => true,
            ],
        );
    }

    private function ensureSchedule(Exchange $venue, MarketOnboardRequest $request): ExchangeSegment
    {
        $code = match ($request->marketType) {
            CatalogueSuggestion::TYPE_COMMODITY => 'MCX_FO',
            CatalogueSuggestion::TYPE_INDEX => $request->index && ! $request->futuresCurrentMonth && $request->futureExpiries === [] && ! $request->wantsOptions()
                ? 'NSE_IDX'
                : 'NSE_FO',
            default => ($request->cash && ! $request->futuresCurrentMonth && $request->futureExpiries === [] && ! $request->wantsOptions())
                ? 'NSE_CM'
                : 'NSE_FO',
        };
        if ($venue->code === 'MCX') {
            $code = 'MCX_FO';
        }

        return ExchangeSegment::query()->firstOrCreate(
            ['code' => $code],
            [
                'exchange_id' => $venue->id,
                'name' => $code,
                'kind' => str_ends_with($code, '_CM') || str_ends_with($code, '_IDX') ? 'cash' : 'derivatives',
                'session_open' => SessionCatalog::marketHours($venue->code === 'MCX' ? 'mcx' : 'nse')['open'],  // doc 75
                'session_close' => SessionCatalog::marketHours($venue->code === 'MCX' ? 'mcx' : 'nse')['close'],
                'is_active' => true,
            ],
        );
    }

    private function ensureAsset(MarketOnboardRequest $request): Underlying
    {
        $class = match ($request->marketType) {
            CatalogueSuggestion::TYPE_COMMODITY => 'commodity',
            CatalogueSuggestion::TYPE_INDEX => 'index',
            CatalogueSuggestion::TYPE_FOREX => 'currency',
            CatalogueSuggestion::TYPE_CRYPTO => 'crypto',
            default => 'equity',
        };

        $asset = Underlying::query()->firstOrNew([
            'symbol' => $request->symbol,
            'asset_class' => $class,
        ]);
        $asset->fill(['name' => $request->displayName, 'is_active' => true])->save();

        return $asset;
    }

    private function ensureProduct(
        Exchange $venue,
        ExchangeSegment $schedule,
        Underlying $asset,
        string $code,
        string $name,
        string $kind,
    ): Product {
        $product = Product::query()->firstOrNew([
            'exchange_id' => $venue->id,
            'code' => $code,
        ]);
        $product->fill([
            'underlying_id' => $asset->id,
            'exchange_segment_id' => $schedule->id,
            'name' => $name,
            'kind' => $kind,
            'quote_currency' => 'INR',
            'is_active' => true,
        ])->save();

        DB::table('product_capabilities')->insertOrIgnore([
            ['product_id' => $product->id, 'capability' => 'bars'],
        ]);

        return $product;
    }

    private function ensureSeriesInstrument(
        Underlying $asset,
        Product $product,
        ExchangeSegment $schedule,
        string $kind,
        MarketOnboardRequest $request,
    ): Instrument {
        $key = $this->keys->forKind($request->venue, $request->symbol, $kind);
        $instrument = Instrument::query()->firstOrNew(['canonical_key' => $key]);
        $instrument->fill([
            'underlying_id' => $asset->id,
            'product_id' => $product->id,
            'exchange_segment_id' => $schedule->id,
            'kind' => $kind,
            'symbol' => $kind === Instrument::KIND_CONTINUOUS_FUTURE ? $request->symbol.'!1' : $request->symbol,
            'display_name' => $request->displayName.($kind === Instrument::KIND_CONTINUOUS_FUTURE ? ' Continuous' : ''),
            'roll_rule' => $kind === Instrument::KIND_CONTINUOUS_FUTURE ? 'provider_native' : null,
            'is_active' => true,
            'first_seen' => $instrument->first_seen ?? now()->toDateString(),
            'last_seen' => now()->toDateString(),
        ])->save();

        DB::table('instrument_capabilities')->insertOrIgnore([
            ['instrument_id' => $instrument->id, 'capability' => 'bars'],
        ]);

        return $instrument;
    }

    private function ensureFutureInstrument(
        Underlying $asset,
        Product $product,
        ExchangeSegment $schedule,
        MarketOnboardRequest $request,
        string $expiry,
    ): Instrument {
        $key = $this->keys->future($request->venue, $request->symbol, $expiry);
        $row = InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where('name', $request->symbol)
            ->whereIn('instrument_type', ['FUTSTK', 'FUTIDX', 'FUTCOM', 'FUTCUR'])
            ->whereDate('expiry_date', $expiry)
            ->first();

        $parentId = $this->primaryIdentities->parentIdFor($asset, Instrument::KIND_FUTURE, $expiry);

        $instrument = Instrument::query()->firstOrNew(['canonical_key' => $key]);
        $instrument->fill([
            'underlying_id' => $asset->id,
            'product_id' => $product->id,
            'exchange_segment_id' => $schedule->id,
            'kind' => Instrument::KIND_FUTURE,
            'symbol' => $row?->symbol ?? ($request->symbol.$expiry),
            'display_name' => $request->displayName.' '.CarbonImmutable::parse($expiry)->format('M Y').' FUT',
            'expiry_date' => $expiry,
            'lot_size' => $row?->lot_size,
            'settles_against_instrument_id' => $parentId,
            'is_active' => true,
            'first_seen' => $instrument->first_seen ?? now()->toDateString(),
            'last_seen' => now()->toDateString(),
        ])->save();

        DB::table('instrument_capabilities')->insertOrIgnore([
            ['instrument_id' => $instrument->id, 'capability' => 'bars'],
        ]);

        if ($row !== null) {
            $this->mapToken($instrument, $row);
        }

        return $instrument;
    }

    private function mapSmartApiCashOrIndex(Instrument $instrument, MarketOnboardRequest $request, string $prefer): void
    {
        $q = InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where(function ($w) use ($request, $prefer) {
                $w->where('name', $request->symbol)
                    ->orWhere('symbol', $request->symbol)
                    ->orWhere('symbol', $request->symbol.'-EQ');
                if ($prefer === 'INDEX') {
                    // SmartAPI names some indices with a space ('INDIA VIX') where our symbol and Fyers have none
                    // ('INDIAVIX'); owner 6 Dec 2026: India VIX must be collected — compare without spaces.
                    $w->orWhereRaw("REPLACE(UPPER(name), ' ', '') = ?", [strtoupper($request->symbol)]);
                }
            })
            ->whereNull('expiry_date');

        if ($prefer === 'EQ') {
            $q->where(function ($w) {
                $w->where('instrument_type', 'EQ')->orWhere('symbol', 'like', '%-EQ');
            });
        }
        if ($prefer === 'INDEX') {
            // SmartAPI lists an index twice: the real index (AMXIDX, e.g. 99926037 FINNIFTY) and an untyped row with the
            // same name (26037). The untyped one was picked for FINNIFTY / MIDCPNIFTY (23 Nov) — the index row first.
            $q->orderByRaw("CASE WHEN instrument_type IN ('AMXIDX', 'INDEX') THEN 0 ELSE 1 END");
        }

        $row = $q->first();
        if ($row) {
            $this->mapToken($instrument, $row);
        }
    }

    /**
     * The index's Fyers symbol (NSE:NIFTYBANK-INDEX …) — Fyers is the bars fallback when SmartAPI refuses; an index with
     * no Fyers mapping had no fallback at all (23 Nov, doc 17). A token held by another instrument is never taken.
     */
    private function mapFyersIndex(Instrument $instrument, MarketOnboardRequest $request): void
    {
        $row = InstrumentMaster::query()
            ->where('source', 'fyers')
            ->where('name', $request->symbol)
            ->whereNull('expiry_date')
            ->where('symbol', 'like', '%-INDEX')
            ->first();
        if ($row === null) {
            return;
        }
        $claimant = DB::table('provider_instrument_map')->where('provider', 'fyers')
            ->where('provider_token', (string) $row->instrument_token)->value('instrument_id');
        if ($claimant !== null && (int) $claimant !== (int) $instrument->id) {
            return;
        }
        DB::table('provider_instrument_map')->updateOrInsert(
            ['provider' => 'fyers', 'instrument_id' => $instrument->id],
            ['provider_token' => (string) $row->instrument_token, 'provider_symbol' => $row->symbol,
                'provider_segment' => $row->exchange, 'parent_tg_id' => $this->primaryIdentities->parentTgIdForInstrument($instrument),
                'is_active' => true, 'last_verified_at' => now(), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    private function mapSmartApiContinuous(Instrument $instrument, MarketOnboardRequest $request): void
    {
        // Continuous owns no dated token ideally; map nearest future token only if unclaimed — optional.
        $front = $this->nearestFutureExpiry($request->symbol, $request->venue);
        if ($front === null) {
            return;
        }
        $row = InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where('name', $request->symbol)
            ->whereIn('instrument_type', ['FUTCOM', 'FUTIDX', 'FUTSTK'])
            ->whereDate('expiry_date', $front)
            ->first();
        // Do not steal dated future tokens for continuous (FuturesIdentityRegistrar conflict rule).
        unset($row, $instrument);
    }

    private function mapToken(Instrument $instrument, InstrumentMaster $row): void
    {
        $claimant = DB::table('provider_instrument_map')
            ->where('provider', 'smartapi')
            ->where('provider_token', (string) $row->instrument_token)
            ->value('instrument_id');

        if ($claimant !== null && (int) $claimant !== (int) $instrument->id) {
            return;
        }

        DB::table('provider_instrument_map')->updateOrInsert(
            ['provider' => 'smartapi', 'instrument_id' => $instrument->id],
            [
                'provider_token' => (string) $row->instrument_token,
                'provider_symbol' => $row->symbol,
                'provider_segment' => $row->exchange,
                'parent_tg_id' => $this->primaryIdentities->parentTgIdForInstrument($instrument),
                'is_active' => true,
                'last_verified_at' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    private function nearestFutureExpiry(string $symbol, string $venue): ?string
    {
        $types = $venue === 'MCX' ? ['FUTCOM'] : ['FUTSTK', 'FUTIDX', 'FUTCOM', 'FUTCUR'];

        $row = InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where('name', $symbol)
            ->whereIn('instrument_type', $types)
            ->whereDate('expiry_date', '>=', now()->toDateString())
            ->orderBy('expiry_date')
            ->first();

        return $row?->expiry_date?->toDateString();
    }

    /**
     * @param  array<string, mixed>|null  $selector
     */
    private function ensureBarsPolicy(
        int $productId,
        ?int $historyDays,
        bool $backfill,
        int $userId,
        ?string $reason,
        ?array $selector = null,
        bool $prospective = false,
    ): int {
        $key = [
            'scope_type' => 'product',
            'scope_id' => $productId,
            'fact_type' => 'bars',
            'granularity' => 'm1',
        ];

        $existing = DB::table('collection_policies')->where($key)->first();
        $payload = [
            'cadence_seconds' => 60,
            'history_depth_days' => $prospective ? null : $historyDays,
            'retention_days' => null,
            // Seeded policies carry ['smartapi', 'fyers']; this once hardcoded ['smartapi'], so
            // everything onboarded through the wizard silently had NO failover — a provider outage
            // meant no data rather than a fallback. Same config the identity seed reads.
            'provider_precedence' => json_encode(
                (array) config('marketdata.futures.provider_precedence', ['smartapi', 'fyers'])
            ),
            'selector' => $selector !== null ? json_encode($selector) : ($existing->selector ?? null),
            'is_prospective_only' => $prospective,
            'is_active' => true,
            'live_enabled' => true,
            'backfill_enabled' => $prospective ? false : $backfill,
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('collection_policies')->where('id', $existing->id)->update($payload);

            return (int) $existing->id;
        }

        return (int) DB::table('collection_policies')->insertGetId($key + $payload + ['created_at' => now()]);
    }

    private function ensureWatchSet(Instrument $instrument, int $years): void
    {
        foreach (['m1', 'd1'] as $tf) {
            WatchSetEntry::query()->firstOrCreate(
                [
                    'instrument_id' => $instrument->id,
                    'provider' => 'smartapi',
                    'timeframe' => $tf,
                ],
                [
                    'history_years' => $years,
                    'sync_frequency' => $tf === 'm1' ? 'intraday' : 'daily',
                    'overlap_days' => 2,
                    'priority' => 100,
                    'is_active' => true,
                ],
            );
        }
    }
}
