# Market Onboard Page — Canonical

> **Status:** SHIPPED (v1) · **Date:** 2026-08-03  
> **Route:** `/admin/system/market-data`  
> **Governs:** employee-facing collection onboarding  
> **Depends on:** [`MARKET_DATA_POLICY.md`](MARKET_DATA_POLICY.md), [`MARKET_DOMAIN_MODEL.md`](MARKET_DOMAIN_MODEL.md), [`MARKET_DATA_CONTROL_CENTER.md`](MARKET_DATA_CONTROL_CENTER.md)

---

## 1 · What this page is

A layman control surface so an employee can:

1. **Search** a market name (Google-like typeahead).
2. **Tick** what TradeGenome should store (cash / index / continuous / futures / options).
3. **Confirm** with a daily-volume estimate.
4. **Onboard** — policies turn ON; collection starts.
5. **Stop** later — no new rows; identities and history stay.

Providers (SmartAPI / Neo / Fyers) are **never shown**. The system fills `provider_precedence` from policy P6.

This page is the primary path on `/admin/system/market-data`. The older Asset / Product / Instrument grain browser and option-chain “Market Universe” seed live under **Advanced**.

---

## 2 · Owner decisions (locked 2026-08-03)

| # | Decision |
|---|---|
| 1 | History is **per package**, not one global toggle |
| 2 | **Current month** is a rolling **role**, not a stored instrument |
| 3 | **All strikes** requires cost gate / Confirm |
| 4 | Onboard is **propose → estimate → Confirm → apply**, not silent save |
| 5 | **Cash ≠ Index** (separate packages) |
| 6 | **Options store chain boards** (quotes/OI), not OHLC candles |
| 7 | Markets in scope: Equity, Index, **Commodities (MCX first-class)**, Forex, Crypto |
| 8 | Forex/crypto: searchable; **Not available yet** if no feed — never fake success |

---

## 3 · What each tick stores

| Tick | Fact stored | History |
|---|---|---|
| Cash | Equity OHLC bars | Forward or backfill 1y/5y |
| Index | Index OHLC bars | Forward or backfill 1y/5y |
| Continuous series | Commodity continuous OHLC (MCX canonical) | Forward or backfill 1y/5y |
| Futures · Current month | Dated front future OHLC; rolls via role | **Forward only** (P4) |
| Future fixed expiry | That contract OHLC | **Forward only** (P4) |
| Options · Current / fixed | Option **chain** board | **Forward only** (P5) |

**Continuous ≠ Current month:** Continuous = stitched research/tradeable series. Current month = dated front contract that rolls (Domain Model §3.7 — never invent a `front` instrument).

**Stop** = `collection_policies.is_active` + `live_enabled` false. Never delete facts or identities.

---

## 4 · Market-type panels (Policy §5)

### Equity (ACC)
Cash · Futures (current + fixed) · Options (current + fixed) · strike/roll choices

### Index (Nifty IT)
**Index** (not Cash) · Futures · Options when catalogue has OPT*

### Commodity / MCX (CRUDEOIL, GOLD)
**Continuous** default on · no Cash · optional per-expiry futures · optional live options

### Forex / Crypto
Search allowed; onboard disabled with honest copy when vendor/feed missing (P8)

---

## 5 · Option choices

| Control | Values | Default |
|---|---|---|
| Strike scope | **Per expiry**: Near money ATM±N · All strikes | ATM±10; any All-strikes expiry requires budget Confirm |
| Keep rolling | On · Off | Off |
| Roll mode (when rolling) | Monthly only · Nearest expiry (incl. weeklies) | Monthly |
| Expiries | Listed from catalogue, ticked individually | Unticked |

Any option tick = **the board for that expiry** at the depth chosen for it, never one CE/PE.

### Per-expiry strike scope (added 2026-08-03)

