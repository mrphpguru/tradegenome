# TradeGenome Sentinel — Phase 2A: FVG / OB zone layer `zone-0.1` (specification, revision 6)

**Status: APPROVED FOR DESIGN (CTO, 2026-10-18). Phase 2B Slices 1–5 are authorized and gated in doc 30 §7;
Slices 6–7 are not.**
- Revision 6 records the CTO's R5-X1 decision (Option A, `known_at`; §8.6) and corrects two §8.6 statements.
- Revision 5 records the CTO's decisions A-1 … A-12 on the ambiguities raised in
  `30_PHASE2B_IMPLEMENTATION_READINESS.md` §3 (see §1.3). Revision 4 recorded B-1 and Z-13. Revisions 1–4 were written
  the same day. Superseded wording is listed in §16.
- This document changes no code, schema, database, snapshot, ledger, frozen evidence or parallel-session file.

**Project.** TradeGenome Sentinel, **XAU-USDT** (CoinDCX `B-XAU_USDT`, Python, `bots/tradegenome_sentinel`). The
Laravel/PHP MCX/NSE engine (`app/Domain/MarketData/Structure`) is a separate system. None of its rules, schemas or
assumptions are used.

**Roadmap (CTO brief, 2026-10-18).**

| Phase | Content | Here |
|---|---|---|
| 1 | Close and document the regime/structure evidence and acceptance gates | dependency only (§15) |
| 2 | Deterministic FVG/OB zones: lifecycle, persistence, replay/live parity | **this specification** |
| 3 | Rejection-candle confirmation after a touch | excluded; a touch is never an entry signal |
| 4 | FVG-only / OB-only / combined comparison with realistic costs | excluded |

Nothing here places orders, selects entries or ranks zones.

---

## 1 · Final decision log

### 1.1 CTO decisions (2026-10-18)

| ID | Decision | Where |
|---|---|---|
| C-1 | A new, independently versioned layer `zone-0.1`. lq-0.5 code, facts and frozen evidence are unchanged. | §3 |
| C-2 | Persistent zones on 5M, 15M, 30M and 1H only. No persistent 1M or 3M zones. | §2.2 |
| C-3 | Existing 3M/5M decision-time consumers are unchanged until a separately tested compatibility plan is approved. | §7 |
| C-4 | No redefinition of BOS / CHoCH / MSS. | §5.2 |
| **Z-1** | Keep the lq-0.5 thresholds for the `zone-0.1` baseline. Measure counts and characteristics on 5M–1H. No tuning on strategy outcomes in this phase. | §5.1, §12 |
| **Z-2** | **Reject** FVG formations that span a market-session discontinuity. They are not qualified zones. Excluded candidates are measured. | §5.1, §5.4 |
| **Z-3** | Full mitigation occurs when price reaches the far edge, with explicit bull/bear geometry. | §6.2 |
| **Z-4** | Expiry: 120 bars of the zone's own timeframe from formation, no reset on touch, with an exact counting convention. A zone must not expire before it is available. | §6.5 |
| **Z-5** | The OB displacement FVG must be on the same timeframe (existing detector). | §5.2 |
| **Z-6** | Reuse of `sentinel_facts` / `sentinel_fact_events`, **conditionally approved**. Compatibility and strict definition isolation are shown in §10, and must be re-verified before implementation. No migration or database write. | §10 |
| **Z-7** | A lower-timeframe close beyond the far edge never invalidates on its own. Invalidation needs a completed close on the zone's own timeframe. | §6.2 |
| **Z-8** | Reuse `observer_mtf.series_m30`. The regime gate and lq-0.5 scope are unchanged. | §5.3 |
| **Z-9** | **Not applicable — closed.** Revision 1's Z-9 asked whether to link the Laravel `fvg_live` / `ob_live` / `price_in_ob` names. The CTO brief places that engine out of scope, so no linkage, import or naming alignment exists. | header |
| **Z-10** | `sweep_reclaim` stays on its existing decision-time path in Phase 2 (revision 2, kept). | §7 |
| **Z-11** | No persistent 1M / 3M zones; any expansion is a separate decision (revision 2, kept). | §2.2 |
| **Z-12** | The OB zone is the full range of the OB candle (lq-0.5, revision 2, kept). | §5.2 |

| **B-1** | **Option A.** An OB whose expiry instant is at or before its confirmation is not created. Each exclusion is counted exactly once, and replay behaviour is deterministic and tested. | §6.5 |
| **Z-13** | Recovery deadline: 60 minutes of open-market time from the first expected missing open-market minute. Closed-market time does not count. Recovery, deadline, UNKNOWN and late correction are defined in §8. | §8 |

Z-0, the roadmap identity, is resolved by the CTO brief (header).

### 1.2 Open decisions

- None for the design (R5-X1 decided in revision 6, §8.6).
- Implementation authorization beyond Slice 5.

### 1.3 Revision 5 decisions (CTO, 2026-10-18)

