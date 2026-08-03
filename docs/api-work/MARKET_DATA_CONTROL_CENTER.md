# Market Data Control Center — UI/UX Design

> **Date:** 2026-07-28 · **Status:** design + observe/write slices shipped; **employee onboard path:** [`MARKET_ONBOARD_PAGE.md`](MARKET_ONBOARD_PAGE.md) (2026-08-03)
> **Replaces:** the Instrument Master list page
> **Built on:** `MARKET_DOMAIN_MODEL.md`, `MARKET_DOMAIN_SCHEMA.md`, `SLICE-01_PER_EXPIRY_FUTURES.md`
> **Stack:** Livewire 3 + Tailwind, desktop-first, inside the existing admin shell

> **Note:** The primary operator path on `/admin/system/market-data` is now the onboard wizard
> (search → tick → Confirm). Grain browser + option Universe seed remain under **Advanced**.

---

## 1 · What this page is

Not a CRUD screen over `instruments`. It is the **control plane** for the ingestion platform, and
that difference has one concrete consequence:

> **Every write here changes what the platform does tomorrow, and some changes are irreversible.**
> Disabling a prospective-only fact does not pause collection — it permanently destroys data that
> can never be re-acquired. Enabling a full option chain can multiply storage 20× before anyone
> notices.

So the page is built around a **write pipeline**, not a form:

```
select scope → propose change → estimate impact → confirm → audit → apply → verify
```

A CRUD page saves on click. A control plane shows you what you are about to do first. Every
mutation in §10 goes through that pipeline; none of them is a bare `save()`.

---

## 2 · Four corrections to the brief

Each of these would contradict the frozen domain model or fail at scale. Stated up front because
they change the layout.

### 2.1 Priority cannot live on the provider mapping row