Depth is set **per expiry**, not once for the whole policy, so an operator can hold the front
month in full while keeping later months cheap — e.g. *current month all strikes, next month
ATM±20, the one after ATM±10*.

How an expiry is addressed depends on the **Keep rolling** toggle, and this is the whole point of
the distinction:

- **Rolling on** → scopes are **ordinal** (`slot: 1, 2, 3`). Slot 1 always means "the front
  contract", so the depths survive an expiry roll without anyone re-editing the policy.
- **Rolling off** → scopes are **pinned** to a literal `date`. They stop collecting when that
  expiry passes rather than silently moving onto a contract nobody chose.

Rolling is a *modifier on the ticked expiries*, never a selection of its own — toggling it without
ticking an expiry onboards nothing.

**Failure direction is deliberate.** `AbstractChainCaptureProvider::applyStrikeScope()` returns the
untouched board whenever the scope is absent, full-chain, or the ATM strike could not be resolved
(e.g. no front future quote). Over-capturing wastes storage; under-capturing is unrecoverable,
because strikes that were never recorded cannot be backfilled from any provider afterwards.

ATM is resolved against the **full** board and the board is narrowed afterwards — narrowing first
would bias the ATM strike toward whichever slice happened to survive.

`atm_band: N` means **N strikes** either side of ATM (so `2N+1` strikes, `2(2N+1)` legs), not N
points.

> **MSC interaction.** The Market Structure Coach primitives are band-relative and read the option
> board. Narrowing the expiry MSC analyses would truncate its input, so the front expiry should be
> left at all strikes wherever MSC coverage matters.

---

### Also store quarterly / monthly · open positions (added 2026-12-08, owner)

Two switches on every options product, each with its own ATM ±N band (default 20), beside the expiries ticked above:

- **Quarterly** — the current quarter's expiry (the last listed expiry of Mar / Jun / Sep / Dec). In the quarter's
  last month, also the next quarter's (owner: "when March starts it will auto start the next quarter along with the
  current"). Jan–Feb → Mar; Mar → Mar + Jun; after Mar's expiry → Jun.
- **Monthly** — this month's monthly expiry (until it passes) and next month's (the insurance leg's months).
- Dates come from the broker's contract list (`instrument_master`), never typed in.

**One merged list per minute** (`OptionChainCaptureService::plannedExpiries`): the policy's own expiries (rolling
nearest-N or pinned) + quarterly + monthly. An expiry asked for more than once is captured **once**, at the wider
setting (all strikes beats a band, a wider band beats a narrower). Each capture row records the rule(s) that asked
for it in `option_chain_captures.rules` (`nearest` · `pinned` · `quarterly` · `monthly` · `held`). The existing
`capture_unique` (underlying, expiry, minute, source) keeps one board per minute; strikes are one row each in it.

**Open positions widen the band**: a strike held by an open position (Sentinel paper records, `HeldContracts`; real
broker positions join when option orders go live) on a stored expiry, outside that expiry's band, widens the band to
reach it (e.g. ±52) while the position is open; the row in the Control Center says "29 Dec widened to ±52 for an open
position". The Feed Guard's expected expiries per minute (`market:feed-plan`) and the roll health read the same
merged list. Switch from the command line (audited like the page): `php artisan market:option-extras NIFTY
--quarterly=20 --monthly=20 --reason="…"` (0 = off). Tests: QuarterlyExpiriesTest, MultiExpiryCaptureTest (merge,
dedup), OptionChainStrikeScopeTest (widening).

## 6 · Data flow

```text
instrument_master (catalogue suggest)
        ↓
MarketOnboardRequest DTO
        ↓
MarketOnboardService::propose() → estimate rows/day
        ↓
Confirm (budget ack if needed)
        ↓
MarketOnboardService::apply()
        ↓
underlyings / products / instruments / provider_instrument_map
collection_policies (bars | option_chain) + selector JSON
watch_set (bars packages)
policy_changes (audit)
```

### Selector shape (options)

