<?php

namespace App\Providers;

use App\Domain\Account\Repositories\Contracts\AccountRepository;
use App\Domain\Account\Repositories\Eloquent\EloquentAccountRepository;
use App\Domain\Analyst\Evidence\Builders\DefendersObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\DistanceObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\PremiumObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\StructureObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\TimeObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\TodaysBehaviourObservationBuilder;
use App\Domain\Analyst\Evidence\Contracts\EvidenceQuery;
use App\Domain\Analyst\Evidence\Contracts\EvidenceReadLog;
use App\Domain\Analyst\Evidence\Contracts\EvidenceWarehouse;
use App\Domain\Analyst\Evidence\Contracts\StalenessWatch;
use App\Domain\Analyst\Evidence\Repositories\EloquentEvidenceReadLog;
use App\Domain\Analyst\Evidence\Services\EvidenceCompiler;
use App\Domain\Analyst\Evidence\Services\StalenessEvaluator;
use App\Domain\Analyst\Evidence\Warehouse\EloquentEvidenceWarehouse;
use App\Domain\BrokerFeed\Contracts\BrokerAuthenticator;
use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerFeed\Providers\Fyers\FyersSidecarClient;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoExecutionFetcher;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSessionProvider;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiAuthenticator;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiExecutionFetcher;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Domain\BrokerFeed\Repositories\Eloquent\EloquentBrokerSessionRepository;
use App\Domain\BrokerFeed\Services\BrokerFeedManager;
use App\Domain\BrokerImport\Decryption\Contracts\ContractNoteDecryptor;
use App\Domain\BrokerImport\Decryption\PdftotextDecryptor;
use App\Domain\Dataset\Catalog\DatabaseDatasetCatalog;
use App\Domain\Dataset\Contracts\DatasetCatalog;
use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\Readers\CandleReader;
use App\Domain\Dataset\Readers\FutureReader;
use App\Domain\Dataset\Readers\OiDerivedReader;
use App\Domain\Dataset\Readers\OptionChainReader;
use App\Domain\Engine\EngineRegistry;
use App\Domain\Evidence\Repositories\Contracts\EvidenceRepository;
use App\Domain\Evidence\Repositories\Eloquent\EloquentEvidenceRepository;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Observers\StrategyExecutionObserver;
use App\Domain\Execution\Repositories\Contracts\ExecutionGroupRepository;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Repositories\Contracts\TradeLegRepository;
use App\Domain\Execution\Repositories\Eloquent\EloquentExecutionGroupRepository;
use App\Domain\Execution\Repositories\Eloquent\EloquentStrategyExecutionRepository;
use App\Domain\Execution\Repositories\Eloquent\EloquentTradeLegRepository;
use App\Domain\Journal\Repositories\Contracts\JournalEntryRepository;
use App\Domain\Journal\Repositories\Eloquent\EloquentJournalEntryRepository;
use App\Domain\MarketData\Acquisition\Providers\CsvCandleAcquisition;
use App\Domain\MarketData\Acquisition\Providers\FyersCandleAcquisition;
use App\Domain\MarketData\Acquisition\Providers\SmartApiCandleAcquisition;
use App\Domain\MarketData\Acquisition\Providers\TwelveDataCandleAcquisition;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Bhavcopy\BhavcopyDownloader;
use App\Domain\MarketData\Bhavcopy\HttpBhavcopyDownloader;
use App\Domain\MarketData\Chart\Overlays\ChartOverlayRegistry;
use App\Domain\MarketData\Chart\Overlays\Providers\OptionWallsOverlayProvider;
use App\Domain\MarketData\Chart\Overlays\Providers\PriceStructureOverlayProvider;
use App\Domain\MarketData\Chart\Query\ChartReadModel;
use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\Contracts\ExternalQuoteProvider;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\Evidence\Query\MarketEvidenceReadModel;
use App\Domain\MarketData\Liquidity\Builders\BarrierBuilder;
use App\Domain\MarketData\Liquidity\Builders\LiquidityEventBuilder;
use App\Domain\MarketData\Liquidity\Builders\LiquidityMapBuilder;
use App\Domain\MarketData\Liquidity\Builders\MarketContextBuilder;
use App\Domain\MarketData\Liquidity\Contracts\ChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\Detectors\OiCallWallDetector;
use App\Domain\MarketData\Liquidity\Detectors\OiMigrationZoneDetector;
use App\Domain\MarketData\Liquidity\Detectors\OiPutWallDetector;
use App\Domain\MarketData\Liquidity\Detectors\PrevDayHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\PrevDayLowDetector;
use App\Domain\MarketData\Liquidity\Detectors\RoundNumberDetector;
use App\Domain\MarketData\Liquidity\Detectors\SessionHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\SessionLowDetector;
use App\Domain\MarketData\Liquidity\Detectors\SwingHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\SwingLowDetector;
use App\Domain\MarketData\Liquidity\Providers\OiMigrationChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\Query\LiquidityCardReadModel;
use App\Domain\MarketData\Liquidity\Services\LiquidityConfluenceMerger;
use App\Domain\MarketData\Liquidity\Services\LiquidityEngine;
use App\Domain\MarketData\Liquidity\Services\LiquidityFreshnessCalculator;
use App\Domain\MarketData\Liquidity\Services\LiquidityInputsBuilder;
use App\Domain\MarketData\Liquidity\Services\LiquidityProfileRegistry;
use App\Domain\MarketData\Liquidity\Services\LiquidityScorer;
use App\Domain\MarketData\Opportunity\Services\OpportunityDetector;
use App\Domain\MarketData\Opportunity\Services\OpportunityEngine;
use App\Domain\MarketData\Opportunity\Services\OpportunityLifecycle;
use App\Domain\MarketData\Opportunity\Services\OpportunityReliabilityService;
use App\Domain\MarketData\OptionStructure\Conditions\OptionStructureConditionSchema;
use App\Domain\MarketData\OptionStructure\OptionStructureEngine;
use App\Domain\MarketData\OptionStructure\Query\OptionStructureReadModel;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Limits\ProviderUsage;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use App\Domain\MarketData\Providers\TwelveDataQuoteProvider;
use App\Domain\MarketData\Services\Commentary\RuleBasedCommentaryEngine;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use App\Domain\MarketData\Services\MarketStateEngine;
use App\Domain\MarketData\Services\SmartApiScripMasterSource;
use App\Domain\MarketData\Services\Spot\FyersSpotStrategy;
use App\Domain\MarketData\Services\Spot\KotakSpotStrategy;
use App\Domain\MarketData\Services\Spot\SmartApiSpotStrategy;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use App\Domain\MarketData\Services\StateDetectors\CompressionDetector;
use App\Domain\MarketData\Services\StateDetectors\ExpansionDetector;
use App\Domain\MarketData\Services\StateDetectors\RangeBoundDetector;
use App\Domain\MarketData\Services\StateDetectors\TrendingDetector;
use App\Domain\MarketData\Structure\PriceStructureEngine;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;
use App\Domain\MarketData\Structure\Strategy\Schema\FamilyConditionSchemaRegistry;
use App\Domain\MarketData\Structure\Strategy\Schema\StructureSmcConditionSchema;
use App\Domain\MarketData\Summary\Query\MarketSummaryReadModel;
use App\Domain\MarketData\Time\CalendarStepper;
use App\Domain\MarketData\Time\ContextConductor;
use App\Domain\MarketData\Time\MarketClock;
use App\Domain\MarketData\Time\MarketContextBinding;
use App\Domain\Preparation\Repositories\Contracts\PreparationRepository;
use App\Domain\Preparation\Repositories\Eloquent\EloquentPreparationRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Repositories\Eloquent\EloquentLabEngagementRepository;
use App\Domain\PublicLab\Repositories\File\FileLabSnapshotRepository;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use App\Domain\Strategy\Repositories\Contracts\StrategyVersionRepository;
use App\Domain\Strategy\Repositories\Eloquent\EloquentStrategyRepository;
use App\Domain\Strategy\Repositories\Eloquent\EloquentStrategyVersionRepository;
use App\Domain\StrategyCompiler\Ast\Construction\AstAssembler;
use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Compiler\CompilerHostImpl;
use App\Domain\StrategyCompiler\Contracts\CompilerHost;
use App\Domain\StrategyCompiler\Infra\InMemoryDraftStore;
use App\Domain\StrategyCompiler\Registry\PassRegistry;
use App\Domain\Trades\Repositories\Contracts\TradeRepository;
use App\Domain\Trades\Repositories\Eloquent\EloquentTradeRepository;
use App\Domain\Validation\Contracts\CallScorer;
use App\Domain\Validation\Contracts\MetricsCalculator;
use App\Domain\Validation\Contracts\RegimeClassifier;
use App\Domain\Validation\Contracts\ValidationScorecard;
use App\Domain\Validation\Library\Capability\CapabilityProviderRegistry;
use App\Domain\Validation\Library\Capability\SequentialProcessCapabilityProvider;
use App\Domain\Validation\Library\Capability\SystematicSingleCapabilityProvider;
use App\Domain\Validation\Library\Cloning\ClonerRegistry;
use App\Domain\Validation\Library\Cloning\SequentialProcessCloner;
use App\Domain\Validation\Library\Cloning\SystematicSingleCloner;
use App\Domain\Validation\Library\Learning\LearningAssetPolicy;
use App\Domain\Validation\Services\CandleRegimeClassifier;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class DomainServiceProvider extends ServiceProvider
{
    /**
     * Repository contract → concrete implementation bindings.
     */
    public array $bindings = [
        // Legacy Trades module (still active until cutover)
        TradeRepository::class => EloquentTradeRepository::class,
        JournalEntryRepository::class => EloquentJournalEntryRepository::class,

        // Live-quote seam (KN-2). Kotak supplies live quotes via the sidecar.
        MarketQuoteProvider::class => KotakQuoteProvider::class,

        // External-quote seam (MC-1). TwelveData covers DXY / USD-INR (not on Kotak).
        ExternalQuoteProvider::class => TwelveDataQuoteProvider::class,

        // Bhavcopy EOD backfill download seam (MD-2 ③).
        BhavcopyDownloader::class => HttpBhavcopyDownloader::class,

        // Commentary engine (MD-3 Phase 2) — rule-based V1; LLM engines slot in later.
        CommentaryEngine::class => RuleBasedCommentaryEngine::class,

        // New Strategy / Execution domains (Phase 3)
        StrategyRepository::class => EloquentStrategyRepository::class,
        StrategyVersionRepository::class => EloquentStrategyVersionRepository::class,
        StrategyExecutionRepository::class => EloquentStrategyExecutionRepository::class,
        TradeLegRepository::class => EloquentTradeLegRepository::class,
        ExecutionGroupRepository::class => EloquentExecutionGroupRepository::class,

        // Strategy Compiler (Sprint 1)
        CompilerHost::class => CompilerHostImpl::class,

        // Evidence (Phase E-1)
        EvidenceRepository::class => EloquentEvidenceRepository::class,

        // Public strategy lab: visitors' guesses, votes, challenge answers, rule flags (doc 111 §3)
        LabEngagementRepository::class => EloquentLabEngagementRepository::class,

        // Preparation / Today cockpit (Phase DL-1)
        PreparationRepository::class => EloquentPreparationRepository::class,

        // Trading accounts: capital in / out, balance, the journey (ACC-1)
        AccountRepository::class => EloquentAccountRepository::class,

        // Broker feed (Phase SA-1). The execution + session contracts are
        // config-switched in register() (SmartAPI vs Kotak Neo), so they are
        // intentionally NOT in this always-applied array.
        BrokerSessionRepository::class => EloquentBrokerSessionRepository::class,
        BrokerAuthenticator::class => SmartApiAuthenticator::class,
    ];

    public array $singletons = [
        InMemoryDraftStore::class => InMemoryDraftStore::class,
        // Global, freeze-once catalog of compiler passes (SC-ENG-002).
        PassRegistry::class => PassRegistry::class,
        // AST construction infrastructure (SC-ENG-006) — stateless, deterministic.
        NodeIdGenerator::class => NodeIdGenerator::class,
        AstAssembler::class => AstAssembler::class,
    ];

    public function register(): void
    {
        // Public strategy lab (doc 111): the published files' folder comes from config, so no $bindings entry.
        $this->app->singleton(LabSnapshotRepository::class, fn () => new FileLabSnapshotRepository(
            root: (string) config('public_lab.snapshot_path'),
            versions: (array) config('public_lab.contract_versions'),
        ));

        // Config-driven constructor args, so it can't use the $bindings array.
        $this->app->bind(ContractNoteDecryptor::class, fn () => new PdftotextDecryptor(
            binaryPath: (string) config('broker_import.pdftotext_path'),
            timeoutSeconds: (int) config('broker_import.pdftotext_timeout'),
        ));

        // SmartAPI config is assembled from config(), so it can't use $bindings.
        $this->app->singleton(SmartApiConfig::class, fn () => SmartApiConfig::fromConfig());

        // MD-1 scrip-master source (public URL from config; no API key).
        $this->app->singleton(SmartApiScripMasterSource::class, fn () => new SmartApiScripMasterSource(
            (string) config('brokerfeed.smartapi.scrip_master_url'),
        ));

        // Kotak Neo sidecar client (config-driven constructor args).
        $this->app->singleton(KotakNeoSidecarClient::class, fn () => new KotakNeoSidecarClient(
            baseUrl: (string) config('brokerfeed.kotakneo.sidecar_url'),
            secret: (string) config('brokerfeed.kotakneo.sidecar_secret'),
            timeout: (int) config('brokerfeed.kotakneo.timeout', 20),
        ));

        // Fyers sidecar client (config-driven constructor args) — Phase 0 provider-load-distribution.
        $this->app->singleton(FyersSidecarClient::class, fn () => new FyersSidecarClient(
            baseUrl: (string) config('fyers.sidecar_url'),
            secret: (string) config('fyers.sidecar_secret'),
        ));

        // Provider-independent market facts — spot resolution (2026-07-28). Scoped, not bound
        // per-injection: all three chain-capture providers must share ONE instance so the memo
        // collapses a cycle's repeat lookups (NIFTY captures 4 expiries = 4 identical spot calls
        // before this) into a single resolution. Strategies are constructed in registration order;
        // priority is applied from config at resolve time, not here.
        $this->app->scoped(SpotReferenceResolver::class, fn ($app) => new SpotReferenceResolver([
            $app->make(SmartApiSpotStrategy::class),
            $app->make(FyersSpotStrategy::class),
            $app->make(KotakSpotStrategy::class),
        ]));

        // Historical-candle seam (MFE/MAE Consumer #1) — config-switched. 'fake' returns
        // no data (MFE/MAE degrades to null) until the SmartAPI Historical key is live;
        // 'smartapi' fetches real candles. Resolved lazily so the switch honors runtime config.
        // The SmartAPI provider is a singleton so its historical-app login is memoized
        // for the process (one login per backfill, not one per trade).
        $this->app->singleton(SmartApiMarketDataProvider::class);
        $this->app->bind(
            MarketDataProvider::class,
            fn ($app) => config('marketdata.candle.provider') === 'smartapi'
                ? $app->make(SmartApiMarketDataProvider::class)
                : $app->make(FakeMarketDataProvider::class),
        );

        // MSE-1A · Market State Engine — the four price-only detectors injected in a
        // fixed order (stable argmax tie-break). Pure/derive-on-read; consumes the
        // MarketDataProvider seam above.
        $this->app->singleton(
            MarketStateEngine::class,
            fn ($app) => new MarketStateEngine(
                provider: $app->make(MarketDataProvider::class),
                registry: $app->make(InstrumentProfileRegistry::class),
                featureSet: $app->make(MarketFeatureSet::class),
                detectors: [
                    $app->make(TrendingDetector::class),
                    $app->make(RangeBoundDetector::class),
                    $app->make(ExpansionDetector::class),
                    $app->make(CompressionDetector::class),
                ],
            ),
        );

        // OE-1 · Opportunity Engine — sits above MSE, composes the environment with the
        // trader's own record. Derive-on-read; binds the MarketDataProvider seam so its
        // candle fetch matches MSE's. Selection is pure (DB-independent); reliability
        // reads AnalyticsService only.
        $this->app->singleton(
            OpportunityEngine::class,
            fn ($app) => new OpportunityEngine(
                marketState: $app->make(MarketStateEngine::class),
                provider: $app->make(MarketDataProvider::class),
                registry: $app->make(InstrumentProfileRegistry::class),
                featureSet: $app->make(MarketFeatureSet::class),
                detector: $app->make(OpportunityDetector::class),
                lifecycle: $app->make(OpportunityLifecycle::class),
                reliability: $app->make(OpportunityReliabilityService::class),
            ),
        );

        // LE-1A · Liquidity Engine — sits below OE, orchestrates price + OI liquidity
        // detection → freshness → scoring → barriers/map/context/event. Derive-on-read;
        // consumes the MarketDataProvider seam + an option-chain snapshot provider.
        $this->app->bind(
            ChainSnapshotProvider::class,
            OiMigrationChainSnapshotProvider::class,
        );
        $this->app->singleton(
            LiquidityEngine::class,
            fn ($app) => new LiquidityEngine(
                provider: $app->make(MarketDataProvider::class),
                registry: $app->make(LiquidityProfileRegistry::class),
                chains: $app->make(ChainSnapshotProvider::class),
                inputsBuilder: $app->make(LiquidityInputsBuilder::class),
                priceDetectors: [
                    $app->make(PrevDayHighDetector::class),
                    $app->make(PrevDayLowDetector::class),
                    $app->make(SessionHighDetector::class),
                    $app->make(SessionLowDetector::class),
                    $app->make(SwingHighDetector::class),
                    $app->make(SwingLowDetector::class),
                    $app->make(RoundNumberDetector::class),
                ],
                oiDetectors: [
                    $app->make(OiCallWallDetector::class),
                    $app->make(OiPutWallDetector::class),
                    $app->make(OiMigrationZoneDetector::class),
                ],
                merger: $app->make(LiquidityConfluenceMerger::class),
                freshness: $app->make(LiquidityFreshnessCalculator::class),
                scorer: $app->make(LiquidityScorer::class),
                barriers: $app->make(BarrierBuilder::class),
                map: $app->make(LiquidityMapBuilder::class),
                context: $app->make(MarketContextBuilder::class),
                events: $app->make(LiquidityEventBuilder::class),
            ),
        );

        // Active feed provider — chosen by config('brokerfeed.default'). Resolved
        // lazily (config read at first resolve, not at register) so the switch is
        // the single source of truth AND honors runtime config overrides (tests).
        $this->app->bind(
            BrokerSessionProvider::class,
            fn ($app) => config('brokerfeed.default') === 'kotakneo'
                ? $app->make(KotakNeoSessionProvider::class)
                : $app->make(BrokerFeedManager::class),
        );
        $this->app->bind(
            BrokerExecutionFetcher::class,
            fn ($app) => config('brokerfeed.default') === 'kotakneo'
                ? $app->make(KotakNeoExecutionFetcher::class)
                : $app->make(SmartApiExecutionFetcher::class),
        );

        // Validation (Mode B scoring) — bind the V1 seams to their V3 implementations.
        // CallScorer depends on the Validation-owned (candle-based) RegimeClassifier.
        $this->app->bind(
            RegimeClassifier::class,
            CandleRegimeClassifier::class,
        );
        $this->app->bind(
            CallScorer::class,
            \App\Domain\Validation\Services\CallScorer::class,
        );
        $this->app->bind(
            MetricsCalculator::class,
            \App\Domain\Validation\Services\MetricsCalculator::class,
        );
        $this->app->bind(
            ValidationScorecard::class,
            \App\Domain\Validation\Services\ValidationScorecard::class,
        );

        // Dataset Explorer (SSOT read facade). read() is real for option_chain /
        // oi_derived / future (Phase 3) and candle (Phase 5); quote / tick still throw
        // until their feeds land.
        $this->app->bind(DatasetCatalog::class, DatabaseDatasetCatalog::class);
        $this->app->singleton(DatasetGateway::class, fn ($app) => new DatasetGateway(
            readers: [
                $app->make(OptionChainReader::class),
                $app->make(OiDerivedReader::class),
                $app->make(FutureReader::class),
                $app->make(CandleReader::class),
            ],
            catalog: $app->make(DatasetCatalog::class),
        ));

        // Acquisition Control Plane — the candle-sync engine resolves provider adapters by key
        // through this registry (mirrors the DatasetGateway/readers pattern). Adding a provider
        // (CSV, Bhavcopy, vendor) is one more entry here; the engine never changes.
        $this->app->singleton(CsvCandleAcquisition::class, fn ($app) => new CsvCandleAcquisition(
            (string) config('marketdata.sync.csv_path', storage_path('app/market-data/csv')),
        ));
        // Declared provider capacity. Adapters read their pacing/retry policy from here instead of
        // carrying it as constants, so the same figures are visible to anything that plans spend.
        $this->app->singleton(ProviderLimitRegistry::class, fn () => new ProviderLimitRegistry(
            (array) config('provider_limits.providers', [])
        ));

        // Every candle SOURCE registers here — broker, data vendor, exchange feed, file drop. The
        // acquisition engine resolves adapters from this registry and names none of them, so adding
        // a source (Twelve Data, Polygon, Binance…) is one line here plus an adapter.
        $this->app->singleton(CandleAcquisitionRegistry::class, fn ($app) => new CandleAcquisitionRegistry([
            $app->make(SmartApiCandleAcquisition::class),
            $app->make(FyersCandleAcquisition::class),
            $app->make(TwelveDataCandleAcquisition::class),
            $app->make(CsvCandleAcquisition::class),
        ]));

        // Strategy Library (Strategy Factory) — the capability-provider registry that decides a
        // catalog entry's tier. Registering a provider here promotes every entry of its family
        // (docs/strategy-lab/strategy-factory/02_EXECUTION_CAPABILITY_MODEL.md §7). Two live families
        // for now; SMC / options / futures providers slot in as their engines land.
        $this->app->singleton(
            CapabilityProviderRegistry::class,
            fn ($app) => new CapabilityProviderRegistry([
                $app->make(SystematicSingleCapabilityProvider::class),
                $app->make(SequentialProcessCapabilityProvider::class),
            ]),
        );

        // Strategy Library · Clone Bridge (P2) — one cloner per runnable family. A family with no
        // cloner has no clone button (docs/strategy-lab/strategy-factory/03).
        $this->app->singleton(
            ClonerRegistry::class,
            fn ($app) => new ClonerRegistry([
                $app->make(SystematicSingleCloner::class),
                $app->make(SequentialProcessCloner::class),
            ]),
        );

        // Structure Strategy Builder — the editable condition schema per family (docs/smc-engine-clasic).
        // Family-driven: register a schema to make a family editable in the Builder (structure_option /
        // behavior / market_state slot in here later).
        $this->app->singleton(
            FamilyConditionSchemaRegistry::class,
            fn ($app) => new FamilyConditionSchemaRegistry([
                $app->make(StructureSmcConditionSchema::class),
                // Engine #2 · Option Structure conditions (structure_option family) — Layer 6.
                $app->make(OptionStructureConditionSchema::class),
            ]),
        );

        // Engine Platform — the registry of deterministic engines (docs/engine-platform). Discovery +
        // provider registration; consumers find engines by namespace and read their Manifests. Price
        // Structure is Engine #1; Option Structure registers here later with no change here. This is a
        // purely additive extraction — no existing behaviour changes (Platform Stability Rule 18).
        $this->app->singleton(
            EngineRegistry::class,
            fn ($app) => new EngineRegistry([
                $app->make(PriceStructureEngine::class),
                // Engine #2 · Option Structure (Phase 0 — manifest + registration only; no facts yet).
                $app->make(OptionStructureEngine::class),
            ]),
        );

        // ── Evidence Platform ────────────────────────────────────────────────────────────
        // docs/option-chain-int-analyst/EVIDENCE_PLATFORM.md. The compiler is pure and
        // time-parameterised: every consumer (card, replay, backtest, AI review, execution
        // stamping) is the same EvidenceQuery with a different asOf.
        $this->app->bind(
            EvidenceWarehouse::class,
            EloquentEvidenceWarehouse::class,
        );

        $this->app->bind(
            EvidenceReadLog::class,
            EloquentEvidenceReadLog::class,
        );

        // Registration order is irrelevant — the compiler emits in card order regardless.
        // This registry exists so OTHER consumers can request subsets; it is not an
        // extension point for the card, whose six lines are frozen product.
        $this->app->singleton(
            EvidenceQuery::class,
            fn ($app) => new EvidenceCompiler(
                $app->make(EvidenceWarehouse::class),
                [
                    $app->make(DistanceObservationBuilder::class),
                    $app->make(TimeObservationBuilder::class),
                    $app->make(StructureObservationBuilder::class),
                    $app->make(DefendersObservationBuilder::class),
                    $app->make(PremiumObservationBuilder::class),
                    $app->make(TodaysBehaviourObservationBuilder::class),
                ],
            ),
        );

        $this->app->bind(
            StalenessWatch::class,
            StalenessEvaluator::class,
        );

        // Market Time — the research cursor. The binding is `scoped` so one request has exactly one
        // answer to "which market instant are we examining", and every read model composed during
        // that request shares it. That is what makes chart and option chain agreeing on the instant
        // structural rather than a convention each consumer has to remember.
        // MarketClock is deliberately ONE class rather than a live/replay pair — see MarketClock.
        $this->app->scoped(MarketContextBinding::class);
        $this->app->scoped(MarketClock::class);
        $this->app->scoped(ContextConductor::class);
        $this->app->scoped(CalendarStepper::class);

        // Market Detail page — one context, resolved once per request. The resolver is `scoped` so
        // its memo + pinned "now" live for the request: every card shares the identical context
        // (one expiry, one capture), and the ~dozen resolve() calls a full render makes collapse to
        // one warehouse resolution per instrument. The read models are `scoped` + self-memoizing so
        // the leaf tree (Price / Option / Liquidity) runs once even though Evidence, Summary and
        // Opportunity each compose it — see docs/architecture/MARKET_CONTEXT.md.
        foreach ([
            InstrumentContextResolver::class,
            PriceStructureReadModel::class,
            OptionStructureReadModel::class,
            LiquidityCardReadModel::class,
            MarketEvidenceReadModel::class,
            MarketSummaryReadModel::class,
            ChartReadModel::class,
        ] as $scoped) {
            $this->app->scoped($scoped);
        }

        // Market Detail chart — the overlay registry. Adding a ChartOverlayProvider to this list is
        // the ENTIRE wiring surface for a new overlay; nothing else on the chart path changes.
        // Bound `scoped` (NOT singleton): its providers inject the request-scoped read models
        // (OptionStructureReadModel etc.), so the registry must share the request lifetime or it
        // would pin a stale read model + memo across requests under a persistent container.
        // See docs/architecture/CHART_ARCHITECTURE.md and MARKET_CONTEXT.md §4.
        $this->app->scoped(
            ChartOverlayRegistry::class,
            fn ($app) => new ChartOverlayRegistry([
                // Sprint 9: Option Walls — the first live overlay, validating the seam end to end.
                $app->make(OptionWallsOverlayProvider::class),
                // Sprint 10: Price Structure — exercises the zone + segment primitives.
                $app->make(PriceStructureOverlayProvider::class),
                // Next: Liquidity, Trade Markers, Journal, Risk, AI annotations.
            ]),
        );
    }

    public function boot(): void
    {
        // doc 17 Z2: every request to a market-data source is counted (per provider, per minute / day) for the Feed Guard.
        Event::listen(RequestSending::class, fn (RequestSending $e) => app(ProviderUsage::class)->record($e->request->url()));

        // MSC Phase 1 §1 — auto entry-structure stamping. Dispatches a queued,
        // after-commit job at the entry moment; outside the lifecycle orchestrator.
        StrategyExecution::observe(StrategyExecutionObserver::class);

        // Strategy Library V2 — only super admins manage learning assets; everyone views published ones.
        Gate::define(
            'manage-learning-assets',
            [LearningAssetPolicy::class, 'manage'],
        );
    }
}
