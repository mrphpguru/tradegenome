# Market Domain — Database Schema

> **Date:** 2026-07-28 · **Implements:** `MARKET_DOMAIN_MODEL.md` as revised by the two sign-off
> reviews · **Target:** MySQL 8
>
> This is the physical schema for the frozen domain model. It is organised by plane, and every table
> states which plane it belongs to, because the planes have different rules about who may write them.
>
> **No migration path is described here.** Per the model's own instruction, this is designed for
> correctness first; reconciliation with today's tables is a separate exercise.

---

## 0 · Conventions and hard rules

These are not style preferences. Each one closes a defect this platform has already paid for.

| Rule | Why |
|---|---|
| **Every instant column is `DATETIME`, never `TIMESTAMP`** | `TIMESTAMP` is reinterpreted by the connection's session timezone. That is the exact mechanism that shifted candles +5:30 between prod and dev and made chains and bars unjoinable |
| **Every instant is UTC.** Column suffix `_utc` where ambiguity is possible | Local time is derived from the venue at read time |
| **Two distinct instants** — `venue_time` (when it happened) and `received_at` (when we learned) | Their difference is latency, a data-quality signal |
| **Fact tables carry no foreign keys** | MySQL forbids FKs on partitioned tables. Integrity is enforced at the single ingest chokepoint |
| **Every unique key on a partitioned table includes the partition column** | MySQL requirement |
| **Money/price: `DECIMAL`, never float** | — |
| Charset `utf8mb4`, collation `utf8mb4_0900_ai_ci` | project standard |

**Capability vocabulary** (closed set, extend deliberately):

```
tradeable · bars · quotes · book · depth · open_interest · funding_rate
corporate_actions · coupon · settlement_price · greeks
```

---

## 1 · Reference Data plane

Slow-moving truth about venues and contract specifications. Written by scrip-master import and by
hand. Read by everything.

### 1.1 `venues`

```sql
CREATE TABLE venues (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code        VARCHAR(24)  NOT NULL,          -- NSE · BSE · MCX · NSE-IX · CME · BINANCE · OTC
    name        VARCHAR(120) NOT NULL,
    kind        VARCHAR(16)  NOT NULL,          -- exchange | otc | vendor
    country     CHAR(2)          NULL,          -- NULL for OTC / global crypto
    timezone    VARCHAR(64)  NOT NULL,          -- IANA, e.g. Asia/Kolkata
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL,
    updated_at  DATETIME     NOT NULL,
    UNIQUE KEY venues_code_uq (code)
);
```

`OTC` is a real row, not a null. Spot forex has no exchange and the schema says so positively.

### 1.2 `session_schedules` · `trading_days`

```sql
CREATE TABLE session_schedules (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    venue_id       BIGINT UNSIGNED NOT NULL,
    code           VARCHAR(32)  NOT NULL,       -- nse_equity · nse_fo · mcx_evening · crypto_24x7
    name           VARCHAR(120) NOT NULL,
    is_continuous  TINYINT(1)   NOT NULL DEFAULT 0,   -- crypto: no trading-day rows needed
    default_open   TIME             NULL,       -- venue-local; UTC resolved per day below
    default_close  TIME             NULL,
    created_at     DATETIME NOT NULL,
    updated_at     DATETIME NOT NULL,
    UNIQUE KEY session_schedules_uq (venue_id, code),
    CONSTRAINT session_schedules_venue_fk FOREIGN KEY (venue_id) REFERENCES venues (id)
);

CREATE TABLE trading_days (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    schedule_id    BIGINT UNSIGNED NOT NULL,
    trade_date     DATE         NOT NULL,       -- venue-local calendar date
    is_trading_day TINYINT(1)   NOT NULL,
    open_utc       DATETIME         NULL,       -- resolved UTC — handles DST for global venues
    close_utc      DATETIME         NULL,
    special        VARCHAR(32)      NULL,       -- muhurat · half_day · expiry
    source         VARCHAR(24)  NOT NULL,       -- circular | vendor | inferred
    created_at     DATETIME NOT NULL,
    updated_at     DATETIME NOT NULL,
    UNIQUE KEY trading_days_uq (schedule_id, trade_date),
    KEY trading_days_open_idx (open_utc),
    CONSTRAINT trading_days_schedule_fk FOREIGN KEY (schedule_id) REFERENCES session_schedules (id)
);
```