Only the **`capture`** sub-object is read at capture time (`ActiveCollectionCatalog` →
`OptionChainCaptureService`). The sibling top-level keys are display/audit copies for
`CollectingPackagesReadModel`; changing them alone changes nothing about what is collected.

```json
{
  "strike_mode": "atm_band|full_chain",
  "atm_band": 10,
  "expiry_mode": "monthly_pinned|next|fixed",
  "expiries": ["2026-08-25"],
  "current_month": true,
  "expiry_scopes": [ "…mirror of capture.expiry_scopes…" ],
  "capture": {
    "name": "NIFTY",
    "opt": "nse_fo",
    "fut": ["nse_fo", "FUTIDX"],
    "session": "nse",
    "expiry_mode": "monthly_pinned",
    "expiry_count": 3,
    "expiry_scopes": [
      { "slot": 1, "date": null, "strike_mode": "full_chain", "atm_band": null },
      { "slot": 2, "date": null, "strike_mode": "atm_band",   "atm_band": 20 },
      { "slot": 3, "date": null, "strike_mode": "atm_band",   "atm_band": 10 }
    ]
  }
}
```

**`capture.session` and `capture.fut` are load-bearing, not decoration.**
`ActiveCollectionCatalog::optionChainSpecs()` skips any policy with an empty `session`, and
`atmReference()` destructures `fut`. Writing `null` for either — as the onboard path did until
2026-08-03 — produces a policy that reads **ON** in the UI while capturing nothing at all.
`MarketOnboardService::derivativeRouting()` derives both from venue + market type, mirroring
`config/marketdata.php` `capture.underlyings` so an onboarded instrument joins an existing
scheduled run instead of needing a new one:

| Venue / type | `opt` | `fut` | `session` |
|---|---|---|---|
| MCX | `mcx_fo` | `[mcx_fo, FUTCOM]` | `mcx` |
| BSE | `bse_fo` | `[bse_fo, IF]` | `nse` |
| NSE index | `nse_fo` | `[nse_fo, FUTIDX]` | `nse` |
| NSE stock | `nse_fo` | `[nse_fo, FUTSTK]` | `nse_stk` |

> `nse_stk` must be present in the `routes/console.php` capture loop for onboarded single-stock
> options to be picked up by the scheduler.

### Editing an onboarded instrument (added 2026-08-03)

The wizard **is** the editor — there is no second surface. `Edit` on a collecting row dispatches
`edit-instrument(symbol, venue)`; the wizard reloads the instrument from the catalogue (so expiry
lists are current) and prefills every tick from `MarketOnboardService::currentSelection()`.
Searching an instrument that is already collecting prefills the same way, so both routes land on
the same screen — a form that showed a blank slate over live policies would under-report what is
being collected.

Editing implies **replace**, which a plain onboard must not: `MarketOnboardRequest::$replaceExisting`
(`replace_existing`) is set only in edit mode, and makes `apply()` call `deactivateUnselected()` for
every still-active product-scoped policy of that `(underlying, exchange)` that the request did not
ask for. Without the flag, onboarding options onto an instrument that already collects cash would
silently stop the cash.

Removal is **deactivation, never deletion** — it routes through the same `setPackageCollecting()`
the Stop button uses, so history survives an edit and the change lands in `policy_changes`.

Rolling option scopes are ordinal, so on prefill they map onto the first N expiries the catalogue
currently offers — which is precisely what `slot: 1..N` means. Pinned scopes prefill from their
literal dates.

Unticking *everything* is still rejected by `assertValid()`; stopping an instrument entirely is what
the per-row Stop button is for.

### The collecting list is per instrument, not per policy (added 2026-08-03)

`collection_policies` is per *package* — cash, futures and options on one name are three rows. Read
back verbatim that produced three "Reliance" rows, which reads as three Reliances. So
`CollectingPackagesReadModel::rows()` groups by `(symbol, venue)` — the same pair `Edit` resolves an
instrument by — and returns each instrument once with its packages nested.