| ID | Decision | Where |
|---|---|---|
| **A-1** | A live minute's `available_at` is the `fetched_at_ms` of its first `LiveCache` observation taken at or after `close + SETTLE_SECONDS` (20 s). Earlier observations are not settled and don't count. | §8.1 |
| **A-2** | **Freeze at presence.** The content used is the content observed at `available_at`. A later content change is never applied in this dataset: it is counted once (`late_revision`, keyed by the minute's open) and surfaced live as a REVISION. It enters history only through a new dataset id. | §8.1, §8.3 |
| **A-3** | **No provisional post-gap zone becomes final or persistent.** Every formation of a timeframe confirmed at or after the close of the first unresolved minute is withheld until that minute resolves. Recovered → formation proceeds on the full data. Confirmed missing → the bucket stays invalid and formation restarts on the post-gap run (fresh ATR warm-up, fresh swings), exactly as a final-data build with that hole. | §8.3 |
| **A-4** | Where a minute has a `LiveCache` arrival (A-1), that arrival applies, even if the minute is also in the DB archive or the gated cache. Otherwise `available_at` = the minute's close. | §8.1 |
| **A-5** | **Live persistence is disabled by default.** Only the batch artifact and the plan-only loader exist; `--commit` needs separate owner approval. Writing live zones anywhere durable is a separate future decision. | §10 |
| **A-6** | `ob_duplicate_break` and the B-1 count `k` are computed by `zones01` re-walking `structure(s).events` with the same selection logic. A test (and a runtime check) pins the re-walk's created OBs to equal `_order_blocks`' output exactly. `facts/zones.py` is not changed. | §5.2, §6.5 |
| **A-7** | Canonical `params_hash` (§10.1): thresholds, `OB_SEARCH_BARS`, `SWING_K`, `ZONE_TFS`, expiry 120, deadline 60, settle 20 s, `HISTORY_START` and the closed-day list. | §10.1 |
| **A-8** | Calendar pinned to **lq-0.5**'s closed-day list (2026-04-03 `thin_market`). `zone-0.1` code runs its session logic under `definition.active(LQ05)`. The list is part of `params_hash`, so a change to it gives a new hash. | §5.3 |
| **A-9** | No special case at weekends or closed days: `om(m, n)` skips closed minutes, so `D(m)` is always the close of an open-market minute. | §8.2 |
| **A-10** | The live hole re-request (§8.5) is a **separate operational approval**, together with keep-awake and supervision. It is not part of the 2B-live authorization. | §8.5 |
| **A-11** | Research scripts whose hashes are recorded live in `bots/tradegenome_sentinel/research/zones01/` with their **own** `.gitattributes`. The staged `research/.gitattributes` is not touched. | §10, §11 |
| **A-12** | Stale text corrected: the Phase 1 MTF files are committed (`77c707ec`) and owned by this session; Phase 1 is closed (doc 29 §13.4, signed). | §2.1, §11, §15 |

---

## 2 · Existing components (inspected 2026-10-18)

### 2.1 Reused

| Component | Role |
|---|---|
| `facts/zones.py` `_fvgs(s)`, `_order_blocks(s, fvgs)` | Formation and qualification, called unchanged. Z-2 is applied as a filter on `_fvgs`' output before `_order_blocks` (§5.4). |
| `state/structure.py` `structure(s)` | `up` / `down` breaks with the broken swing `ref`, which trigger OBs. |
| `state/structure_events.py` `label_break` | The BOS / CHoCH / MSS name of the triggering break, stored as an attribute only. |
| `state/lifecycle.py` predicates | The wick-touch and own-timeframe close predicates (`touched`, `invalidated`). `zone-0.1` uses the predicates. The scan wraps them with §8 gap handling instead of `_scan`'s immediate GAP. |
| `state/indicators.py` `atr_as_of`, `segments` | ATR as of a bar's open; runs. |
| `data/session_series.build`, `data/aggregate` | 1M / 5M / 15M / 1H series. |
| `observer_mtf.series_m30` | The 30M series (Z-8). Committed in `77c707ec` (Phase 1), owned by this session; import only. |
| `context/market_context.py` | Point-in-time projection. |
| `live/source.py`, `live/feed.py` | Live merge, settle, REVISION detection. `LiveCache` records `fetched_at_ms` per minute. |
| `store/observer_load.py`, `store/mtf_load.py` | Insert-only, conflict-refusing load pattern. |

### 2.2 Timeframes

| TF | Today | `zone-0.1` |
|---|---|---|
| 4H | lq-0.5 FVG/OB with lifecycle, stored (frozen) | not in scope |
| 1H | lq-0.5 FVG/OB with lifecycle, stored (frozen) | separate `zone-0.1` rows (§3) |
| 30M, 15M | none | new |
| 5M | as-of FVG formation for `sweep_reclaim`; not stored | new persistent layer; the decision-time path unchanged |
| 3M | as-of FVG/OB formation for `sweep_reclaim`; not stored | not in scope; unchanged |
| 1M | lq-0.5 lifecycle observations | lifecycle observation stream only |

### 2.3 Incompatibilities with lq-0.5 (all deliberate, all versioned)

| # | lq-0.5 | `zone-0.1` |
|---|---|---|
| 1 | `mitigated` = 480 open-market minutes after the touch | price penetration (`z_mit_partial` / `z_mit_full`); no 480-minute window |
| 2 | `Fact.id` hashes the definition version | version-independent `zone_key` |
| 3 | `expired` = 120 bars from **confirmation**, untouched only | 120 bars from **formation**, touched or not |
| 4 | closure-spanning FVGs kept, flagged `spans_closure` | rejected (Z-2); OBs see only non-spanning FVGs |
| 5 | `fill` = ≥ 1 tick beyond the far edge | `z_mit_full` = the far edge reached |
| 6 | `gap` on the first invalid entry, immediately terminal | temporary versus confirmed gap (§8) |

---

## 3 · New 1H layer versus lq-0.5 1H

- **lq-0.5 1H** stays authoritative for what already consumes it: the observer snapshot and the `sweep_reclaim` POIs.
  It is never rewritten.
- **`zone-0.1` 1H** rows are stored under `definition = 'zone-0.1'` with distinct event kinds (§10).
  - Formations equal lq-0.5 1H formations minus closure-spanning FVGs, and minus OBs whose only in-leg displacement
    FVG spanned a closure.
  - Development period: 158 of 170 1H FVGs kept; 21 of 21 1H OBs kept (§5.4).
- The two lifecycles differ by design (§2.3). Any surface showing zones must name the layer it shows. No consumer
  may mix them.

---

## 4 · Identity and time

### 4.1 Zone key

```
zone_key = sha256(json.dumps(["B-XAU_USDT", kind, tf, side, anchor_open_ms]))[:16]
```

- `kind` is `fvg` or `ob`, `side` is `bull` or `bear`, `tf` is one of `5M`, `15M`, `30M`, `1H`.
- The anchor is the FVG middle candle, or the OB candle.
- Unique by rule: a triple qualifies at most one side, and there is one OB per (candle, side).
- No version, params, threshold, boundary, rank or row id is in the key. The version and params are stored beside it.
- Collisions are asserted and counted (M-3; expected 0).

### 4.2 Times

| Time | Definition |
|---|---|
| `formed_at` | Open of the anchor candle. Never a visibility time. |
| `confirmed_at` | Close of the last bar the rule reads (FVG `c`, OB break bar `b`): the earliest availability. |
| event `at` | Close of the observation bar that showed the event. For `z_gap`: the confirmation instant (§8). |
| `known_at` | The earliest processing instant at which evaluation publishes the row (§8.6, R5-X1). Derived from `available_at` and the deadlines; equal to `confirmed_at` / `at` on final data. |
| `recorded_at` | Wall-clock time live produced the row. Audit only; never used by a decision or replay. Null in batch builds. |

A consumer at `t` sees a zone only if `confirmed_at ≤ t` and `known_at ≤ t`, and only its events with `at ≤ t` and
`known_at ≤ t` (§8.6).

---

## 5 · Detection

### 5.1 FVG (lq-0.5 `_fvgs`, plus the Z-2 filter)

**Bars.** Three consecutive valid, completed entries `a = i−1`, `m = i`, `c = i+1` of one run (runs split at any
invalid entry).

**Bullish.**
- `a.high < c.low`.
- `bottom = a.high`, `top = c.low`.

**Bearish.**
- `a.low > c.high`.
- `top = a.low`, `bottom = c.high`.

**Qualification (Z-1, lq-0.5 unchanged).** All of:
- `top − bottom ≥ 0.15 × ATR`;
- `m.high − m.low ≥ 1.0 × ATR`;
- `|m.close − m.open| ≥ 0.5 × (m.high − m.low)`;
- the body is non-zero and points in the gap direction.

**ATR.** Wilder 14 of the same timeframe as of `a.open`. With no ATR there is no FVG. Displacement is the
middle-bar condition.

**Session discontinuity (Z-2).** A candidate is rejected when `a.close ≠ m.open` or `m.close ≠ c.open`, i.e. when a
closed window (weekend, daily break or listed closed day) lies between consecutive entries. In the session series a
time gap between consecutive entries arises only from a closure. A missing bucket is an invalid entry, and that
already splits the run. Rejected candidates are counted (`fvg_rejected_discontinuity`, M-1) and never stored.

**Timestamps.** `formed_at = m.open`, `confirmed_at = c.close`.

**Stored attributes.** `top`, `bottom`, `size`, `atr`, `middle_range`.

### 5.2 Order block (lq-0.5 `_order_blocks`, fed the Z-2-filtered FVGs)

1. **Qualifying events.** Every `up` / `down` break of `structure(s)` on the own timeframe that has a `ref` (struct-0.1
   calls them BOS, CHoCH or MSS; all qualify equally). `reset` and `ambiguous` never qualify. `break_label` is stored
   for audit only.
2. **Leg.** From `h` (the broken swing's pivot entry) to `b` (the break entry, closing at the break instant).
3. **Origin `O`.** The lowest low (bull) or highest high (bear) in the leg; ties go to the rightmost.
4. **Opposing candle.** Scan `O, O−1, O−2, O−3`. Stop at an invalid entry or a run boundary. The first candle found
   with `close < open` (bull OB) or `close > open` (bear OB) is the OB candle. Dojis never qualify. None found → no OB.
5. **Displacement (Z-5).** The first qualified, non-discontinuous FVG of the same side and timeframe with all three of
   its bars in `[O, b]`. None → no OB. `derived_from = [its zone_key]`.
6. **Zone (Z-12).** `top = high`, `bottom = low` of the OB candle. `formed_at` = its open; `confirmed_at` = close of
   `b`.
7. **Duplicates.** One OB per (candle, side), the earliest break first. Later breaks resolving to the same candle
   produce nothing and are counted (`ob_duplicate_break`, M-3).
8. **Failed confirmation.** No opposing candle, or no displacement FVG → nothing is created. Nothing provisional is
   stored.

**Counting (A-6).** `_order_blocks` is called unchanged and is the only source of created OBs. `zones01` re-walks the
same `structure(s).events` with the same selection (steps 1–7) to obtain, per qualifying break, the candidate
(side, OB candle, break bar, displacement). The first candidate per (candle, side) is the created OB; later ones are
`ob_duplicate_break`. The re-walk's created set must equal `_order_blocks`' output exactly (same candles, sides,
`confirmed_at`, displacement); any difference is an error, never a silent fallback.

### 5.3 Applicability to 5M, 15M, 30M and 1H

- **Same meaning on every timeframe.** The rules are ATR-relative, swings use `SWING_K = 2`, and the functions take any
  `SessionSeries`.
- **No closed minutes in any candle.** Closed windows begin and end on whole New York hours (whole UTC hours), so every
  5M / 15M / 30M / 1H bucket is wholly open or wholly closed. Closed buckets are omitted from the series.
- **1M as the observation stream.** The 1M session series holds open-market completed minutes only. Off-session
  CoinDCX prints are never observations (existing contract).
- **Calendar (A-8).** Open / closed minutes, session entries, `E` and `D(m)` all use `sessions.closed` under
  `definition.active(LQ05)`: weekends, New York 17:00–18:00 daily breaks and the lq-0.5 closed-day list
  (2026-04-03 `thin_market`). Series are built and detection runs under that context, whatever definition is active
  in the caller.
- **Start (path dependence).** Wilder ATR and swings depend on the run start, so every build — batch, live, test
  reference — starts at `HISTORY_START` (2026-01-19 12:00 UTC).

### 5.4 Development-period measurements (read-only, 2026-10-18)

**Basis.**
- Gated 1M cache `0c6c9a4616ea` truncated before `DEV_TO` (2026-06-24 00:00 IST). Zones counted with `confirmed_at` in
  [`DEV_FROM` 2026-02-19 00:00 IST, `DEV_TO`).
- Canonical window: the lq-0.2 development period after amendment D1 (owner, 2026-10-13; `data/gate_lq02.PERIODS`,
  recorded in every artifact's `identity.periods`). `data/gate.PERIODS` (development from 2026-02-01) is the
  pre-amendment table and is not used by `zone-0.1`.
- FVG counts below are before the Z-2 filter; G5 M-1 (doc 30 §7) reports them after it (difference = the Z-2 column).
- Formation only: no lifecycle, no outcome, no P&L.
- The script lives outside the repo (session scratchpad, `z_measure_dev.py`). M-1 / M-2 will re-run it as a committed,
  hashed script.

| TF | FVGs (bull / bear) | rejected by Z-2 | OBs (before → after Z-2) | OB candle → break, bars (min / median / p99 / max) |
|---|---|---|---|---|
| 5M | 2,646 (1,288 / 1,358) | 25 (0.94%) | 408 → 405 | 3 / 5 / 13 / 14 |
| 15M | 796 (392 / 404) | 13 (1.63%) | 121 → 121 | 3 / 6 / 14 / 14 |
| 30M | 349 (157 / 192) | 11 (3.15%) | 43 → 41 | 3 / 5 / 11 / 11 |
| 1H | 170 (76 / 94) | 12 (7.06%) | 21 → 21 | 3 / 5 / 12 / 12 |

These are descriptive only. Z-1 forbids tuning thresholds on outcomes.

---

## 6 · Lifecycle

### 6.1 Model
Events are immutable rows, written once at the instant they became knowable. The state at `t` is a pure projection of
events with `at ≤ t`. No event is erased or rewritten when the state changes.

### 6.2 Events

All kinds are ≤ 16 characters and carry the prefix `z_`, so they never collide with an lq-0.x kind.

Notation: `bottom < top`, `mid = (top + bottom) / 2`. A **bullish** zone sits below price and is penetrated downward
from `top` toward `bottom`; its near edge is `top` and its far edge `bottom`. A **bearish** zone is the mirror image:
near edge `bottom`, far edge `top`.

| Kind | Bullish zone | Bearish zone | Series |
|---|---|---|---|
| (creation) | the zone row at `confirmed_at` | same | own timeframe |
| `z_touch` | the first 1M bar opening at or after `confirmed_at` with `low ≤ top` and `high ≥ bottom` (a wick is enough) | same intersection test | 1M |
| `z_mit_partial` | the first 1M bar from the touch bar on with `low ≤ mid` | `high ≥ mid` | 1M |
| `z_mit_full` (Z-3) | the first 1M bar from the touch bar on with `low ≤ bottom` (far edge reached) | `high ≥ top` | 1M |
| `z_invalid` (Z-7) | the first own-timeframe completed bar opening at or after `confirmed_at` with `close < bottom` | `close > top` | own timeframe only |
| `z_expired` (Z-4) | the expiry instant `E` (§6.5); attribute `touched` | same | own-timeframe calendar |
| `z_gap` | a confirmed unrecoverable gap (§8) | same | any series scanned |

**Rules that follow from the table.**
- **Z-7.** A 1M close beyond the far edge produces at most `z_mit_full`, never `z_invalid`.
- **The confirming bar** never invalidates its own zone.
- **Shared bars.** The touch bar may also be the `z_mit_partial` / `z_mit_full` bar.

### 6.3 Derived state

```
state(t) =
  pending              if t < confirmed_at
  INVALIDATED          if z_invalid at ≤ t     ┐
  EXPIRED              if z_expired at ≤ t     │ terminal: at most one per zone
  UNKNOWN              if z_gap     at ≤ t     ┘
  FULLY_MITIGATED      elif z_mit_full    at ≤ t
  PARTIALLY_MITIGATED  elif z_mit_partial at ≤ t
  TOUCHED              elif z_touch       at ≤ t
  ACTIVE               otherwise                (CREATED = the instant confirmed_at)
```

**Mitigation is progress, never terminal.** A FULLY_MITIGATED zone can still become INVALIDATED, EXPIRED or UNKNOWN,
and its earlier events remain.

**Transitions are one-way.** Progress levels may coincide on one bar, and all their events are recorded. After a
terminal event nothing is scanned or recorded.

### 6.4 Precedence (one rule for every case)

1. **Order of emission.** Events are emitted in time order. An event at instant `x` is emitted only when every
   observation it depends on, up to `x`, is **resolved**: present, or confirmed missing (§8).
   - While an earlier observation is unresolved, nothing at or after it is emitted for that zone. That includes
     `z_expired`.
2. **Same instant.** Events at one instant are ordered
   `z_touch < z_mit_partial < z_mit_full < z_invalid < z_expired < z_gap`.
3. **Terminal events.** At most one terminal event per zone, with priority `z_invalid > z_expired > z_gap`.
   - **Invalid and expiry at the same instant.** If `E` is also the close of an own-timeframe bar beyond the far edge,
     only `z_invalid` is recorded.
   - **A gap before E.** If a confirmed gap lies before `E` and after the zone's last resolved observation, the outcome
     in that span can't be known: `z_gap` is recorded and `z_expired` is not.
   - **A gap after E.** If `E` precedes the gap's missing minute, `z_expired` was already emitted and the gap is
     irrelevant.
4. **Same observation interval.** A zone can be touched (1M) and invalidated (own-timeframe close) within one
   own-timeframe bar. Both are recorded, each at its own instant.

### 6.5 Expiry (Z-4): exact convention

**Bars.** The own-timeframe **session entries** in time order. These are every open-market bucket of that
timeframe, valid or invalid; closed buckets are not entries. The calendar is independent of whether data is present.

**Counting.**
- Bar 1 is the anchor entry (`opened_at = formed_at`). Bar `n` is the `(n−1)`th entry after it.
- **Expiry instant `E` = the close of bar 120** = `entries[idx(anchor) + 119].closes_at`.
- There is no reset on touch, and closures don't count.

**First eligible expiry instant.** `E`, and only if `E > confirmed_at`.
- **FVG.** Confirmation is the close of bar 2 (`m` is bar 1, `c` is bar 2), so `E` always comes 118 bars after
  availability. No FVG can violate the rule.
- **OB.** Confirmation is the close of bar `k`, the break bar counted from the OB candle. `E > confirmed_at` holds iff
  `k < 120`.

**Detector analysis (B-1).**
- The OB rule bounds the opposing candle to `O−3 … O`, but it doesn't bound `b − O`. A broken swing can be arbitrarily
  far back within a run, so `k ≥ 120` is possible in principle.
- Measured development maximum for `k`: 14 (5M), 14 (15M), 11 (30M), 12 (1H). The frozen lq-0.5 1H/4H values are 12 and
  10. **No observed case violates the rule.**

**B-1 rule (CTO: option A).** It applies after `_order_blocks`, which already keeps one OB per (candle, side), the
earliest break.
1. **Excluded when `E ≤ confirmed_at`**, i.e. `k ≥ 120`: the OB is not created. It gets no row, no event and no
   availability. A `k = 119` OB is created, since `E` is the close of bar 120, one bar after confirmation.
2. **Counted exactly once**, as `ob_expired_before_available`, keyed by the would-be `zone_key`.
   - The candle stays consumed: `_order_blocks`' one-per-(candle, side) rule already saw it. A later break resolving
     to the same candle creates no OB and adds no second count.
   - That later break would confirm even later, so it would be excluded too.
3. **Deterministic.** `E` is known at the would-be confirmation, because bar 120 is at or before bar `k`.
   - The exclusion is dated at that instant.
   - A prefix build ending before it counts 0; any build at or after it counts 1.
   - Restarts and rebuilds give the same count.
   - FVGs are never excluded (`k = 2`).

---

## 7 · Sessions, timeframes and consumers

- **Incomplete candles** are never inputs.
- **Missing candles.** The entry is invalid: the run breaks, so there is no triple, no OB search and no structure
  reference across it. Recovery follows §8.
- **Session discontinuities.** No candle contains closed minutes (§5.3). Spanning FVG triples are rejected (Z-2).
  Closures neither age a zone nor count as gaps.
- **Higher timeframe to lower timeframe.** A zone of timeframe Z is visible to a consumer of a lower timeframe C at `t`
  iff `confirmed_at ≤ t`. Bars closing at the same `t` are both complete. A forming higher-timeframe bar is never read.
- **Consumers.** Entry 1M / 3M / 5M and exit 1M / 3M / 5M / 15M (`execution_selector`) are kept for later integration.
- **Existing 3M/5M decision-time consumers (C-3, Z-10).** `ctx.fvgs`, `ctx.order_blocks` and `sweep_reclaim` are
  unchanged. They keep the lq-0.5 behaviour, including closure-spanning FVGs. `zone-0.1` 5M zones therefore equal
  `ctx.fvgs("5M")` minus the spanning candidates (ZT-21).
- **Regime and structure.** `regime-0.2` stays authoritative and is not an input. Structure breaks are read, never
  changed.

---

## 8 · Missing data: temporary versus confirmed gaps

### 8.1 Inputs
Every 1M minute is an input fact `(minute, ohlcv, available_at)`.
- **Live (A-1):** `available_at` = the `fetched_at_ms` of the minute's first `LiveCache` observation with
  `fetched_at_ms ≥ close + SETTLE_SECONDS` (20 s). Observations inside the settle window are not settled and never
  make a minute present.
- **Content (A-2):** the `ohlcv` is the content of that first settled observation. A later observation with different
  content is never applied in this dataset; it is counted once as `late_revision` (keyed by the minute's open, dated at
  its first `fetched_at_ms`) and surfaced live as a REVISION.
- **Source precedence (A-4):** a `LiveCache` arrival applies wherever one exists, also for a minute that is in the DB
  archive or the gated cache. Otherwise the minute comes from the archive or the gated cache with
  `available_at` = its close.
- **Final-data replay** (the gated cache, the archive, no `LiveCache`): `available_at` = the minute's close. That data
  is the immutable record of its dataset.

### 8.2 Deadline (Z-13, CTO) — identical in live and replay

**Open-market minutes.** These are the minutes `t` with `sessions.closed(t) is None`, in time order.
`om(m, n)` = the `n`th open-market minute counting `m` as the 1st. Closed-market minutes are skipped, so they never
count.

**Deadline of a minute.** `D(m)` = the close of `om(m, 60)`. That is the end of 60 minutes of open-market time
starting at `m`'s open.

**Effective presence at processing instant `T`.**
```
present(m, T)  ⇔  available_at(m) ≤ min(T, D(m))
```
- This is a pure function of the inputs and `T`. Live and replay evaluate exactly this.
- Final-data replay has `available_at = m.close ≤ D(m)`, so every stored minute is present from its close.

**Status of an open-market minute `m` with `m.close ≤ T`:**

| Status | Condition |
|---|---|
| present | `present(m, T)` |
| **temporarily missing** | not present and `T < D(m)` |
| **confirmed missing** | not present and `T ≥ D(m)`: never available, or `available_at(m) > D(m)` |

A minute that arrives exactly at `D(m)` counts as recovered.

**Closures (A-9).** No special case. `om(m, n)` skips every closed minute, so a hole just before a weekend or a closed
day has its deadline in the next session, and `D(m)` is always the close of an open-market minute.

### 8.3 Effect on a zone

Each zone is evaluated over the minutes opening at or after its `confirmed_at`, in order. Its own-timeframe buckets are
made of the same minutes. The **first expected missing minute** `m*` is the first such minute that is not present.

1. **Recovery window** (`T < D(m*)`).
   - Evaluation of that zone stops at `m*`: no event at or after `m*.open` is emitted, `z_expired` included.
   - Nothing is terminated, and the derived state keeps its last value.
   - Surfaces may show the derived flag `observation_pending`, which is not an event.
2. **Recovery** (`available_at(m*) ≤ D(m*)`). Evaluation resumes through `m*`.
   - Events are stamped with their true market instants `at`, and live records the delay in `recorded_at`.
   - Nothing already shown changes, so this is not a REVISION.
   - The next missing minute, if any, becomes `m*` with its own deadline.
3. **Deadline passed** (`T ≥ D(m*)` and `m*` not recovered). `z_gap` is recorded with `at = D(m*)`, and the zone is
   **UNKNOWN** (terminal).
   - Every event that would fall in `[m*.open, D(m*)]` stays unemitted, because the outcome there can't be known.
   - If `E < m*.open`, `z_expired` was already emitted before the gap and the gap doesn't matter (§6.4).
4. **Late correction** (`available_at(m) > D(m)`).
   - In this dataset the minute stays missing permanently, for every zone and every formation. It is never applied.
   - It is counted exactly once (`late_minute`, keyed by the minute's open) at its first `available_at`, and live
     surfaces it as a REVISION.
   - It enters history only through a new dataset id and a full re-derivation. Stored rows are never updated or
     deleted (`sentinel_fact_events` triggers enforce this).
5. **Formation (A-3).** Formation is evaluated per timeframe. Let `u` be the first open-market minute (any minute,
   since every bucket of every timeframe is made of them) that is **unresolved** at `T`: `u.close ≤ T`, not present,
   and `T < D(u)`.
   - **Withholding.** Every formation of that timeframe with `confirmed_at ≥ u.close` is withheld. It is not emitted,
     not stored, not visible and not counted (no Z-2, duplicate or B-1 count either). Formations with
     `confirmed_at ≤ u.open` read only bars closed before `u` and are unaffected.
   - **No provisional zone.** Nothing computed from a series in which `u` is still an invalid entry may become final
     or persistent. When `u` resolves, formation from `u` on is recomputed from scratch; the withheld results are
     discarded, never compared or merged.
   - **Recovery** (`available_at(u) ≤ D(u)`). The bucket is valid, the run is not split, and formation proceeds with
     the true `confirmed_at` of each zone; live records the delay in `recorded_at`. Not a REVISION.
   - **Confirmed missing** (`T ≥ D(u)`). The bucket stays invalid permanently. **Post-gap restart:** the run ends
     before `u`'s bucket and a new run starts after it, with a fresh ATR warm-up (14 bars) and fresh swings. Formation
     is then exactly that of a final-data build containing the same hole. No zone forms across it.
   - **Next hole.** The next unresolved minute becomes `u`. Holes are resolved in time order.
   - **Lifecycle** (items 1–3) applies to zones that exist; a withheld zone has no events until it is emitted.

**Consequence for live** (from the observed feed history). The machine-sleep pauses of 2026-10-17/18 lasted 42–142
minutes. Three exceeded 60 minutes of open-market time. In live, under Z-13, zones whose evaluation crossed the start of
such a pause would end UNKNOWN, and the minutes backfilled after the deadline would count as `late_minute`. A
final-data replay of the gated or archived history would not show these gaps. Keeping the collector awake and
supervised (the operational item from the 2026-10-18 polling review) avoids this. It is an operational dependency, not
a rule change.

### 8.4 Parity
- Live and replay run the same function over `(minute, available_at)`.
- **Replay over the live-recorded stream** (arrival times from `LiveCache`) reproduces live exactly.
- **Replay over final data** differs from live only where live data arrived late. Those cases are counted (`late_minute`)
  and visible through `recorded_at`.

### 8.5 Live operation
Today the feed re-polls only from the newest stored minute minus 5 minutes. A hole re-request before `D(m)` would let
live recover holes. **A-10:** this change to `live/feed.py` is a separate operational approval (with keep-awake and
supervision), not part of 2B-live. Without it, a hole that the regular poll doesn't refill becomes confirmed missing.
Either way the rule is unchanged.

### 8.6 R5-X1 — visibility instant of withheld or delayed rows (DECIDED: Option A, CTO, 2026-10-18)

**Problem.** Under §8.3 (recovery) and A-3 (withholding), a row with market instant `x` may first be published at a
later processing instant `y`. A projection "`at ≤ t`" alone would show it at `t ∈ [x, y)`, before live could know it.

**Decision (Option A).** Every zone, lifecycle event and count carries `known_at`, the earliest processing instant at
which evaluation publishes it. A row is visible at `t` iff `at ≤ t` and `known_at ≤ t` (`confirmed_at` for a zone).
- `resolved(m)` = `available_at(m)` if the minute is present by `D(m)`, else `D(m)`.
- `known_at` = max(`at`, `resolved(m)` over the minutes the row depends on): every minute closing by `confirmed_at`
  (zone, count) or by `at` (event); for `z_gap`, the minutes through `m*` (so `known_at` = `D(m*)`).
- `at` stays the market instant. `known_at` is a pure function of the inputs, identical in live and replay; never
  `recorded_at` or the wall clock. A late correction (§8.3.4) changes nothing.
- **Stored form (Z-6 reuse, no schema change).** `attributes.known_at_ms` on `sentinel_facts` and
  `sentinel_fact_events` (both `attributes JSON`), present only when `known_at` differs from the market instant; absent
  means equal. Fixed when first written, so insert-only holds.

**Final data (corrected).** On final-data replay `known_at` = `at` for every row, holes included, so G1–G5 outputs
are unchanged. While a minute `u` is absent, the run restarts after it; the 14-bar ATR warm-up (≥ 70 minutes on 5M)
outlasts `D(u)` (60 open minutes), so no formation confirms in `[u.close, D(u))`, and a lifecycle reaching `m*` ends with
`z_gap` at `D(m*)`. With the current parameters, the A-3 guard therefore withholds only formations that detection
cannot produce; it stays enforced and tested. The gated development data has **0 missing minutes** (M-5). Delayed
visibility arises only over recorded live arrivals.

---

## 9 · Overlap and confluence

- Zones never merge, and no deduplication happens across kind or timeframe. Identical ranges keep separate keys.
- **The only stored link** is OB `derived_from` → the displacement FVG's `zone_key`. That FVG is always a stored
  `zone-0.1` zone of the same timeframe and side, so the link always resolves.
- **Overlap is computed as of `t`, never stored.** `overlaps(z1, z2, t)` requires both zones to be non-terminal and
  their intervals to intersect. It returns the intersection and each zone's share.
- No ranking, scoring or entry selection in Phase 2.

---

## 10 · Persistence (Z-6: conditional reuse) — compatibility and isolation evidence

Read-only checks: SELECT statements, 2026-10-18.

| Check | Evidence | Result |
|---|---|---|
| Identity | `sentinel_facts UNIQUE (dataset_id, definition, params_hash, fact_key)`; `definition VARCHAR(32)`, `params_hash CHAR(16)`, `fact_key CHAR(16)` | `('zone-0.1', 16-hex params, 16-hex zone_key)` fits |
| Columns | `kind VARCHAR(32)` (`fvg`/`ob`), `tf VARCHAR(8)` (`30M`), `side VARCHAR(16)` (`bull`/`bear`), `price DECIMAL(18,6)` (midpoint of 2 dp prices ≤ 3 dp), `derived_from JSON`, `attributes JSON` | fits |
| Event identity | `sentinel_fact_events UNIQUE (fact_id, kind, at_ms)`, `kind VARCHAR(16)` | `z_mit_partial` = 13 chars, the longest; fits |
| Stored definitions | lq-0.2 (dataset 2, 2,013 facts), lq-0.3 (3, 2,002), lq-0.4 (4, 2,002), lq-0.5 (5, 2,591). Zones only under lq-0.5: 1H fvg 391 / ob 55; 4H fvg 125 / ob 18 | no `zone-0.1` rows exist |
| Event kinds stored | `ce`, `expired`, `fill`, `invalid`, `mitigated`, `pooled`, `run`, `sweep`, `sweep_failed`, `sweep_unresolved`, `taken`, `touch` | no `z_` kind; no collision possible |
| Readers | `viewer/db_source.py:59–63`, `store/observer_load.py:132,152`: both filter `(dataset_id, definition, params_hash)`. No reader in `app/`. `sentinel_db.php` only names the tables (grants, verify). | isolated by definition |
| Triggers | `sentinel_fact_events`: no UPDATE, no DELETE. **`sentinel_facts`: none.** | the fact table's append-only property rests on the loader (insert-only) |

**Conditions for reuse.** All must be re-verified at implementation time (ZT-24):
1. Rows use `definition = 'zone-0.1'` and `params_hash = sha256(zone-0.1 params)[:16]`. Event kinds are `z_*` only.
2. Every `zone-0.1` query filters on `definition = 'zone-0.1'`. The loader refuses any other definition and refuses
   non-`z_` kinds.
3. The loader is insert-only, refuses conflicts and plans by default (the `mtf_load` pattern). `--commit` runs only with
   owner approval.
4. A test shows lq-0.x readers return 0 `zone-0.1` rows, and the `zone-0.1` reader returns 0 lq-0.x rows.
5. If any condition can't hold, fall back to new tables `0020` / `0021` with append-only triggers (revision 2,
   Option B). That needs separate approval.

**Artifact.**
- File: `storage/bot-sentinel/observer/0c6c9a4616ea/zones_zone-0.1_<rows-sha>.json`, write-once.
- Contents: identity, params, `R`, and the code hashes of `facts/zones.py`, `facts/zones01.py` and
  `state/{structure,swings,lifecycle,indicators}.py`.
- The build and measurement scripts live in `bots/tradegenome_sentinel/research/zones01/` with their own
  `.gitattributes` (`*.py -text`), so their recorded hashes survive a checkout (A-11). The staged
  `research/.gitattributes` of the parallel session is not touched.

### 10.1 Pinned identity rules (A-5, A-7, A-8)

**Live persistence (A-5).** Disabled by default. Nothing in live writes a `zone-0.1` row to the database or to a
durable file. The loader runs in plan mode by default; `--commit` needs separate owner approval.

**Dataset identity.** Batch rows belong to the dataset of the data they were derived from: the gated 1M cache
`0c6c9a4616ea`, resolved through `sentinel_datasets.dataset_key` exactly as `store/mtf_load.py` does
(`identity.lq02_dataset_id`). The artifact records that key; the loader refuses an artifact whose key is not loaded.

**Canonical `params_hash` (A-7).**
```
params = {
  "fvg_min_atr": "0.15", "displacement_atr": "1.0", "body_share": "0.5", "atr_length": 14,
  "ob_search_bars": 3, "swing_k": 2, "zone_tfs": ["5M", "15M", "30M", "1H"],
  "expiry_bars": 120, "deadline_open_minutes": 60, "settle_seconds": 20,
  "history_start": "2026-01-19T12:00:00+00:00",
  "closed_days": [["2026-04-03", "thin_market"]]            # A-8: the lq-0.5 list, sorted by date
}
params_hash = sha256(json.dumps(params, sort_keys=True, separators=(",", ":")).encode()).hexdigest()[:16]
```
- Values are taken from the code constants at build time (not typed in), so a changed constant changes the hash.
- Decimals are strings, timestamps ISO-8601 UTC, lists in the order shown.
- `zone_key` contains none of these (§4.1); `definition = 'zone-0.1'` is stored beside `params_hash`.

**Revision policy.**
- Stored rows are never updated or deleted.
- A change of any parameter → a new `params_hash`; rows of the old hash stay.
- A change of rule → a new `definition` (e.g. `zone-0.2`); `zone-0.1` rows stay.
- A data correction (late minute, late revision) → a new dataset id and a full re-derivation (§8.3.4, A-2).
- A code change that alters output under unchanged params and definition is a defect: the build's rows hash differs
  from the stored one and the loader refuses (`Conflict`).

---

## 11 · Phase 2B implementation plan (slices and gates: doc 30 §6; Slices 1–5 authorized, §14)

| Step | File | Change |
|---|---|---|
| 1 | `facts/zones01.py` (new) | `VERSION`, `ZONE_TFS`, `PARAMS`, `params_hash`, `zone_key`, `detect` (lq-0.5 functions plus the Z-2 filter, B-1, the A-6 counters), later the §6 lifecycle with the §8 resolution, `state_at`, `overlaps`. Leaves `facts/zones.py` and `facts/model.py` untouched. |
| 2 | `tests/test_sentinel_zones01.py` (new) | The §13 matrix. |
| 3 | `context/market_context.py` | An additive `zones01` provider; `fvgs` / `order_blocks` unchanged. |
| 4 | `research/zones01/build.py` (new, own `.gitattributes`) | Artifact; 30M via `series_m30`. |
| 5 | `research/zones01/measure.py` (new) | §12, development period only, write-once output. |
| 6 | `store/zone_load.py` (new) | Plan / commit loader under the §10 conditions. Plan only; `--commit` not run without approval. |
| 7 (2B-live) | `live/source.py` | `zone-0.1` in rebuild; `available_at` (A-1, A-4). No persistence (A-5). The hole re-request in `live/feed.py` is separate (A-10). |
| 8 (2C) | viewer | Layer-labelled drawing. |

**Ownership (A-12).** `observer_mtf.py`, `execution_selector.py`, `mtf.js`, `execsel.js` and the MTF hunks of
`live/source.py` and the viewer are committed in `77c707ec` and owned by this session. The parallel session's staged
sr-0.5 set (engine, `sweep_reclaim`, `research/{plan,replay}.py`, `research/.gitattributes`, `viewer/candidates.py`, …)
is not touched by any step.

---

## 12 · Measurement plan (development period only; run in Slice 5, results in doc 30 §7 G5)

| ID | Measure |
|---|---|
| M-1 | Zone counts by tf × side × kind; per 1,000 session bars; `fvg_rejected_discontinuity`; OBs lost to Z-2 |
| M-2 | Size in ATR and in ticks (min / p10 / median / p90 / max); OB qualification rate per qualifying break |
| M-3 | `zone_key` collisions (expect 0); `ob_duplicate_break`; duplicate events (expect 0) |
| M-4 | Event counts by kind; terminal shares; time to touch / partial / full in own-timeframe bars; zones still open at the end |
| M-5 | Temporarily missing minutes, recovered (with delay) versus confirmed at `D(m)`; `z_gap` count by tf; `late_minute` count (live) |
| M-6 | OB candle → break `k` distribution; `ob_expired_before_available` count (B-1) |
| M-7 | Parity: prefix property at 200 sampled instants; minute-by-minute replay of 3 recorded live days (with `available_at`) against live output; mismatches (expect 0) |
| M-8 | Compatibility: 1H against lq-0.5 minus Z-2 exclusions; 5M against `ctx.fvgs("5M")` minus the spanning ones; frozen hashes unchanged |
| M-9 | Cost: full build time and peak memory per tf; incremental live rebuild delta against the current about 40 s |

No profit, hit-rate or outcome metric. No claim of acceptable performance, parity or compatibility is made until the
measurement has run and its output file is cited.

---

## 13 · Acceptance-test matrix

| ID | Test |
|---|---|
| ZT-1 / 2 | Bull / bear FVG boundaries; `formed_at = m.open`; `confirmed_at = c.close` |
| ZT-3 | Each qualification failure gives no FVG (size, middle range, body share, body direction, doji, no ATR) |
| ZT-4 | Z-2: a triple across a weekend, daily break or listed closed day is rejected and counted; never stored |
| ZT-5 | Valid bull / bear OB: candle selection, full range, `confirmed_at = b.close`, `derived_from` |
| ZT-6 | No OB: no opposing candle; no in-leg displacement; displacement only from a spanning FVG; invalid entry or run boundary in the search |
| ZT-7 | Two breaks to one candle: one OB, the earliest break, `ob_duplicate_break` |
| ZT-8 | No look-ahead: invisible at `confirmed_at − 1 min`, visible at `confirmed_at`; prefix property |
| ZT-9 | Bull and bear geometry: near-edge wick touch; midpoint gives `z_mit_partial`; the far edge reached gives `z_mit_full`; one tick short does not |
| ZT-10 | A `z_mit_full` zone is later invalidated by an own-timeframe close: both events kept, final INVALIDATED |
| ZT-11 | Z-7: a 1M close beyond the far edge doesn't invalidate; an own-timeframe close does; the confirming bar never does |
| ZT-12 | Precedence: same-instant ordering; `z_invalid` over `z_expired`; touch and invalidation in one own-timeframe bar |
| ZT-13 | Expiry: `E` = close of bar 120 from the anchor; touched zones expire too; closures not counted; `E > confirmed_at` for every FVG |
| ZT-14 | B-1: a synthetic OB with `k = 120` is not created and counted once; `k = 119` is created; a second break on the same candle adds no OB and no second B-1 count (it is an `ob_duplicate_break`, §5.2.7); the A-6 re-walk equals `_order_blocks`' output; prefix builds before / after the would-be confirmation count 0 / 1; restart and rebuild give the same count |
| ZT-15 | Recovery: a minute with `available_at ≤ D(m)` (including exactly `D(m)`) resumes evaluation; events keep their market `at`; no `z_gap`; no REVISION; closed minutes don't count toward the 60 (a hole just before a weekend) |
| ZT-16 | Deadline: `z_gap` at `D(m*)`, UNKNOWN; events in `[m*.open, D(m*)]` and a blocked `z_expired` are not emitted; `E < m*.open` gives `z_expired` first; a minute arriving after `D(m)` is a late correction (never applied, counted once); a content change after presence is never applied and is counted once as `late_revision` (A-2); a settle-window observation does not make a minute present (A-1); a `LiveCache` arrival overrides the archive's close (A-4); live and replay over the same `(minute, available_at)` stream agree |
| ZT-17 | Gap and formation (A-3): while a minute is unresolved, no formation confirmed at or after its close is emitted, stored or counted; after recovery the formations equal those of the hole-free data, with their original `confirmed_at`; after `D(u)` they equal those of a final-data build with the hole (post-gap restart, fresh ATR warm-up); no withheld result ever survives |
| ZT-18 | Overlap: FVG and OB keep both keys; `overlaps` as of `t`; empty once either is terminal |
| ZT-19 | Idempotency: two builds byte-identical; loader plan inserts 0 on rerun; Conflict on changed content |
| ZT-20 | Live/replay parity over a recorded `(minute, available_at)` stream; restart from stored minutes equals an uninterrupted run |
| ZT-21 | Compatibility: 1H equals lq-0.5 minus Z-2 exclusions; 5M equals `ctx.fvgs("5M")` minus spanning; `ctx` providers and `sweep_reclaim` suites unchanged |
| ZT-22 | Regression: lq-0.5 snapshot, regime-0.2 pins, mtf artifact `e05527ad`, P4 / P6 / oracle outputs unchanged; `facts/zones.py` byte-identical |
| ZT-23 | Key stability across thresholds and versions; no collisions on the development data |
| ZT-24 | Storage isolation: the §10 conditions 1–4; live persistence disabled by default; loader plan-only by default; canonical `params_hash` from the code constants (§10.1) |

---

## 14 · Status of decisions

| Item | Status |
|---|---|
| Z-1 … Z-13, B-1 | Decided by the CTO (§1.1) |
| A-1 … A-12 | Decided by the CTO (§1.3, revision 5) |
| R5-X1 | Decided by the CTO: Option A, `known_at` (§8.6, revision 6) |
| Specification | **Approved for design** (CTO, 2026-10-18) |
| Phase 2B implementation | **Slices 1–5 authorized** (CTO, 2026-10-18; gates in doc 30 §7); Slices 6–7 not authorized |
| Operational dependency | A keep-awake, supervised live collector, so live gaps stay under the Z-13 deadline (§8.3); the hole re-request is a separate approval (A-10) |

---

## 15 · Consistency checks and dependencies

| Against | Result |
|---|---|
| **Four-phase roadmap** | No Phase 3 (rejection candles) or Phase 4 (strategy comparison) content. Touches create no signal. |
| **Frozen lq-0.5 evidence** | Not read for writing and not changed. `zone-0.1` is a separate definition, with separate rows and separate event kinds. lq-0.5 1H remains authoritative for its consumers. |
| **3M / 5M decision-time consumers** | `ctx.fvgs`, `ctx.order_blocks` and `sweep_reclaim` are unchanged (C-3, Z-10). The Z-2 filter applies only inside `zone-0.1`. |
| **Regime-0.2 baseline** | Not an input and not changed. |
| **Phase 1** | **Closed** (A-12): committed `77c707ec`; closure record signed in doc 29 §13.4 (2026-10-18). Gates 6D–6F accepted, verification policy (c), 1D deferred. |

All results from this layer are development-period research and make no profitability claim.

---

## 16 · Revision history and superseded wording

| Rev | Date | Change |
|---|---|---|
| 1 | 2026-10-18 | Initial specification |
| 2 | 2026-10-18 | CTO brief: Sentinel only, four-phase roadmap, no Phase 3 / 4 content |
| 3 | 2026-10-18 | Z-1 … Z-12 |
| 4 | 2026-10-18 | B-1 option A, Z-13; approved for design |
| 5 | 2026-10-18 | A-1 … A-12 (§1.3); R5-X1 raised (§8.6); Slice 1 authorized |
| 6 | 2026-10-18 | R5-X1 Option A, `known_at` (§4.2, §8.6); two §8.6 statements corrected; status (§14) |
| 6 (note) | 2026-10-19 | Editorial: §5.4 canonical-window source and pre-Z-2 count note; §11 / §12 headings brought up to date |

**Superseded in revision 6** (the revision-5 wording, kept for the record):

| Where | Revision 5 wording | Replaced by |
|---|---|---|
| §1.2 | "**R5-X1** (§8.6): the visibility instant of rows whose emission is withheld or delayed. Blocks Slice 3" | decided (§8.6) |
| §4.2 | "In addition, a zone or event withheld at `t` (§8.3, A-3) is not seen. The exact visibility instant of a withheld or delayed row is R5-X1 (§8.6, open)." | `known_at ≤ t` |
| §8.6 | "It also breaks the prefix property near holes, even in final-data replay: a zone confirmed between `u.close` and `D(u)` exists in the full build at `confirmed_at`, but an evaluation at `T < D(u)` withholds it." | incorrect: no such zone exists on final data (post-gap warm-up) |
| §8.6 | "The real development data has holes, so M-7's 200 sampled instants fall under it wherever a sample lies within `D(u)` of a hole." | incorrect: 0 missing minutes (M-5) |
| §14 | "R5-X1 · **Open** (§8.6); blocks Slice 3"; "**Slice 1 authorized** … Slices 2–7 not authorized" | decided; Slices 1–5 authorized |

**Superseded in revision 5** (the revision-4 wording, kept for the record):

| Where | Revision 4 wording | Replaced by |
|---|---|---|
| header | "Revision 4 records the CTO's final decisions on B-1 and Z-13 … Nothing in this document accepts a Phase 1 gate." / "Phase 2B implementation is NOT authorized and has not started." | revision-5 header |
| §1.2 | "None for the design. The only open item is the **Phase 2B implementation authorization**, which has not been given." | R5-X1 and the remaining slice authorizations |
| §2.1 | `series_m30`: "An untracked file of the parallel session; import only, after coordination." | committed in `77c707ec`, owned by this session (A-12) |
| §4.2 | visibility by `confirmed_at ≤ t` / `at ≤ t` only | plus "not withheld at `t`"; exact instant R5-X1 |
| §8.1 | "**Live:** `available_at` = the minute's first settled observation, `fetched_at_ms` in `LiveCache`." | A-1, A-2, A-4 |
| §8.3.5 | "A bucket is valid only when all its minutes are present, so a missing minute splits the run. If the minute is recovered, the zone forms with its true `confirmed_at` and a later `recorded_at`. If it is confirmed missing, the bucket stays invalid and no zone forms across it." | A-3 withholding, recovery and post-gap restart |
| §8.5 | "Before `D(m)`, live must re-request any hole at least once. This is an operational step in `live/feed.py` (2B-live)." | A-10: a separate operational approval |
| §11 | step 4 `research/zones01_build.py`, step 5 `research/zones01_measure.py`; "**Coordination.** `observer_mtf.py`, `execution_selector.py`, `mtf.js` and `execsel.js` are untracked files of the parallel session … It was unreachable on 2026-10-18." | `research/zones01/` (A-11); ownership note (A-12) |
| §13 ZT-17 | "Gap and formation: a hole splits the run until resolved; formation appears with the original `confirmed_at`" | A-3 wording |
| §14 | "Phase 2B implementation: **Not authorized; not started**" | Slice 1 authorized |
| §15 | "**Phase 1** · Still open with the owner and not accepted here …" | Phase 1 closed (A-12) |