`is_continuous` means crypto stores **one schedule row, not 365 trading-day rows a year**.
Storing `open_utc`/`close_utc` rather than local times is what makes CME's DST transitions correct
without special-casing.

### 1.3 `products` — the contract specification

```sql
CREATE TABLE products (
    id                         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    venue_id                   BIGINT UNSIGNED NOT NULL,
    primary_asset_id           BIGINT UNSIGNED     NULL,   -- NULL only for spread products
    session_schedule_id        BIGINT UNSIGNED NOT NULL,
    code                       VARCHAR(48)  NOT NULL,      -- NIFTY_OPT_WEEKLY · CRUDEOIL_FUT · ES
    name                       VARCHAR(160) NOT NULL,
    kind                       VARCHAR(16)  NOT NULL,      -- cash|future|option|perpetual|spread|index|rate|fund
    quote_currency             CHAR(8)      NOT NULL,      -- INR · USD · USDT
    tick_size                  DECIMAL(18,8)    NULL,
    contract_size              DECIMAL(18,8)    NULL,      -- lot size / multiplier
    settlement                 VARCHAR(16)      NULL,      -- cash | physical
    exercise_style             VARCHAR(16)      NULL,      -- european | american
    expiry_rule                VARCHAR(48)      NULL,      -- weekly_thursday | monthly_last_thursday | none
    settles_against_product_id BIGINT UNSIGNED  NULL,      -- family-level default (see §2.3)
    is_active                  TINYINT(1)   NOT NULL DEFAULT 1,
    created_at                 DATETIME NOT NULL,
    updated_at                 DATETIME NOT NULL,
    UNIQUE KEY products_uq (venue_id, code),
    KEY products_kind_idx (kind),
    CONSTRAINT products_venue_fk    FOREIGN KEY (venue_id)            REFERENCES venues (id),
    CONSTRAINT products_schedule_fk FOREIGN KEY (session_schedule_id) REFERENCES session_schedules (id),
    CONSTRAINT products_asset_fk    FOREIGN KEY (primary_asset_id)    REFERENCES assets (id)
);
```

Specs live here — once per family, not copied onto ~1,900 option rows where they would drift.

### 1.4 `product_capabilities`

```sql
CREATE TABLE product_capabilities (
    product_id BIGINT UNSIGNED NOT NULL,
    capability VARCHAR(32)     NOT NULL,
    PRIMARY KEY (product_id, capability),
    CONSTRAINT product_capabilities_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
);
```

**Declared, never inferred.** This is the "*can* it have depth?" half of the three-way separation.

### 1.5 `corporate_actions`

```sql
CREATE TABLE corporate_actions (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    asset_id          BIGINT UNSIGNED NOT NULL,
    ex_date           DATE            NOT NULL,
    action_type       VARCHAR(24)     NOT NULL,   -- split | bonus | dividend | merger | demerger
    ratio_from        DECIMAL(18,6)       NULL,
    ratio_to          DECIMAL(18,6)       NULL,
    amount            DECIMAL(18,6)       NULL,
    adjustment_factor DECIMAL(20,12)      NULL,   -- the multiplier applied ON READ
    source            VARCHAR(24)     NOT NULL,
    created_at        DATETIME NOT NULL,
    updated_at        DATETIME NOT NULL,
    KEY corporate_actions_asset_idx (asset_id, ex_date),
    CONSTRAINT corporate_actions_asset_fk FOREIGN KEY (asset_id) REFERENCES assets (id)
);
```