Grain per control follows what the control acts on:

| Control | Grain | Why |
|---|---|---|
| Edit | instrument | The wizard edits the whole package set at once. |
| Stop / Resume | package | Only one `policy_id` is toggled; it lives on the package line. |
| Status pill | instrument, rolled up | `ON` all, `OFF` none, `N/M on` mixed — a single flag would hide a stopped package. |

Sorting is therefore at instrument grain too: `SORTABLE = ['tg_id', 'name', 'market_type', 'packages', 'status']`
(`packages` sorts numerically on the count). Search still matches package text — typing `option`
finds the instrument that collects one.

**TG ID** (`instruments.id`) is the durable join key for every collecting row — ON or OFF.
Index / equity / spot preferred; commodities use the continuous series. F&O-only onboard still
registers that primary identity (`PrimaryIdentityEnsurer`); opening the collecting page also heals
any older underlyings that were onboarded before this rule. A dated future id is never the row TG ID.

**Parent family link.** Derived contracts (dated futures / options) keep their own `instruments.id`.
The broker-token family pointer lives on **`provider_instrument_map.parent_tg_id`** → the TG
identity (`instruments.id`). Example: NIFTY Aug future map row has `instrument_id=52`,
`parent_tg_id=1`. Identity map rows (cash/index/continuous) leave `parent_tg_id` NULL.

Onboard + registrars stamp `parent_tg_id` on every map write; `healFamilyLinks()` backfills gaps.
`instruments.settles_against_instrument_id` remains the settlement reference (domain §2.3), not the
provider-map family key.

| Contract map row | `parent_tg_id` |
|---|---|
| Index / equity / continuous identity | NULL (row is the TG) |
| Index / equity future or option | TG identity (e.g. NIFTY `#1`) |
| Commodity future / option | continuous TG identity |

Products (`NIFTY_FUT`, `NIFTY_OPT`) stay the series spec layer.

### Who collects this, under which broker id (added 2026-08-04)

Each collecting row names **every** provider in `config('marketdata.provider_roster')`, with the
broker's own instrument id beside it. A provider that carries nothing is still printed — "TwelveData:
other lane" is an answer, and an omitted row reads as a question nobody asked.

Responsibility is not stored. It is the intersection of three independent facts, and any one of them
shown alone misleads:

| Source | Answers |
|---|---|
| `collection_policies.provider_precedence` | the ordered *wish* |
| `provider_capabilities` | whether that provider *can* serve that fact type at that venue |
| `provider_instrument_map` | whether it holds a *token* for these instruments |

`ProviderResponsibilityResolver` picks the owner the same way `InstrumentBarSync::providerMapping()`
does at runtime — first in precedence that is both capable and mapped — and reports the rest by role:

| Role | Meaning |
|---|---|
| `primary` | owns those facts; the labels shown are what it actually collects here |
| `fallback` | capable and mapped, but something ahead of it wins |
| `unavailable` | **named in precedence but cannot serve the fact** — this configuration collects nothing, silently. The capability `notes` is the tooltip. |
| `idle` | holds tokens, but no policy names it |
| `unmapped` | the provider does not list this instrument — a market fact, not a failure |
| `other lane` | a different acquisition pipeline (forex), so it can never own a package here |

Two rules that are easy to get wrong:

- **Absence of a capability row is unknown, not denial.** `option_chain` has no rows in
  `provider_capabilities` at all; treating unknown as "cannot" would report every chain as collected
  by nobody. Only an explicit `is_supported = 0` blocks.
- **A token is only shown for EQ cash (or index spot).** Futures and option legs never appear in
  this column — Silver has three mapped futures per provider, but the cell reads `No Cash`, not
  `3 ids`. Block-deal scrips (`RELIANCE-BL`) are ignored; only the EQ cash series is shown.