The brief shows `SmartAPI · token 26000 · Priority 1` on the mapping. But priority is **per fact
type** — the brief itself says so later ("Quotes: 1 SmartAPI, 2 Neo, 3 Fyers · Bars: 1 Neo, 2
SmartAPI"). A single number on the mapping cannot express both.

**Resolution:** the mapping row carries *identity and reachability* — token, symbol, segment,
enabled, health, last verified. **Priority lives in the fact matrix**, one ordered list per fact
type. This is already how `collection_policies.provider_precedence` works, so no schema change is
needed — the brief's own later requirement is the correct one.

### 2.2 Greeks are derived, never collected

The brief lists `Greeks ☐ Capture`. The domain model classifies greeks and IV as **derived facts**
— computed on read from option quotes plus a reference price and rate, versioned, and re-derivable.
Storing them would mean a re-tuned model silently rewrites history.

**Resolution:** greeks appear in the fact matrix as a **derived row**, greyed, labelled
`derived on read · not stored`, linking to the model version in use. It is information, not a
control. The controllable input is the option **quote** capture that feeds it.

### 2.3 Cost must be derived, never stored

A stored `estimated_rows_per_day` column goes stale the moment a policy changes and then lies
confidently. Cost is a pure function of the current configuration:

```
rows/day = instruments-in-scope × session-minutes ÷ (cadence ÷ 60) × fact-streams-enabled
```

**Resolution:** a `StorageEstimator` market service computes it on read, from live policy. It is
never persisted, and it recomputes as you toggle — which is what makes the impact preview honest.

### 2.4 One row per instrument breaks at F&O scale

The brief says one row = one TradeGenome instrument, not one broker row. **The second half is
right and the first half does not scale.** NIFTY alone lists ~1,900 option contracts; the eventual
universe is >100,000 instruments. Nobody configures 1,900 strikes individually — they configure
"NIFTY weekly options, ±5 strikes".

This is the platform's own principle applied to the UI: **identity is cheap and universal;
collection is a policy decision taken at the level policy is written.**

**Resolution:** a **grain switch** — `Asset · Product · Instrument` — with the default chosen by
kind:

| Grain | Default for | Control | Example row |
|---|---|---|---|
| **Product** | futures, options | **where collection is configured** | `NIFTY Weekly Options · 1,904 contracts` |
| **Instrument** | index, cash, spot pairs | configured directly (1:1 with product) | `TG-000002 · NIFTY 50 · INDEX` |
| **Asset** | portfolio-level overview | read-only rollup | `NIFTY · 4 products · 1,934 instruments` |

The brief's intent is preserved exactly — one row is one TradeGenome entity, never one broker row.
Instrument grain remains available for inspection and per-instrument override.

---

## 3 · Page layout

```
┌──────────────────────────────────────────────────────────────────────────────────────────┐
│ PLATFORM BAR                                                                             │
│ ● Ingesting  │ Today 3.4M rows / 12M budget ▓▓▓░░░░  28% │ 3 providers │ 2 alerts │ ⏸ Pause│
├────────────┬─────────────────────────────────────────────────────────────────────────────┤
│ FACETS     │  Search: asset · product · instrument · token · provider          [ ⌘K ]    │
│            │  Grain: ( Asset )( ●Product )( Instrument )        3 selected → Bulk edit ▸ │
│ Venue      │ ┌─────────────────────────────────────────────────────────────────────────┐ │
│ ☑ NSE      │ │ ☐ │ Entity            │Kind │Health│ Providers │ Facts      │ Est/day   │ │
│ ☑ MCX      │ ├─────────────────────────────────────────────────────────────────────────┤ │
│ ☐ BSE      │ │ ☐ │ NIFTY 50          │IDX  │ ●98% │ SA KN ·FY │ B Q · ·    │  0.4k     │ │
│            │ │ ☑ │ NIFTY Futures     │FUT  │ ●99% │ SA KN ·FY │ B Q · OI S │  8.1k     │ │
│ Kind       │ │ ☐ │ NIFTY Wk Options ⚠│OPT  │ ◐82% │ SA ·· ··  │ · Q · OI · │ 33.0k     │ │
│ ☑ Index    │ │ ☐ │ CRUDEOIL Futures  │FUT  │ ●97% │ SA ·· ··  │ B Q · OI S │  5.4k     │ │
│ ☑ Futures  │ │ ☐ │ SILVER Futures    │FUT  │ ○—   │ ·· ·· ··  │ (disabled) │      0    │ │
│ ☐ Options  │ └─────────────────────────────────────────────────────────────────────────┘ │
│            │                                                                             │
│ Health     │  ▼ NIFTY Futures — expanded                                                 │
│ ☐ Issues   │  ┌───────────────────────────────────────────────────────────────────────┐  │
│            │  │ Providers │ Collection │ Effective │ Health │ Cost                     │  │
│ Collection │  │ ───────────────────────────────────────────────────────────────────── │  │
│ ☐ Off      │  │           (tab content — §4–§8)                                       │  │
│ ☐ Partial  │  └───────────────────────────────────────────────────────────────────────┘  │
└────────────┴─────────────────────────────────────────────────────────────────────────────┘
```

**Tailwind structure:** `grid grid-cols-[240px_1fr]` shell · sticky `top-0 z-20` platform bar ·
facet rail `overflow-y-auto` · table `divide-y` with `sticky` header · expansion is an inline
`<tr>` panel, never a modal (you need the list visible while comparing).

**Fact glyphs** in the collapsed row — `B Q D OI S` for Bars / Quotes / Depth / OI / Settlement —
lit when enabled, dim when off. Whole configuration legible at a glance, one character each.

**The budget meter is not decoration.** It is the guardrail from §9 rendered continuously, so
enabling something expensive is visible before it is confirmed.

---

## 4 · Expansion · Providers tab

Identity and reachability only. No priority here (§2.1).

```
Provider    Token     Symbol             Segment  Status    Last verified   Health
──────────────────────────────────────────────────────────────────────────────────────
SmartAPI    58432     NIFTY28JUL26FUT    NFO      ● Enabled  2m ago         ● 99.4%
Kotak Neo   35001     NIFTY26JULFUT      nse_fo   ● Enabled  2m ago         ◐ no quotes
Fyers       —         —                  —        ○ Unmapped —              —
                                                                    [ + Map provider ]
```

- **Unmapped** is a first-class state, not an empty row: it says the provider does not list this
  instrument, which is a real market fact and not a failure.
- `Verify now` re-resolves the token against the scrip master and stamps `last_verified_at`. This
  is the control that would have caught Kotak's rejected cash-index neosymbol on day one.
- Disabling a mapping is reversible and cheap; it is the safe way to route around a sick provider
  without touching what is collected.

---

## 5 · Expansion · Collection tab — the core control

Two panels: **what** to collect, and **who** to collect it from.

```
FACT              ENABLED  MODE                 GRANULARITY        CADENCE  RETENTION
────────────────────────────────────────────────────────────────────────────────────────
Bars                 ☑     ☑ Historical 365d    ☑1m ☑5m ☑1d ☐1w    60s      permanent
                           ☑ Live
Quotes               ☑     ☐ Historical  n/a    —                  60s      90d → 5m rollup
Open Interest ⚠      ☑     ☐ Historical  n/a    —                  60s      permanent
Depth         ⚠      ☐     ☐ Historical  n/a    —                  —        30d
Settlement           ☑     ☑ Historical 5y      EOD                daily    permanent
Greeks               ⊘     derived on read · not stored · model black76@v2      [ view ]
────────────────────────────────────────────────────────────────────────────────────────
⚠ prospective-only — disabling permanently loses data that cannot be re-acquired
```

**Historical and Live are separate checkboxes**, per the brief. Today the schema encodes this
implicitly (`history_depth_days` null = forward-only, `cadence_seconds` null = no live). That is
exactly the kind of encoding the domain model rejected elsewhere (`contract_expiry=''` meaning
spot) — §11 makes it two explicit booleans.

**The ⚠ marker is the most important affordance on this page.** It is driven by
`collection_policies.is_prospective_only` and distinguishes:

- *Bars* — turning off loses nothing permanently; backfill can recover it.
- *Open interest, depth* — turning off destroys data forever. No vendor sells intraday OI history.

Disabling a ⚠ fact requires typing the entity name to confirm. Disabling a non-⚠ fact is one click.

### Provider priority — per fact type

```
FACT            1st          2nd          3rd        Fallback behaviour
──────────────────────────────────────────────────────────────────────────────
Bars            SmartAPI ▲▼  Kotak ▲▼     —          try next on failure
Quotes          SmartAPI ▲▼  Fyers ▲▼     Kotak ▲▼   try next on failure
Open Interest   SmartAPI ▲▼  —            —          no fallback available
Settlement      Bhavcopy ▲▼  SmartAPI ▲▼  —          try next on failure
```

Drag-to-reorder, writing `collection_policies.provider_precedence`. A provider that **cannot serve
a fact type** is not listed — driven by provider capability (§11), so the UI cannot offer an
impossible configuration. Kotak never appears under Bars, because Kotak has no historical candles.

---

## 6 · Option chain policy — the storage lever

Shown only for `kind = option` products. This single control dominates the platform's storage bill.

```
STRIKE SELECTION
 ( ) ATM only                    22 rows/min      0.5k/day    ▏
 (•) ATM ±5 strikes             242 rows/min       33k/day    ▓▏
 ( ) ATM ±10 strikes            462 rows/min       63k/day    ▓▓▏
 ( ) By open interest  > [50,000]   ~380 rows/min  52k/day    ▓▓
 ( ) By volume         > [1,000 ]   ~310 rows/min  42k/day    ▓▓
 ( ) Full chain              1,904 rows/min      714k/day    ▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓

EXPIRIES     ☑ Weekly (next 2)   ☑ Monthly (next 3)   ☐ All listed (9)
MONEYNESS    ☑ ITM   ☑ ATM   ☑ OTM

┌──────────────────────────────────────────────────────────────────────────────┐
│ ⚠  Full chain is 21× your current selection                                  │
│    714,000 rows/day · 260 MB/day · 95 GB/year for NIFTY weeklies alone       │
│    Platform budget: 12M rows/day — this uses 6% (currently 0.3%)             │
│    OI is prospective-only: reverting later cannot recover the intervening    │
│    strikes, but the extra strikes collected are kept.                        │
└──────────────────────────────────────────────────────────────────────────────┘
```

The bars are drawn to scale deliberately. `Full chain` being twenty screen-widths longer than
`ATM ±5` communicates the decision faster than any number.

**Dynamic selectors (by OI, by volume) are estimates, not guarantees** — the population changes
intraday. The estimate is shown as a range from the last 5 sessions, and the UI says so.

---

## 7 · Expansion · Effective policy tab

The tab I would add even though the brief does not ask for it, because without it the page becomes
unpredictable the moment policies exist at two levels.

Policies are scoped to a **product** or an **instrument**. So an instrument's actual behaviour is a
*resolution*, and the operator must be able to see where each value came from:

```
FACT       VALUE            SOURCE                             OVERRIDE
──────────────────────────────────────────────────────────────────────────────
Bars 1m    ☑ enabled        inherited · NIFTY Futures product   [ override ]
Quotes     ☑ enabled 60s    inherited · NIFTY Futures product   [ override ]
Depth      ☑ enabled 60s    OVERRIDE · this instrument only     [ revert ]  ← differs
OI         ☑ enabled        inherited · NIFTY Futures product   [ override ]
```

Without this, "why is this contract collecting depth when the product says no?" is unanswerable
without a DB query. Overrides are highlighted and individually revertible.

---

## 8 · Expansion · Health tab

```
PROVIDER    STATE       LATENCY   LAST BAR    LAST QUOTE   COMPLETENESS (today)
──────────────────────────────────────────────────────────────────────────────────
SmartAPI    ● Healthy    340 ms   1m ago      1m ago       373/375 bars   99.5%
Kotak Neo   ◐ Degraded   1.2 s    —           1m ago       no bars — not entitled
Fyers       ○ Offline      —      —           —            HTTP 403 from this host

COVERAGE — last 30 sessions          ▓ complete  ▒ partial  ░ missing
Bars   ▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▒▓▓▓▓▓▓▓▓▓▓
OI     ░░░░░░░░░░░░░░░░░░░░▓▓▓▓▓▓▓▓▓▓   ← collection began 2026-07-28
                                          ⚠ the gap is permanent (prospective-only)
```

Two deliberate choices:

- **Health is per provider *and* per fact.** "SmartAPI healthy" is not useful if it serves bars and
  not depth. Degraded states name the reason — `not entitled`, `403 from this host` — because those
  are the operational facts that actually block work.
- **The coverage strip distinguishes "missing and recoverable" from "missing forever".** A bars gap
  is a backfill task. An OI gap is a scar. Rendering them identically would be a lie.

---

## 9 · Bulk operations and safety

Selection → action → **preview** → confirm → audit → apply.

```
3 products selected · 5,712 instruments

  Enable ▾   Disable ▾   Set priority ▾   Set retention ▾   Verify tokens

┌─ IMPACT PREVIEW ────────────────────────────────────────────────────────────┐
│ Enable: Depth · live · 60s                                                  │
│                                                                             │
│ Affected     3 products · 5,712 instruments                                 │
│ Rows/day     +2.14 M      (3.4 M → 5.5 M,  +63%)                            │
│ Storage      +780 MB/day  ·  +23 GB/month                                   │
│ Budget       46% of 12 M/day  (was 28%)                        ▓▓▓▓▓░░░░░   │
│ Providers    SmartAPI only — Kotak and Fyers cannot serve depth             │
│                                                                             │
│ ⚠ 1,904 instruments already at 82% completeness. Adding a fact stream to a  │
│   degraded provider is likely to reduce completeness further.               │
│                                                                             │
│ Changes 3 policies · creates 0 · deletes 0        [ Cancel ]  [ Apply ]     │
└─────────────────────────────────────────────────────────────────────────────┘
```

Four guardrails:

1. **Budget ceiling.** A change pushing projected volume past the configured daily budget cannot be
   applied without an explicit override and a reason. The number that stops it is the same one on
   the platform bar.
2. **Irreversibility gate.** Disabling a prospective-only fact requires typing the entity name.
3. **Provider reality check.** The preview names providers that *cannot* serve the fact, so you
   learn before applying rather than from empty tables.
4. **Full audit + one-click revert.** Every applied change writes a `policy_changes` row with the
   before/after diff, the operator, and the estimate at apply time — so a later "why did storage
   triple on the 3rd?" is a lookup, and reverting is one action.

**Global pause** in the platform bar halts all collection without editing a single policy. When
collection is broken at 09:20 you want a stop button, not a config session — and pausing must not
destroy the configuration you will restore in ten minutes.

---

## 10 · Database interactions

| Component | Reads | Writes |
|---|---|---|
| Platform bar | `observations` (today), `provider_health_checks`, `StorageEstimator`, `platform_settings` | `platform_settings.collection_paused` |
| Facet rail | `exchanges`, `products.kind`, `provider_instrument_map`, `collection_policies` | — |
| Entity table | `underlyings` → `products` → `instruments` (counts), `collection_policies`, health rollup, estimator | — |
| Providers tab | `provider_instrument_map`, `providers`, `provider_health_checks` | `provider_instrument_map.is_active`, `.last_verified_at` |
| Collection tab | `collection_policies`, `product_capabilities`, `provider_capabilities` | `collection_policies` (all fields) |
| Chain policy | `collection_policies.selector`, `instruments` (strike counts) | `collection_policies.selector` |
| Effective tab | `collection_policies` at both scopes, resolved | creates/deletes instrument-scoped override rows |
| Health tab | `provider_health_checks`, `observations`, `instrument_bars`/`_quotes` watermarks, `data_gaps` | — |
| Bulk apply | everything above | `collection_policies` (batch), `policy_changes` (audit) |

**Read performance.** The entity table needs per-row counts, health and cost across thousands of
rows. Three rules: aggregate in SQL, never in PHP (the `/admin/markets` 504 came from PHP-aggregating
290k rows); serve health and completeness from a **nightly + on-demand rollup**, not live scans; and
memoise the estimator per request.

**Write safety.** Every mutation runs in a transaction that writes the `policy_changes` audit row
**in the same commit** as the change. An applied change that isn't audited must be impossible.

---

## 11 · Schema gaps to close

The identity, capability and policy planes already carry most of this. Five gaps:

| # | Gap | Change | Why |
|---|---|---|---|
| 1 | **Provider capability** — which provider serves which fact, on which venue | create `provider_capabilities` (specified in `MARKET_DOMAIN_SCHEMA.md` §4.3, never migrated) | Drives §5's priority lists; stops the UI offering Kotak for bars |
| 2 | **Provider subscription scope** — "SmartAPI: ☑ Cash ☑ Index ☐ Currency" | create `provider_subscriptions` (provider × venue × instrument kind × enabled) | The brief's instrument-type control; also prevents subscribing to categories we ignore |
| 3 | **Option chain selector** | add `collection_policies.selector` JSON — `{mode: atm_band, band: 5}` / `{mode: by_oi, min: 50000}` | The single biggest storage lever has no representation today |
| 4 | **Historical vs live as explicit flags** | add `backfill_enabled`, `live_enabled` booleans | Currently implicit in null `history_depth_days` / `cadence_seconds` — the same encoding smell the model rejected in `contract_expiry=''` |
| 5 | **Change audit** | create `policy_changes` (scope, before, after, operator, estimate, applied_at, reverted_at) | Nothing records who changed collection or why storage moved |

Plus `platform_settings` for the global pause and the daily row budget.

All five are additive. None touches the Core Domain — which is the point of having frozen it.

---

## 12 · Admin workflow — enabling collection end to end

**Scenario:** start collecting depth on BANKNIFTY futures.

1. **Find** — search `BANKNIFTY`, grain `Product`. Row shows `B Q · OI S` — depth dark.
2. **Inspect** — expand → *Providers*: SmartAPI enabled, Fyers unmapped. → *Health*: SmartAPI 99%.
3. **Check feasibility** — *Collection* tab shows Depth's priority list as `SmartAPI` only; Kotak is
   absent because it cannot serve depth. Nothing to decide.
4. **Toggle** — check `Depth · Live · 60s`, retention `30d`.
5. **Read the impact** — panel updates live: `+3 instruments · +1,125 rows/day · +0.4 MB/day ·
   budget 28% → 28%`. Cheap. No warning.
6. **Apply** — one click (depth is prospective-only for *loss*, but *enabling* destroys nothing, so
   no name-typing gate; that gate is for disabling).
7. **Verify** — a `Pending first collection` badge appears; it clears when the first row lands, and
   turns amber if nothing arrives within two cadence intervals. The page tells you it worked rather
   than leaving you to check a table.
8. **Audit** — `policy_changes` records the diff, the operator, the estimate, and the revert action.

**The contrasting scenario** — enabling full chain on NIFTY weeklies — runs the same path but stops
at step 5 with the §6 warning, and at step 6 requires an explicit budget acknowledgement. Same
workflow, proportional friction.

---

## 13 · Additions I would consider essential

Not in the brief; each earns its place from something this platform has actually suffered.

1. **Effective-policy resolution (§7).** Two scopes without an explain view is an unpredictable page.
2. **Change audit + revert (§9).** "Why did storage triple on the 3rd?" must be a lookup.
3. **Budget ceiling (§9).** The only mechanism that makes cost awareness *binding* rather than decorative.
4. **Global pause (§9).** A stop button for 09:20, not a config session.
5. **Permanent-loss marking (§5, §8).** The distinction between a gap you can backfill and a scar you cannot is the single most important thing this platform must communicate — it is what a week was lost to when recoverable spot was treated as an emergency while non-backfillable futures OI went uncollected.
6. **Provider entitlement panel.** SmartAPI's historical / market / feeds keys are separate entitlements; Fyers 403s from the prod host. These are the facts that actually block work, and today they live in people's heads and in commit messages.
7. **Verify-token action (§4).** Would have caught the Kotak cash-index neosymbol on day one instead of after a full session of null spot.
8. **Dry-run everywhere.** Every command already has `--dry`; the UI should expose it as `Preview` — the same code path, not a second estimate that can disagree.
9. **Pending-first-collection badge (§12 step 7).** Closes the loop between configuring and confirming. A green toggle over an empty table is the failure mode this page exists to end.
10. **Instrument lifecycle view.** Contracts expire and roll. The page should show `expires in 2 days · next contract already collecting`, so a roll never silently ends a data series.

---

## 14 · What ships first

Three slices; each is independently useful.

| Slice | Scope | Value |
|---|---|---|
| **A · Observe** | Read-only. Grain switch, entity table, all four expansion tabs, health, cost estimator. No writes. | Answers 7 of the brief's 9 questions immediately, and can ship against today's schema plus gap #1 |
| **B · Control** | Single-entity writes: enable/disable facts, priority, cadence, retention, provider mapping. Impact preview + audit + revert. Gaps #3–#5. | "Never modify code to decide what to capture" becomes true |
| **C · Operate** | Bulk operations, budget ceiling, global pause, subscription scope (gap #2), entitlement panel, lifecycle. | Production-grade operation at scale |

Slice A first, deliberately: an operator who cannot yet *see* the platform's true state has no basis
for changing it — and this page's first job is to end the situation where "is it collecting?" is
answered by opening a SQL client.