> **Invariant:** raw prices are never mutated. Adjustment is applied on read from this table.

---

## 2 · Core Domain — identity

### 2.1 `assets`

```sql
CREATE TABLE assets (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    symbol      VARCHAR(64)  NOT NULL,          -- NIFTY50 · GOLD · RELIANCE · BTC · EUR
    name        VARCHAR(160) NOT NULL,
    asset_class VARCHAR(24)  NOT NULL,          -- equity|index_basket|commodity|currency|crypto|rate
    country     CHAR(2)          NULL,
    issuer      VARCHAR(160)     NULL,          -- meaningful for equities, NULL for crude oil
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL,
    updated_at  DATETIME NOT NULL,
    UNIQUE KEY assets_uq (symbol, asset_class)
);
```

**Global and venue-free.** `GOLD` is one row; MCX and COMEX gold are two instruments referencing it.
This is what makes cross-venue correlation a join rather than a string-matching project.

### 2.2 `instruments`

```sql
CREATE TABLE instruments (
    id                            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id                    BIGINT UNSIGNED NOT NULL,
    canonical_key                 VARCHAR(180) NOT NULL,   -- NSE:NIFTY:OPT:2026-07-28:24000:CE
    symbol                        VARCHAR(96)  NOT NULL,
    display_name                  VARCHAR(160)     NULL,
    kind                          VARCHAR(16)  NOT NULL,   -- denormalised from product, for query speed
    expiry_date                   DATE             NULL,   -- NULL: cash, index, perpetual, fund
    strike                        DECIMAL(18,6)    NULL,   -- options only
    option_type                   CHAR(2)          NULL,   -- CE | PE
    settles_against_instrument_id BIGINT UNSIGNED  NULL,   -- §2.3
    lot_size                      INT UNSIGNED     NULL,   -- override; else inherit product
    tick_size                     DECIMAL(18,8)    NULL,   -- override; else inherit product
    listed_on                     DATE             NULL,
    delisted_on                   DATE             NULL,
    first_seen                    DATE             NULL,
    last_seen                     DATE             NULL,
    is_active                     TINYINT(1)   NOT NULL DEFAULT 1,
    created_at                    DATETIME NOT NULL,
    updated_at                    DATETIME NOT NULL,

    UNIQUE KEY instruments_canonical_uq (canonical_key),
    KEY instruments_product_expiry_idx (product_id, expiry_date),
    KEY instruments_chain_idx (product_id, expiry_date, strike, option_type),   -- the chain projection
    KEY instruments_kind_active_idx (kind, is_active),
    KEY instruments_expiry_idx (expiry_date),
    CONSTRAINT instruments_product_fk FOREIGN KEY (product_id) REFERENCES products (id),
    CONSTRAINT instruments_settles_fk FOREIGN KEY (settles_against_instrument_id) REFERENCES instruments (id)
);
```

**Identity is immutable and dated.** `NIFTY 28JUL26 FUT` means one thing forever. Front-month is a
derived role and appears nowhere in this table.

`instruments_chain_idx` is the index the OptionChain read model runs on.

### 2.3 Settlement reference — self-referencing, non-polymorphic

Collapsing Reference Series into `instruments` turned a polymorphic reference into a plain
self-referencing FK. This is the concrete payoff of that reversal.

| Contract | `settles_against_instrument_id` → |
|---|---|
| `NIFTY 28JUL26 24000 CE` | the `NIFTY 50` instrument (`kind=index`) |
| `CRUDEOIL 19AUG26 CE` | the `CRUDEOIL 19AUG26 FUT` instrument |
| `BTCUSDT-PERP` | the BTC composite index instrument (`kind=index`) |
| `RELIANCE 31JUL26 FUT` | the `RELIANCE-EQ` instrument |

### 2.4 `instrument_assets` — roles, plural