- **Unmapped providers still show their catalogue cash id.** `instrument_master` is the staging
  catalogue (SmartAPI + Kotak + Fyers). If Kotak lists RELIANCE as `2885` but we have not wired
  Kotak into `provider_instrument_map` for that product, the row shows `2885 unmapped` — not a dash.
  Catalogue lookup uses both exchange spellings (`NSE` and `nse_cm`).

Provider labels and tokens are searchable, because "which rows does Kotak carry?" and "what is 13478?"
are both things an operator asks of this table.

Each **package line** also names its own collector (`via SmartAPI`), because "who is responsible for
what" is a per-package question — one instrument can have its cash served by SmartAPI and its chain by
Kotak. An active package that resolves to nobody renders a `no provider` flag: an ON switch with no
provider behind it collects nothing while looking healthy, which is the exact failure this view exists
to expose. (At the time of writing, `RELIANCE`'s options package is in that state — the policy is ON,
but no provider holds tokens for its legs.)

Cash and futures package lines also show the owning provider's broker ids (`2885` for cash;
`58371 Aug 2026 · 68777 Sep 2026 · …` for futures). Options ids are deferred — that column stays
blank for option packages for now.

> **Known gap.** `MarketOnboardService::ensureBarsPolicy()` hardcodes `provider_precedence =>
> ['smartapi']`, while seeded policies carry `['smartapi', 'fyers']`. Everything onboarded through the
> wizard therefore has no failover, which this view now makes visible (Fyers reads `unmapped`/`idle`
> rather than `fallback`). Fixing it is a separate decision, not a display change.

### Selector shape (futures current month)

```json
{
  "futures_contracts": { "current_month_role": true, "expiries": ["2026-08-28"] }
}
```

---

## 6b · Catalogue search contract (revised 2026-08-03)

`instrument_master` holds ~543k rows, so the typeahead has three binding rules. All three came
from defects found against the live catalogue; each is covered by
`tests/Feature/Domain/MarketData/Onboard/CatalogueSuggestQueryTest.php`.

**1 · Search is left-anchored, never `%contains%`.**
A `%foo%` predicate cannot use an index and measured **2,503 ms per keystroke**. Prefix matching
rides `instrument_option_lookup` (name) and `instrument_master_symbol_index` (symbol, added by
`2026_08_03_120000_add_search_index_to_instrument_master`) at **~1 ms**. The name-discovery pass
deliberately omits `source`/`is_active` so MySQL keeps a pure index scan; those filters are
re-applied in the summary pass. The symbol fallback must stay `ORDER BY symbol LIMIT n` — adding
`GROUP BY name` reintroduces a filesort (measured 2,473 ms for `CRUD`).

**2 · Venue families are separate identities.**
`RELIANCE` exists on NSE, BSE, NFO and BFO with *different* expiry calendars (NFO 25 Aug 2026 vs
BFO 27 Aug 2026). Suggestions are keyed by `(name, venue family)` — `NSE+NFO`, `BSE+BFO`, `MCX`,
`CDS+BCD` — and `selectSuggestion` takes the venue, because a symbol alone cannot resolve a
selection. Collapsing them mislabels the venue and produces a blended expiry list.

**3 · Detail reads are aggregated, never hydrated.**
`RELIANCE` alone is 615 rows, 604 of them option strikes; `NIFTY` carries 2,771. The page only
needs distinct expiries, so every detail read is a `GROUP BY` returning expiry + strike depth.

**Classification note.** An index is identified by its `AMXIDX`/`INDEX` row, *not* by a blank
`instrument_type` — blank-type NSE rows are overwhelmingly bonds (`0ABCL31-N0`, `1003SCL30-BW`).
The index row also carries the human label (`Nifty 50`, `Nifty Bank`) used as the display name.
Entries that resolve to no package at all are dropped, which is what keeps bonds off the page.

