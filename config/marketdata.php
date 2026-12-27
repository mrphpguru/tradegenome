<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Live candle ingestion (Step 4) — sidecar -> Laravel producer->ACK
    |--------------------------------------------------------------------------
    | Shared secret the sidecar presents (X-Ingest-Key) when POSTing closed candles
    | to /internal/market-data/candles. Localhost-only in production.
    */
    'ingest' => [
        'secret' => env('MARKETDATA_INGEST_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Option-chain capture (MD-2)
    |--------------------------------------------------------------------------
    | Forward intraday snapshots of the full option chain (nearest expiry, auto-roll)
    | for the watch set, written to option_chain_captures / _strikes. Global data.
    */
    /*
    |--------------------------------------------------------------------------
    | Provider sync telemetry + the CSV adapter's folder
    |--------------------------------------------------------------------------
    | `enabled` gates market:provider-health (provider failover signal).
    */
    'sync' => [
        'enabled' => env('MARKETDATA_SYNC_ENABLED', false),
        'csv_path' => env('MARKETDATA_CSV_PATH', storage_path('app/market-data/csv')), // {INSTRUMENT}_{tf}.csv
    ],

    /*
    |--------------------------------------------------------------------------
    | Slice 01 — per-expiry futures identity seed
    |--------------------------------------------------------------------------
    | The one-time identity DEFINITION for docs/api-work/SLICE-01_PER_EXPIRY_FUTURES.md:
    | which assets exist, which venue lists their futures, and how to find those
    | contracts in a provider scrip master. This is a seed definition, not a runtime
    | watch list — once seeded, WHAT gets collected is a collection-policy row, not a
    | config edit. That distinction is the point of the slice.
    |
    | `contracts` = how many of the nearest expiries to register per asset. Beyond the
    | third, index/commodity futures liquidity is negligible and the rows are noise; the
    | policy can widen later without touching this.
    |
    | Provider coordinates verified against instrument_master 2026-07-28: NSE index futures
    | are NFO/FUTIDX, SENSEX is BFO/FUTIDX (not 'IF' — that value appears only on the
    | option-capture side), MCX commodities are MCX/FUTCOM.
    */
    'futures' => [
        'contracts' => (int) env('MARKETDATA_FUTURES_CONTRACTS', 3),

        'assets' => [
            ['symbol' => 'NIFTY',      'name' => 'NIFTY 50',      'asset_class' => 'index', 'venue' => 'NSE', 'schedule' => 'NSE_FO', 'master' => ['exchange' => 'NFO', 'type' => 'FUTIDX']],
            ['symbol' => 'BANKNIFTY',  'name' => 'NIFTY Bank',    'asset_class' => 'index', 'venue' => 'NSE', 'schedule' => 'NSE_FO', 'master' => ['exchange' => 'NFO', 'type' => 'FUTIDX']],
            ['symbol' => 'FINNIFTY',   'name' => 'NIFTY Fin Svc', 'asset_class' => 'index', 'venue' => 'NSE', 'schedule' => 'NSE_FO', 'master' => ['exchange' => 'NFO', 'type' => 'FUTIDX']],
            ['symbol' => 'MIDCPNIFTY', 'name' => 'NIFTY Mid Sel', 'asset_class' => 'index', 'venue' => 'NSE', 'schedule' => 'NSE_FO', 'master' => ['exchange' => 'NFO', 'type' => 'FUTIDX']],
            ['symbol' => 'SENSEX',     'name' => 'BSE SENSEX',    'asset_class' => 'index', 'venue' => 'BSE', 'schedule' => 'BSE_FO', 'master' => ['exchange' => 'BFO', 'type' => 'FUTIDX']],
            ['symbol' => 'CRUDEOIL',   'name' => 'Crude Oil',     'asset_class' => 'commodity',    'venue' => 'MCX', 'schedule' => 'MCX_FO', 'master' => ['exchange' => 'MCX', 'type' => 'FUTCOM']],
            ['symbol' => 'NATURALGAS', 'name' => 'Natural Gas',   'asset_class' => 'commodity',    'venue' => 'MCX', 'schedule' => 'MCX_FO', 'master' => ['exchange' => 'MCX', 'type' => 'FUTCOM']],
            ['symbol' => 'GOLD',       'name' => 'Gold',          'asset_class' => 'commodity',    'venue' => 'MCX', 'schedule' => 'MCX_FO', 'master' => ['exchange' => 'MCX', 'type' => 'FUTCOM']],
            ['symbol' => 'SILVER',     'name' => 'Silver',        'asset_class' => 'commodity',    'venue' => 'MCX', 'schedule' => 'MCX_FO', 'master' => ['exchange' => 'MCX', 'type' => 'FUTCOM']],
        ],

        // Venue + session definitions. `session_*` are venue-local wall clock.
        'venues' => [
            'NSE' => ['name' => 'National Stock Exchange', 'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india'],
            'BSE' => ['name' => 'Bombay Stock Exchange',   'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india'],
            'MCX' => ['name' => 'Multi Commodity Exchange', 'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india'],
        ],
        'schedules' => [
            'NSE_FO' => ['venue' => 'NSE', 'name' => 'NSE F&O',       'open' => '09:15', 'close' => '15:30'],
            'BSE_FO' => ['venue' => 'BSE', 'name' => 'BSE F&O',       'open' => '09:15', 'close' => '15:30'],
            'MCX_FO' => ['venue' => 'MCX', 'name' => 'MCX Commodity', 'open' => '09:00', 'close' => '23:30'],
        ],

        // Declared capabilities for a futures product. `open_interest` is the one that matters:
        // it is why this slice polls quotes as well as bars — SmartAPI's getCandleData carries no OI.
        'capabilities' => ['tradeable', 'bars', 'quotes', 'book', 'depth', 'open_interest', 'settlement_price'],

        // Collection policy seed — PRODUCT-scoped, so a contract roll needs no policy change.
        // `prospective` marks facts that cannot be acquired retroactively: a missed session is
        // permanently lost, not merely un-backfilled.
        'policies' => [
            // ONE granularity vocabulary project-wide: 'm1', 'm15', 'h1', 'd1'. The Timeframe enum
            // used to spell these backwards ('1m'), which put two conventions in the same column
            // and cost two silent production bugs — see the Timeframe enum's docblock.
            ['fact_type' => 'bars', 'granularity' => 'm1', 'cadence' => 60, 'history_days' => 30, 'prospective' => false],
            ['fact_type' => 'quotes', 'granularity' => null, 'cadence' => 60, 'history_days' => null, 'prospective' => true],
        ],
        'provider_precedence' => ['smartapi', 'fyers'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Slice 01 — per-expiry futures acquisition (runtime)
    |--------------------------------------------------------------------------
    | Gates `futures:sync-bars` / `futures:poll-quotes` on the scheduler. Deliberately
    | SEPARATE from marketdata.capture.enabled: SLICE-01_PER_EXPIRY_FUTURES.md §8 names
    | "disturbing option-chain capture" as the slice's top risk, so this acquisition runs
    | on its own switch, its own schedule slot, its own mutex — capture is untouched either
    | way, on or off. Dormant until explicitly enabled for the §9 one-full-session DoD run.
    */
    // api-work 14 P3: the CoinDCX feed worker's completed minutes into instrument_bars every minute (after the one-time
    // marketdata:import-coindcx-history). Off by default: a machine without the feed worker has nothing to ingest.
    'coindcx_ingest' => (bool) env('MARKETDATA_COINDCX_INGEST', false),

    // Crypto plan C2 (owner 23 Dec 2026 "start collecting funding rates now"): every CoinDCX perpetual's funding rate,
    // recorded by `market:funding-rates` every 15 minutes, so tests can charge funding from the day collection began.
    'funding' => [
        'enabled' => (bool) env('MARKETDATA_FUNDING_ENABLED', true),
        'url' => env('MARKETDATA_COINDCX_PRICES_URL', 'https://public.coindcx.com/market_data/v3/current_prices/futures/rt'),
    ],

    'futures_acquisition' => [
        'enabled' => (bool) env('MARKETDATA_FUTURES_ACQUISITION_ENABLED', false),
        // doc 17 Z3: the option-chain runs use SmartAPI hardest in seconds :00–:19 of every minute (up to its 10 a second,
        // 23 Nov). The bar sync waits out those seconds before each request, so the two never burst together and bars
        // stop being refused (and falling back to Fyers). 0 = never wait (tests).
        'yield_to_capture_seconds' => (int) env('MARKETDATA_BARS_YIELD_SECONDS', 20),
        // Futures quotes (OI, depth, circuit; NOT backfillable): contracts the policy's provider did not return this
        // minute are asked of these, in order (owner 27 Nov 2026). Kotak returns every field (checked 27 Nov: OI,
        // depth, circuit identical to SmartAPI); Fyers' quote carries price, bid/ask and volume only (no OI).
        // Doc 18 R2: sources quoted EVERY minute beside the primary (a spare copy; Kotak = 1 request a minute).
        'quote_parallel' => array_values(array_filter(explode(',', (string) env('MARKETDATA_QUOTE_PARALLEL', 'kotak')))),
        'quote_fallback' => array_values(array_filter(explode(',', (string) env('MARKETDATA_QUOTE_FALLBACK', 'kotak,fyers')))),
    ],

    /*
    | Doc 18 · three sources, one truth (27 Nov 2026). Who is primary per data type (option chains: the session's
    | capture provider, marketdata.capture.session_providers); which brokers each day is settled from; how a source is
    | proven equivalent (identical values on every compared minute for N sessions running); how long spare copies are
    | kept in full. The Feed Guard runs settle → reconcile → trim every night.
    */
    'dataset' => [
        'rule_version' => 'ds-1',
        'primary' => ['bars' => 'smartapi', 'quotes' => 'smartapi'],
        'settle_providers' => ['smartapi', 'fyers'],
        // live fallback brokers whose minutes the settle replaces with the primary's settled copy (owner 4 Dec 2026)
        'promote_from' => ['fyers'],
        'equivalence_sessions' => (int) env('DATASET_EQUIVALENCE_SESSIONS', 5),
        'equivalence_min_compared' => 30,
        'spare_retention_days' => (int) env('DATASET_SPARE_RETENTION_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider roster — who an operator expects to see named
    |--------------------------------------------------------------------------
    | Display list for the onboard page's per-instrument provider breakdown. It is
    | deliberately wider than `provider_capabilities`: a provider that serves NOTHING
    | for an instrument must still be named, because "TwelveData is not collecting
    | Reliance" is an answer, and an absent row reads as an unasked question.
    |
    | `lane` records which pipeline a provider belongs to. `collection` providers are
    | governed by `collection_policies` + `provider_instrument_map`; anything else runs
    | its own acquisition path and can never own a package here, however capable it is.
    */
    'provider_roster' => [
        ['provider' => 'kotak', 'label' => 'Kotak Neo', 'lane' => 'collection'],
        ['provider' => 'smartapi', 'label' => 'SmartAPI', 'lane' => 'collection'],
        ['provider' => 'fyers', 'label' => 'Fyers', 'lane' => 'collection'],
        ['provider' => 'bhavcopy', 'label' => 'Bhavcopy', 'lane' => 'collection'],
        // Forex/FX only (ForexCandleSync → forex_candles, plus the USD-INR and DXY tiles).
        // It holds no instrument tokens on this plane, so it reports "no" against equities.
        ['provider' => 'twelvedata', 'label' => 'TwelveData', 'lane' => 'forex'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider capability — what each broker can actually serve
    |--------------------------------------------------------------------------
    | Seeds `provider_capabilities`. Capability is DATA so the control centre can
    | derive its choices: a provider that cannot serve a fact type is never offered
    | for it, which makes an impossible configuration unreachable rather than merely
    | discouraged.
    |
    | `verified` means confirmed against a live call, not read from documentation.
    | `notes` is the operational reason an operator needs when something is absent.
    */
    'provider_capabilities' => [
        // The only source of historical candles today. Its historical entitlement is a SEPARATE
        // app key from the market-data key — logging in with the wrong one authenticates fine and
        // then fails at the endpoint, which is why the distinction is recorded rather than assumed.
        ['provider' => 'smartapi', 'fact_type' => 'bars', 'supported' => true, 'history' => 1825, 'verified' => true, 'notes' => 'getCandleData; separate Historical Data app key'],
        ['provider' => 'smartapi', 'fact_type' => 'quotes', 'supported' => true, 'verified' => true, 'notes' => 'FULL mode carries OI, depth and circuit band'],
        ['provider' => 'smartapi', 'fact_type' => 'depth', 'supported' => true, 'verified' => true, 'notes' => 'best-5, on the FULL quote response'],
        ['provider' => 'smartapi', 'fact_type' => 'open_interest', 'supported' => true, 'verified' => true, 'notes' => 'quote only — getCandleData carries no OI'],
        ['provider' => 'smartapi', 'fact_type' => 'settlement', 'supported' => false, 'verified' => true, 'notes' => 'not exposed; use bhavcopy'],

        // Live-only by design. The absence of bars is a hard provider limit, not a wiring gap.
        ['provider' => 'kotak', 'fact_type' => 'bars', 'supported' => false, 'verified' => true, 'notes' => 'no historical candle endpoint exists'],
        ['provider' => 'kotak', 'fact_type' => 'quotes', 'supported' => true, 'verified' => true, 'notes' => 'via sidecar; single Neo session'],
        ['provider' => 'kotak', 'fact_type' => 'depth', 'supported' => true, 'verified' => false, 'notes' => 'field names unverified against a live call'],
        ['provider' => 'kotak', 'fact_type' => 'open_interest', 'supported' => true, 'verified' => true, 'notes' => 'via sidecar quotes'],

        // Connected, but not yet wired into acquisition — support is documented, not demonstrated.
        ['provider' => 'fyers', 'fact_type' => 'bars', 'supported' => true, 'verified' => false, 'notes' => 'history API documented; not wired'],
        ['provider' => 'fyers', 'fact_type' => 'quotes', 'supported' => true, 'verified' => false, 'notes' => 'via /optionchain; no light quote endpoint'],
        ['provider' => 'fyers', 'fact_type' => 'open_interest', 'supported' => true, 'verified' => false, 'notes' => 'on the option-chain response'],
        ['provider' => 'fyers', 'fact_type' => 'depth', 'supported' => false, 'verified' => false, 'notes' => 'not on the chain response'],

        // Exchange EOD — the independent source that certifies the candle store.
        ['provider' => 'bhavcopy', 'venue_code' => 'NSE', 'fact_type' => 'settlement', 'supported' => true, 'verified' => true, 'notes' => 'UDiFF archive'],
        ['provider' => 'bhavcopy', 'venue_code' => 'BSE', 'fact_type' => 'settlement', 'supported' => true, 'verified' => true, 'notes' => 'UDiFF archive'],
        ['provider' => 'bhavcopy', 'venue_code' => 'MCX', 'fact_type' => 'settlement', 'supported' => false, 'verified' => true, 'notes' => 'exchange blocks automated download'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider-independent market facts — spot resolution
    |--------------------------------------------------------------------------
    | Priority order SpotReferenceResolver walks to answer "what is this underlying's
    | cash/index level". Spot is the same number whoever reports it, so it is resolved
    | ONCE per underlying per cycle and shared by every chain-capture provider, instead
    | of each provider quoting it against its own symbology.
    |
    | Default smartapi → fyers → kotak. SmartAPI is first because its AMXIDX index rows
    | are verified working for every captured index (prod, 2026-07-28). Kotak is LAST
    | because its cash-index neosymbol is rejected by getQuote — the bug that left
    | NIFTY/BANKNIFTY/SENSEX with a null spot_ref. Fyers sits between them: it answers
    | reliably but only via the heavier /optionchain call.
    |
    | A provider that can't answer is skipped, not fatal. All of them failing degrades to
    | NULL, exactly as before — a spot lookup can never fail an option-chain capture.
    */
    'spot' => [
        'providers' => array_values(array_filter(array_map('trim', explode(
            ',', (string) env('MARKETDATA_SPOT_PROVIDERS', 'smartapi,fyers,kotak')
        )))),
    ],

    'capture' => [
        'enabled' => env('MARKETDATA_CAPTURE_ENABLED', false),
        'chunk_size' => env('MARKETDATA_CAPTURE_CHUNK', 40), // legs per sidecar /quotes call; Kotak refuses exactly 50

        // TEMPORARY pre-seed compatibility only. When true AND there are ZERO option_chain
        // policy rows, runtime may read config underlyings. The moment any option_chain policy
        // row exists (even all inactive), policies alone decide collection — zero active = zero
        // collection, never a silent return to config. Retire: seed policies, set false, remove.
        'legacy_config_fallback' => (bool) env('MARKETDATA_CAPTURE_LEGACY_CONFIG_FALLBACK', false),

        // Fault isolation for a large chain: after the first /quotes chunk has returned, this many
        // consecutive chunk timeouts are tolerated (those legs skipped, chain persisted as partial)
        // before we stop quoting the rest. A timeout on the FIRST chunk still fails over to the next
        // provider immediately. Keeps a Kotak partial (fuller than the SmartAPI failover universe)
        // and caps how long one underlying can stall the per-session cycle.
        'chunk_failure_limit' => (int) env('MARKETDATA_CAPTURE_CHUNK_FAIL_LIMIT', 2),

        // Forward-capture cadence. The scheduler runs market:capture-chains at this rate and
        // the completeness scorer derives expected slots from it — keep them in lockstep.
        'cadence_minutes' => (int) env('MARKETDATA_CAPTURE_CADENCE_MIN', 1),

        /*
        | Which provider serves each capture session. THE single source for that assignment:
        | the scheduler spawns one market:capture-chains run per entry, and the onboard page's
        | responsibility resolver reads the same map to answer "who collects this chain?".
        |
        | Chain capture is assigned per SESSION, not per instrument, because it fetches a whole
        | board by underlying through the chain API — it never needs a per-leg broker token. That
        | is why an option package cannot be resolved the way a futures package is, and why this
        | map has to exist somewhere both the scheduler and the read model can see.
        |
        | A session absent from this map is not captured at all.
        */
        'session_providers' => [
            'nifty' => 'kotak',
            'nse' => 'kotak',
            'nse_sa' => 'smartapi',
            'mcx' => 'smartapi',
        ],

        // A session split over parallel runs (--part=k/n, each its own lock). MCX: 7 Dec 2026 Angel answered each quote
        // in 2-18 s for hours; one run of four chains still passed the minute now and then (a lost minute each time).
        'session_parts' => [
            'mcx' => (int) env('MARKETDATA_CAPTURE_MCX_PARTS', 2),
        ],

        // Doc 18 R2 — SPARE copies, stored beside the primary (own `source`), never instead of it: front expiry, full
        // board, no failover. Fyers returns a whole chain in one request (NSE: ~5 a minute, inside its 50/min). Kotak takes
        // MCX only after the NSE close, so the NSE primary chains it carries are never slowed.
        'shadow_runs' => [
            'nifty' => ['provider' => 'fyers'],
            'nse' => ['provider' => 'fyers'],
            'nse_sa' => ['provider' => 'fyers'],
            'mcx' => ['provider' => 'kotak', 'from' => '15:35'],
        ],
        'shadow_enabled' => (bool) env('MARKETDATA_SHADOW_CAPTURE', true),

        // Intraday watchdog (capture:watchdog). Alerts when an OPEN market goes stale on live
        // capture, while the session is still open (intraday OI is non-backfillable). MCX is
        // critical — no EOD bhavcopy net — so it gets a tighter threshold + 'critical' severity.
        // Set webhook_url (Slack/Discord-compatible) to receive pushes; empty = log only.
        'watchdog' => [
            'enabled' => (bool) env('MARKETDATA_WATCHDOG_ENABLED', true),
            'stale_after_minutes' => (int) env('MARKETDATA_WATCHDOG_STALE_MIN', 3),
            'critical_stale_after_minutes' => (int) env('MARKETDATA_WATCHDOG_CRIT_STALE_MIN', 2),
            'critical_segments' => ['mcx_fo'],
            'webhook_url' => (string) env('MARKETDATA_WATCHDOG_WEBHOOK', ''),
        ],

        // Tracked underlyings — REFERENCE METADATA for onboard/seed only.
        // Runtime collection is driven by collection_policies (fact_type=option_chain).
        // After `php artisan market:seed-option-collection-policies`, this list is NOT the
        // live master switch. Seed copies these specs into policy.selector.capture.
        // fut = [segment, instrument_type] for the ATM reference;
        // opt = option segment; session = market-hours window key (see Services\MarketSession).
        'underlyings' => [
            ['name' => 'NATURALGAS', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'CRUDEOIL',   'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'GOLD',       'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'SILVER',     'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'NIFTY',      'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nifty', 'expiry_count' => 4, 'expiry_mode' => 'monthly_pinned'],
            ['name' => 'BANKNIFTY',  'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'FINNIFTY',   'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa'],
            ['name' => 'MIDCPNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa'],
            ['name' => 'SENSEX',     'opt' => 'bse_fo', 'fut' => ['bse_fo', 'IF'],     'session' => 'nse'],

            // Single-stock F&O. Own session key = own scheduled run = own mutex, so these run
            // CONCURRENTLY and do NOT extend the index cycle. Measured 2026-07-17: each stock is
            // ~400-530 legs (NOT the ~200 first estimated) — RELIANCE 524, TCS 526, ICICIBANK 534,
            // ADANIENT 422, HDFCBANK 418. All five = ~2,424 legs ≈ the size of the whole NSE index
            // cycle, on the same sidecar that already times out. So they are SPLIT across two runs
            // (~1,050 + ~1,374 legs) and rolled out in stages: enable 'nse_stk' (RELIANCE+TCS) first,
            // watch the sidecar hold a full session, THEN enable 'nse_stk2' (HDFCBANK/ICICIBANK/
            // ADANIENT). Both are monthly-only (no weeklies). Enablement = add the session to the
            // routes/console.php capture foreach; PREPARED here but not yet on prod (prod still runs
            // ['nse','mcx'] only — nse_stk itself is not live there yet).
            ['name' => 'RELIANCE',   'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTSTK'], 'session' => 'nse_stk'],
            ['name' => 'TCS',        'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTSTK'], 'session' => 'nse_stk'],
            ['name' => 'ICICIBANK',  'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTSTK'], 'session' => 'nse_stk2'],
            ['name' => 'HDFCBANK',   'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTSTK'], 'session' => 'nse_stk2'],
            ['name' => 'ADANIENT',   'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTSTK'], 'session' => 'nse_stk2'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Primitive Layer v2 (MSC — MK-1_PRIMITIVE_LAYER_V2.md)
    |--------------------------------------------------------------------------
    | Versioned, per-instrument config for the option-chain primitives the Archetype
    | Engine consumes. Two independent stamps: `primitives_version` bumps on any §1–6
    | FORMULA change; `band_config.version` bumps when the per-instrument band / θ
    | constants below are re-tuned (far more often). Both are stamped onto every
    | PrimitiveSet so stored structure is never silently reinterpreted.
    |
    | The band params are the §7 STARTING proposals — uncalibrated guesses, NOT frozen.
    | They will be replaced by the 5-day band-concentration sweep before any archetype
    | is surfaced (the architecture-review calibrate-before-surface gate). θ_defend /
    | θ_cover are per-segment because commodities reach +70–125% intraday OI change vs
    | indices <±15% (validation §6). See docs/MK-1_PRIMITIVE_LAYER_V2.md §7–8.
    */
    'primitives' => [
        'primitives_version' => 'pl-v2.0',

        'band_config' => [
            'version' => 'bc-2026-06-25.0',

            // m = moneyness target (primary); m_max = moneyness cap (anti-dilution);
            // min_side = strike-count floor per side (anti ATM-collapse / sparse grid);
            // theta_defend/theta_cover = §6 relative-ΔOI thresholds; min_open_oi = §6
            // baseline-OI floor that suppresses ratio blow-up on an illiquid open.
            'default' => [
                'm' => 0.03, 'm_max' => 0.06, 'min_side' => 4,
                'theta_defend' => 0.15, 'theta_cover' => 0.15, 'min_open_oi' => 1,
            ],

            // Per-symbol overrides (merged over default). Indices inherit the default
            // index profile; only commodities and any future per-symbol tuning live here.
            'symbols' => [
                'NATURALGAS' => ['m' => 0.05, 'm_max' => 0.10, 'min_side' => 6, 'theta_defend' => 0.40, 'theta_cover' => 0.40],
                'CRUDEOIL' => ['m' => 0.05, 'm_max' => 0.08, 'min_side' => 4, 'theta_defend' => 0.40, 'theta_cover' => 0.40],
            ],
        ],

        // Archetype classifier thresholds (WS3). The ArchetypeRegistry cascade references these
        // by key; the config-lint test asserts every referenced key exists here. All values are
        // EXPERIMENTAL / uncalibrated (architecture-review §3) — the zone bounds, concentration
        // floor, mid-band and θ_pin are replaced by the calibration sweep before any archetype
        // is surfaced. `thresholds_version` is stamped alongside the registry version.
        'thresholds' => [
            'version' => 'th-2026-06-25.0',
            'zone_res' => 0.75,            // spotPos ≥ → price at resistance
            'zone_sup' => 0.25,            // spotPos ≤ → price at support
            'concentration_floor' => 0.40, // §3 clarity gate for intact roof/shelf
            'mid_low' => 0.40,             // compression: spot sits mid-channel …
            'mid_high' => 0.60,            // … between these bounds
            'pin_dte_max' => 1,            // pinned only within 1 DTE of expiry
            'theta_pin' => 0.005,          // |spot − maxPain| / spot < this → max-pain magnet
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Historical-candle source (MFE/MAE seam — MFE-2)
    |--------------------------------------------------------------------------
    | Which MarketDataProvider backs ComputeExecutionExcursionAction. 'fake' returns
    | no candles (MFE/MAE degrades to null) — the safe default until the SmartAPI
    | Historical Data key is confirmed (run `php artisan smartapi:probe-candles`).
    | 'smartapi' uses live getCandleData (it logs in with the Historical Data app key
    | from config('brokerfeed.smartapi.historical_api_key') — a global market-data
    | session, not per-user).
    */
    'candle' => [
        'provider' => env('MARKETDATA_CANDLE_PROVIDER', 'fake'), // fake | smartapi
    ],

    /*
    |--------------------------------------------------------------------------
    | Greeks / IV (derive-on-read — OptionGreeksCalculator, Black-76)
    |--------------------------------------------------------------------------
    | IV + greeks are NOT stored; they are recomputed from captured option LTPs + the
    | front-future reference, so a re-tuned rate/model re-derives historical captures
    | cleanly. The rate and the maths are the option library's (config/option_rules.json › pricing, Black76). expiry_close
    | resolves an expiry DATE to the session-close instant per exchange segment (IST), which
    | sets the time-to-expiry; commodities settle late, indices at 15:30.
    */
    'greeks' => [
        'min_year_fraction' => 1e-5,
        'expiry_close' => [
            'nse_fo' => '15:30',
            'bse_fo' => '15:30',
            'mcx_fo' => '23:30',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Bhavcopy EOD backfill (MD-2 ③)
    |--------------------------------------------------------------------------
    | Historical (EOD) option-chain OI from free exchange bhavcopy archives, written
    | as source='bhavcopy' captures. NSE/BSE use the SEBI UDiFF format; MCX has its
    | own schema and an AJAX download endpoint (set MCX_BHAVCOPY_URL once verified).
    | URLs/headers must be verified on a real trading date.
    */
    'backfill' => [
        'underlyings' => [
            'NIFTY' => 'nse', 'BANKNIFTY' => 'nse', 'FINNIFTY' => 'nse', 'SENSEX' => 'bse',
            'NATURALGAS' => 'mcx', 'CRUDEOIL' => 'mcx',
        ],
        // Underlyings whose EVERY expiry is kept each day (weekly, monthly, long-dated), not only the nearest one:
        // research / backtests need the whole chain (owner 2 Dec 2026, D-N2: NIFTY only for now).
        'all_expiries' => array_values(array_filter(explode(',', (string) env('MARKETDATA_BHAVCOPY_ALL_EXPIRIES', 'NIFTY')))),
        'sources' => [
            'nse' => [
                'type' => 'udiff', 'segment' => 'nse_fo', 'eod' => '15:30', 'zipped' => true,
                'url' => 'https://nsearchives.nseindia.com/content/fo/BhavCopy_NSE_FO_0_0_0_{Ymd}_F_0000.csv.zip',
                // UDiFF exists from Jan 2024; earlier days only in NSE's legacy format (2 Dec 2026)
                'fallback' => 'nse_legacy',
            ],
            'nse_legacy' => [
                'type' => 'nse_legacy', 'segment' => 'nse_fo', 'eod' => '15:30',
                'url' => 'https://nsearchives.nseindia.com/content/historical/DERIVATIVES/{Y}/{MON}/fo{d}{MON}{Y}bhav.csv.zip',
            ],
            'bse' => [
                'type' => 'udiff', 'segment' => 'bse_fo', 'eod' => '15:30', 'zipped' => false,
                'url' => 'https://www.bseindia.com/download/BhavCopy/Derivative/BhavCopy_BSE_FO_0_0_0_{Ymd}_F_0000.CSV',
            ],
            // MCX's site is behind Akamai bot protection (403 to server requests), so
            // automated download isn't viable; forward MCX OI is captured via Kotak.
            // Set MCX_BHAVCOPY_URL only if a reachable mirror is found.
            'mcx' => [
                'type' => 'mcx', 'segment' => 'mcx_fo', 'eod' => '23:30', 'zipped' => false,
                'url' => env('MCX_BHAVCOPY_URL', ''),
            ],
        ],
    ],

    // Price Structure derivation refresh (structure:refresh) — keeps stored structure_facts caught up
    // with the candle feed so the market pages' swings / BOS / CHoCH / zones don't lag price. It runs
    // the detection chain over the FULL series per (symbol, timeframe): FactId hashes each bar's
    // ordinal index within the loaded window, so only a stable window start yields stable ids — the
    // full series is the one always-stable window, making every re-run idempotent (no duplicate facts).
    'structure' => [
        'enabled' => (bool) env('STRUCTURE_REFRESH_ENABLED', false),
        // Empty = track the capture watch set (capture.underlyings) automatically.
        'symbols' => array_values(array_filter(array_map('trim', explode(',', (string) env('STRUCTURE_REFRESH_SYMBOLS', ''))))),
        // The timeframes the market page reads: m15 detail + h1/h4/d1 higher-timeframe alignment.
        'timeframes' => array_values(array_filter(array_map('trim', explode(',', (string) env('STRUCTURE_REFRESH_TIMEFRAMES', 'm15,h1,h4,d1'))))),
    ],

    'options' => [
        /*
         * How far forward a captured option expiry may sit and still be granted canonical identity.
         *
         * Bounds the identity plane to contracts within the research horizon, and stops a defect in
         * captured data becoming a permanent phantom instrument — two historical series carry a
         * mis-stamped 2036 expiry that would otherwise mint ~400 instruments for contracts that
         * never existed. Raise it if a genuinely long-dated series is ever collected.
         */
        'identity_horizon_days' => (int) env('OPTION_IDENTITY_HORIZON_DAYS', 400),

        /*
         * There is deliberately NO strike band and NO expiry-count limit here.
         *
         * Identity, collection and research are independent: identity records what exists,
         * policy decides what is collected, a strategy decides what is used. An "ATM ±10" or
         * "front 4" rule in this layer would be a research assumption frozen into the foundation —
         * and tomorrow's condor, ratio spread or far OTM hedge could not be researched on contracts
         * the platform demonstrably captured today. Identity rows are tiny next to market data and
         * must never be the limiting factor.
         */

        /*
         * Register canonical identity for a newly-seen option contract during live capture, at the
         * moment it is first observed.
         *
         * This is normal operation. The historical scan (`market:seed-option-identity`) stays
         * callable for recovery and backfill, but is no longer how identity arrives — a contract
         * captured today should be addressable today, not whenever someone next remembers to scan.
         *
         * Costs one indexed lookup per capture in the steady state, and can never fail a capture:
         * option data is non-backfillable, identity is fully recoverable, so the capture wins.
         */
        'register_identity_on_capture' => (bool) env('OPTION_REGISTER_IDENTITY_ON_CAPTURE', true),
    ],

];