```sql
CREATE TABLE instrument_assets (
    instrument_id BIGINT UNSIGNED NOT NULL,
    asset_id      BIGINT UNSIGNED NOT NULL,
    role          VARCHAR(8)      NOT NULL,     -- base | quote | leg
    ordinal       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (instrument_id, role, ordinal),
    KEY instrument_assets_asset_idx (asset_id),
    CONSTRAINT instrument_assets_instrument_fk FOREIGN KEY (instrument_id) REFERENCES instruments (id) ON DELETE CASCADE,
    CONSTRAINT instrument_assets_asset_fk      FOREIGN KEY (asset_id)      REFERENCES assets (id)
);
```

`EUR/USD` → base EUR, quote USD. A single `underlying_id` could not express this.

### 2.5 `instrument_capabilities` — resolved

```sql
CREATE TABLE instrument_capabilities (
    instrument_id BIGINT UNSIGNED NOT NULL,
    capability    VARCHAR(32)     NOT NULL,
    PRIMARY KEY (instrument_id, capability),
    KEY instrument_capabilities_cap_idx (capability),
    CONSTRAINT instrument_capabilities_fk FOREIGN KEY (instrument_id) REFERENCES instruments (id) ON DELETE CASCADE
);
```

Resolved from `kind + product + venue`, regenerated whenever the product changes. Engines branch on
capability, never on `kind` — and `instrument_capabilities_cap_idx` makes "every instrument with
depth" a direct scan for screeners.

---

## 3 · Core Domain — facts

**One fact, one owner.** Every table below keys on `instrument_id`. No fact is stored on a convenient
neighbour — which is the rule the current implementation violates by keeping a future's open interest
on an option-chain snapshot.

### 3.1 `instrument_bars`

```sql
CREATE TABLE instrument_bars (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    instrument_id BIGINT UNSIGNED NOT NULL,
    granularity   VARCHAR(8)      NOT NULL,     -- m1 | m5 | m15 | h1 | h4 | d1
    ts_utc        DATETIME        NOT NULL,     -- bar OPEN instant, UTC
    open          DECIMAL(18,6)   NOT NULL,
    high          DECIMAL(18,6)   NOT NULL,
    low           DECIMAL(18,6)   NOT NULL,
    close         DECIMAL(18,6)   NOT NULL,
    volume        BIGINT UNSIGNED     NULL,
    open_interest BIGINT UNSIGNED     NULL,     -- derivatives only
    provider      VARCHAR(24)     NOT NULL,
    grade         TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- provenance: live > repaired > derived
    revision      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL,
    updated_at    DATETIME NOT NULL,

    PRIMARY KEY (id, ts_utc),
    UNIQUE KEY instrument_bars_uq (instrument_id, granularity, ts_utc),
    KEY instrument_bars_scan_idx (granularity, ts_utc)
)
PARTITION BY RANGE (YEAR(ts_utc)) (
    PARTITION p2024 VALUES LESS THAN (2025),
    PARTITION p2025 VALUES LESS THAN (2026),
    PARTITION p2026 VALUES LESS THAN (2027),
    PARTITION p2027 VALUES LESS THAN (2028),
    PARTITION pmax  VALUES LESS THAN MAXVALUE
);
```

**`m1` is the single source of truth. Higher granularities are derived and rebuildable** — never
hand-maintained, which is how NIFTY `m15` came to stop six days before `m1` did.

Index instruments (`kind=index`) store their published OHLC here. That is the payoff of collapsing
Reference Series: NIFTY 50 and RELIANCE bars come from one table, through one call.

### 3.2 `instrument_quotes` — the high-volume table