Measured after the rewrite: 6–58 ms per keystroke; ~148 ms to type `RELIANCE` end to end.

---

## 7 · Code map

| Piece | Path |
|---|---|
| Livewire (shell) | `app/Livewire/Admin/MarketDataControlCenter.php` |
| Livewire (wizard) | `app/Livewire/Admin/MarketOnboardWizard.php` |
| Blade | `resources/views/livewire/admin/market-data-control-center.blade.php` |
| Blade (wizard) | `resources/views/livewire/admin/market-onboard-wizard.blade.php` |
| Suggest | `app/Domain/MarketData/Onboard/CatalogueSuggestQuery.php` |
| DTO | `app/Domain/MarketData/Onboard/MarketOnboardRequest.php` |
| Service | `app/Domain/MarketData/Onboard/MarketOnboardService.php` |
| Collecting list | `app/Domain/MarketData/Onboard/CollectingPackagesReadModel.php` |
| Per-expiry scope DTO | `app/Domain/MarketData/Onboard/OptionExpiryScope.php` |
| Edit prefill | `MarketOnboardService::currentSelection()` → `MarketOnboardWizard::$prefill` |
| Edit removal | `MarketOnboardService::deactivateUnselected()` |
| Expiry plan (capture) | `OptionChainCaptureService::expiryPlan()` |
| Strike filter (capture) | `AbstractChainCaptureProvider::applyStrikeScope()` |
| Tests | `tests/Feature/Domain/MarketData/Onboard/` · `OptionChainStrikeScopeTest` · Livewire onboard tests |

### Theme

The page follows the admin **slate + `primary-600`** dialect used by its sibling System page
(`instrument-browser.blade.php`): white cards on `border-slate-200`, `bg-primary-600` CTAs,
`border-primary-300 bg-primary-50 text-primary-700` for selected tiles/chips, light-only. The
earlier inverted `bg-gray-900` tiles were a local palette and are gone; a Livewire test asserts
the wizard renders `bg-primary-600` and no `bg-gray-900`.

---

## 8 · Tables touched

| Table | Role |
|---|---|
| `instrument_master` | Catalogue search only (staging) |
| `exchanges` / `exchange_segments` | Venue + session |
| `underlyings` | Asset identity |
| `products` | `_CASH` / `_IDX` / `_CONT` / `_FUT` / `_OPT` |
| `instruments` | Dated + continuous + cash/index series |
| `provider_instrument_map` | Internal token map (hidden from UI) |
| `collection_policies` | Runtime master switch |
| `policy_changes` | Audit |
| `watch_set` | Bars sync units |
| `instrument_bars` / `option_chain_captures` | Fact stores (written by schedulers, not onboard) |

---

## 9 · Acceptance

1. Search ACC → Cash + futures current/fixed; options off → onboard; cash may backfill; F&O forward-only.  
2. Options rolling + monthly + ATM±10 → rolling chain; no backfill UI.  
3. All strikes on any expiry → estimate + budget Confirm.  
4. CRUDEOIL → Continuous default; optional dated futures; no Cash.  
5. Current month never creates `front` canonical instrument.  
6. Stop keeps history.  
7. Forex/crypto without feed → Not available / Onboard disabled.  
8. Three expiries ticked at all-strikes / ATM±20 / ATM±10 → the stored `capture.expiry_scopes`
   carries three ordinal slots, and capture writes 3 boards of the corresponding depths.  
9. An onboarded option package has a non-empty `capture.session` and a two-element `capture.fut`,
   i.e. it is actually picked up by `market:capture-chains`.  
10. Edit an onboarded instrument → every current tick is prefilled; changing a depth updates the
    existing policy in place (no duplicate row); unticking a package sets it OFF and keeps its row.

---

## 10 · Non-goals

- Showing providers on the main path  
- Per-strike CE/PE picking  
- Deleting history  
- Storing Greeks  
- Silent bare `save()` without Confirm  