```sql
CREATE TABLE instrument_quotes (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    instrument_id  BIGINT UNSIGNED NOT NULL,
    ts_utc         DATETIME        NOT NULL,    -- venue time of the observation
    ltp            DECIMAL(18,6)       NULL,
    bid            DECIMAL(18,6)       NULL,
    ask            DECIMAL(18,6)       NULL,
    bid_qty        INT UNSIGNED        NULL,
    ask_qty        INT UNSIGNED        NULL,
    volume         BIGINT UNSIGNED     NULL,
    open_interest  BIGINT UNSIGNED     NULL,
    lower_circuit  DECIMAL(18,6)       NULL,
    upper_circuit  DECIMAL(18,6)       NULL,
    observation_id BIGINT UNSIGNED     NULL,    -- REQUIRED for cross-sectional captures
    provider       VARCHAR(24)     NOT NULL,
    created_at     DATETIME NOT NULL,

    PRIMARY KEY (id, ts_utc),
    UNIQUE KEY instrument_quotes_uq (instrument_id, ts_utc, provider),
    KEY instrument_quotes_observation_idx (observation_id),
    KEY instrument_quotes_latest_idx (instrument_id, ts_utc DESC)
)
PARTITION BY RANGE COLUMNS (ts_utc) (
    PARTITION p2026_07 VALUES LESS THAN ('2026-08-01'),
    PARTITION p2026_08 VALUES LESS THAN ('2026-09-01'),
    PARTITION pmax     VALUES LESS THAN (MAXVALUE)
);
```

**This is where the option chain lands.** Each strike leg is an instrument; a board capture writes N
rows sharing one `observation_id`. Monthly partitions because retention here is measured in months,
not years — see §7.

### 3.3 `instrument_depth`

```sql
CREATE TABLE instrument_depth (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    instrument_id  BIGINT UNSIGNED NOT NULL,
    ts_utc         DATETIME        NOT NULL,
    book           JSON            NOT NULL,    -- {bids:[{price,qty,orders}],asks:[...]}
    observation_id BIGINT UNSIGNED     NULL,
    provider       VARCHAR(24)     NOT NULL,
    created_at     DATETIME NOT NULL,
    PRIMARY KEY (id, ts_utc),
    UNIQUE KEY instrument_depth_uq (instrument_id, ts_utc, provider)
)
PARTITION BY RANGE COLUMNS (ts_utc) (
    PARTITION p2026_07 VALUES LESS THAN ('2026-08-01'),
    PARTITION pmax     VALUES LESS THAN (MAXVALUE)
);
```

JSON rather than a levels table: the book is always read whole, never queried by level. Depth is the
shortest-retention fact in the system.

### 3.4 `instrument_settlements`

```sql
CREATE TABLE instrument_settlements (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    instrument_id    BIGINT UNSIGNED NOT NULL,
    trade_date       DATE            NOT NULL,
    settlement_price DECIMAL(18,6)   NOT NULL,
    open_interest    BIGINT UNSIGNED     NULL,
    source           VARCHAR(24)     NOT NULL,   -- bhavcopy | exchange | broker
    created_at       DATETIME NOT NULL,
    updated_at       DATETIME NOT NULL,
    UNIQUE KEY instrument_settlements_uq (instrument_id, trade_date),
    KEY instrument_settlements_date_idx (trade_date)
);
```

Exchange-published, once per session. **The independent source that certifies the bar store** — today
the warehouse certifies itself, which is why its completeness scorer can be wrong in both directions.

---

## 4 · Acquisition plane

### 4.1 `observations`

```sql
CREATE TABLE observations (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    provider          VARCHAR(24)  NOT NULL,
    scope_kind        VARCHAR(24)  NOT NULL,     -- option_chain | depth_batch | breadth | single
    scope_ref         VARCHAR(120)     NULL,     -- e.g. product_id:expiry
    venue_time        DATETIME(3)      NULL,
    received_at       DATETIME(3)  NOT NULL,
    expected_members  INT UNSIGNED     NULL,
    observed_members  INT UNSIGNED     NULL,
    status            VARCHAR(12)  NOT NULL,     -- ok | partial | failed
    created_at        DATETIME NOT NULL,
    KEY observations_scope_idx (scope_kind, scope_ref, venue_time),
    KEY observations_received_idx (received_at)
);
```

**Simultaneity is recorded, never inferred.** Comparing open interest across 400 strikes is only
valid if they were observed together; `observation_id` makes that guarantee queryable.
`expected_members` vs `observed_members` gives per-capture completeness at leg level — the thing
capture-level scoring cannot express.

### 4.2 `provider_instruments` — the only place symbology exists

```sql
CREATE TABLE provider_instruments (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    provider         VARCHAR(24)  NOT NULL,      -- smartapi | kotak | fyers | dhan
    instrument_id    BIGINT UNSIGNED NOT NULL,
    provider_token   VARCHAR(64)  NOT NULL,
    provider_symbol  VARCHAR(96)      NULL,
    provider_segment VARCHAR(24)      NULL,      -- nse_fo · NFO · NSE_FO — provider's own spelling
    raw_meta         JSON             NULL,
    is_active        TINYINT(1)   NOT NULL DEFAULT 1,
    last_verified_at DATETIME         NULL,
    created_at       DATETIME NOT NULL,
    updated_at       DATETIME NOT NULL,
    UNIQUE KEY provider_instruments_token_uq (provider, provider_token),
    UNIQUE KEY provider_instruments_map_uq (provider, instrument_id),
    CONSTRAINT provider_instruments_fk FOREIGN KEY (instrument_id) REFERENCES instruments (id)
);
```

> **Invariant:** no domain table, query or config outside this table may contain a broker symbol,
> token or segment string. This is the table that would have prevented three chain providers each
> implementing their own spot symbology, one of them wrongly.

### 4.3 `provider_capabilities`

```sql
CREATE TABLE provider_capabilities (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    provider     VARCHAR(24) NOT NULL,
    venue_id     BIGINT UNSIGNED NOT NULL,
    fact_type    VARCHAR(24) NOT NULL,          -- bars | quotes | depth | oi | settlement
    granularity  VARCHAR(8)      NULL,
    max_history_days INT UNSIGNED NULL,
    is_active    TINYINT(1)  NOT NULL DEFAULT 1,
    UNIQUE KEY provider_capabilities_uq (provider, venue_id, fact_type, granularity)
);
```

Provider capability is **data, not code** — which is what makes "SmartAPI has no live feed key" and
"Kotak has no historical candles" configuration rather than branches.

---

## 5 · Operational Policy plane

Has **no domain consumer** — which is exactly why it lives outside the Core.

```sql
CREATE TABLE collection_policies (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    scope_type           VARCHAR(16)  NOT NULL,     -- product | instrument
    scope_id             BIGINT UNSIGNED NOT NULL,
    fact_type            VARCHAR(24)  NOT NULL,
    granularity          VARCHAR(8)       NULL,
    cadence_seconds      INT UNSIGNED     NULL,
    history_depth_days   INT UNSIGNED     NULL,     -- NULL = forward-only
    retention_days       INT UNSIGNED     NULL,     -- NULL = permanent
    provider_precedence  JSON         NOT NULL,     -- ["smartapi","fyers","kotak"]
    is_prospective_only  TINYINT(1)   NOT NULL DEFAULT 0,
    is_active            TINYINT(1)   NOT NULL DEFAULT 1,
    created_at           DATETIME NOT NULL,
    updated_at           DATETIME NOT NULL,
    UNIQUE KEY collection_policies_uq (scope_type, scope_id, fact_type, granularity)
);
```

**`is_prospective_only` is the most important column here.** Intraday open interest, market depth,
and per-contract history for expired derivatives cannot be acquired retroactively at any price. For
those, *not collecting today is a permanent loss*; for bars it is merely a backfill. The schema must
be able to say which is which.

Governance tables (`sync_runs`, `sync_checkpoints`, `data_gaps`, `provider_health_checks`,
`certifications`) sit in this plane. Certification must be **recomputable for any past day** and
validated against `instrument_settlements` — not against the pipeline being certified.

---

## 6 · Derived plane and Read Models

**Derived facts** (structure facts, greeks, continuous series, primitives) each carry the version of
the logic and inputs that produced them, and may be dropped and rebuilt at any time. They are never a
source of truth. Existing `option_structure_facts` is the reference shape.

**Read Models have no storage of their own.** `OptionChain`, `OrderBook`, `LatestState`, `Breadth`,
`Sector`, `HeatMap` are projections over the tables above:

```sql
-- OptionChain(product, expiry, as_of)
SELECT i.strike, i.option_type, q.ltp, q.open_interest, q.volume, q.bid, q.ask
FROM instruments i
JOIN instrument_quotes q ON q.instrument_id = i.id
WHERE i.product_id = ? AND i.expiry_date = ?
  AND q.observation_id = ?        -- one observation ⇒ simultaneity guaranteed
ORDER BY i.strike, i.option_type;
```

If `LatestState` becomes a hot path, it is materialised as a cache **derived from these tables** —
never as a second source of truth.

---

## 7 · Volume, partitioning, and an honest limit

The chain-to-instrument unpacking has a real cost that must be stated rather than discovered.

| | Today (cross-section) | This schema (per-instrument) |
|---|---|---|
| One NIFTY board, one minute | 1 capture + ~476 strike rows | ~952 quote rows (CE and PE are separate instruments) |
| NIFTY, 4 expiries, one session | ~714k strike rows | **~1.4M quote rows** |
| Nine underlyings, one session | ~2M | **~3–4M rows/day** |
| One year | ~500M | **~750M–1B rows/year** |

**That is a genuinely large table for MySQL**, and pretending otherwise would be dishonest.

Three mitigations, in order of preference:

1. **Monthly partitions on `instrument_quotes`** with a rollup: keep minute-level fine data for
   ~90 days, then aggregate to 5-minute and drop the fine partition. `DROP PARTITION` is instant;
   `DELETE` at this scale is not.
2. **Only collect what policy authorises.** ~1,900 NIFTY option instruments exist; whether all of
   them need minute quotes is a `collection_policies` decision. Identity for all, facts for the
   necessary — this is what makes the model survivable.
3. **If the fine-grained plane outgrows MySQL**, it is replaceable independently — a columnar or
   time-series store behind the same read contract. The domain model does not care, which is
   precisely why the model was frozen before the storage engine was chosen.

**The trade-off, stated plainly:** the cross-section is cheaper to write; per-instrument is far more
capable to read (per-strike OI history, greeks over time, and a chain that is a *guaranteed*
simultaneous board rather than an assumed one). We are paying write volume to buy query power, and
that is the right trade for an analytics platform — but it must be budgeted, not stumbled into.

---

## 8 · Invariants enforced by this schema

| # | Invariant | Mechanism |
|---|---|---|
| 1 | A fact belongs to exactly one entity | Every fact table keys on `instrument_id`; no `future_*` columns anywhere |
| 2 | Every instant is UTC and cannot be reinterpreted | `DATETIME`, never `TIMESTAMP` |
| 3 | Instrument identity is immutable | `canonical_key` unique; roles are derived, never stored |
| 4 | Provider identity never escapes | Symbology confined to `provider_instruments` |
| 5 | Capability is declared, not discovered | `product_capabilities` → `instrument_capabilities` |
| 6 | Settlement reference is explicit | `instruments.settles_against_instrument_id` |
| 7 | Derived facts are reproducible | version columns on every derived table |
| 8 | Raw prices are never mutated | `corporate_actions.adjustment_factor`, applied on read |
| 9 | Simultaneity is recorded | `observations` + `observation_id` on cross-sectional facts |
| 10 | Sparsity is normal | Absent product ⇒ no rows. No nullable placeholders |
| 11 | m1 is the SSOT | Higher granularities derived and rebuildable |
| 12 | The Market Domain never learns about a user | **No `user_id` appears anywhere in this schema** |

Invariant 12 is the guard rail. If a `user_id` ever appears in these tables, the boundary has been
breached and the Market Domain has begun becoming the whole application.
