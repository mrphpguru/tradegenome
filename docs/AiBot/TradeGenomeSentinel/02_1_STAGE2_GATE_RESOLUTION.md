# TradeGenome Sentinel — Stage 2.1: Gate Blocker Resolution

Generated 2026-10-13 · builds on `02_STAGE2_DATA_QUALITY_REPORT.md` · spec `01_DEFINITIONS.md` (`lq-0.1`, unchanged
in this stage) · machine report `storage/bot-sentinel/reports/stage2_1_20261013_073009/resolution.json` (all counts
below come from it; it also embeds the full re-run Stage 2 gate).

## Verdict: **BLOCKED — requires owner policy decisions**

No threshold or definition was changed. No production policy was switched. Two blockers remain, and both are policy
questions rather than data defects:

1. **DQ-7.** The production rule (Policy A) excludes 3.82% of development and 5.18% of validation.
   - Policy B (dependency-aware, same definitions) brings the measurable windowed part to 0.38% and 0.00%. Its
     history-dependent part cannot be counted before Stage 3.
   - Proposal S (session calendar) brings both to 0.00%, but it changes how indicators treat closed-market bars.
2. **January discrepancies.** They cannot reach development through any fixed window. They *can* reach it through
   history-dependent facts (a 4H level or POI lives 120 bars, until 2026-02-08) unless history before
   2026-01-19 12:00 UTC is cut.

---

## 1 · Missing-bar propagation

### 1.1 The four missing minutes are all weekend closures

Verified with `America/New_York` (§3 of this report):

- All four missing 1M bars fall in the **spot-gold weekend closure**.
- Every bucket they invalidate, on every timeframe, lies **wholly** inside that closure.
- No missing observation occurred while the market was open.

| Missing 1M (UTC) | NY closure | 3M | 5M | 15M | 1H | 4H (all invalid, all wholly closed) | Market reopens (UTC) |
|---|---|---|---|---|---|---|---|
| 2026-04-12 18:38 (Sun) | weekend | 18:36 | 18:35 | 18:30 | 18:00 | 04-12 16:00 | 04-12 22:00 (EDT) |
| 2026-06-20 22:15 (Sat) | weekend | 22:15 | 22:15 | 22:15 | 22:00 | 06-20 20:00 | 06-21 22:00 |
| 2026-07-11 20:52 (Sat) | weekend | 20:51 | 20:50 | 20:45 | 20:00 | 07-11 20:00 (shared) | 07-12 22:00 |
| 2026-07-11 21:51 (Sat) | weekend | 21:51 | 21:50 | 21:45 | 21:00 | 07-11 20:00 (shared) | 07-12 22:00 |

**Cause chain for every exclusion:** weekend-closure source omission → invalid bucket on each timeframe
(aggregation: a bucket exists only if all its 1M bars exist) → indicator windows that are never bridged.

There is **no open-market missing observation**. The one aggregation-boundary effect is that the 4H bucket holding
the Sunday reopen (20:00–24:00 UTC) is mixed open/closed but **valid** in every case.

### 1.2 Dependency spans per indicator (original definitions, no bridging)

ATR = Wilder 14 as of the previous bar, needing 15 contiguous valid bars. EMA5 (15M) needs 50 contiguous valid bars.
Swings are k = 2 (needing the bar ±2). FVG uses 3 bars. The sweep window is W = 3 (15M).

| Gap | Effect, with spans as UTC bar opens |
|---|---|
| 04-12 18:38 | **4H** ATR unavailable for bars 04-12 16:00 → 04-15 04:00 (usable from 04-15 08:00); open-market 4H bars inside that span: 14 (04-13 00:00 → 04-15 04:00). Open-market swing candidate that can't be confirmed: 4H 04-13 00:00. **1H** ATR unavailable until 04-13 10:00 (12 open-market bars, 04-12 22:00 → 04-13 09:00). **15M** ATR until 04-12 22:30 (2 open-market bars); EMA5 unavailable until 04-13 07:00. 3M / 5M ATR recover before the reopen. |
| 06-20 22:15 | 4H ATR unavailable until 06-23 12:00 (9 open-market bars, 06-22 00:00 → 06-23 08:00). 15M EMA5 recovers 06-21 10:45, 1H ATR 06-21 14:00, both before the reopen. |
| 07-11 20:52, 21:51 | 4H ATR unavailable until 07-14 12:00 (9 open-market bars, 07-13 00:00 → 07-14 08:00). 15M EMA5 recovers 07-12 10:15 and 1H ATR 07-12 13:00, before the reopen. |

All other swing and FVG candidates touching these buckets are anchored inside the closure. Under §1.11 they would be
`thin_market` and excluded anyway. Full spans are in `resolution.json` → `gaps`.

**History-dependent dependencies (not windowed):**
- The structure state machine on every timeframe walks *through* each invalid bucket. Under the current definitions
  its close is unknown, and the spec does not say whether state survives the gap or restarts.
- Liquidity-level taken status, POI touch/invalidation, and level ages (up to 120 4H bars) have the same issue.

**Neither Policy A nor Policy B can count this layer without Stage 3 facts.** So Policy A's 3.82% / 5.18% is **not a
true upper bound**.

### 1.3 Policies compared (diagnostic only — production remains Policy A)

| | **Policy A — strict contiguous windows (production)** | **Policy B — dependency-aware, original definitions** | **Proposal S — session calendar (not active)** |
|---|---|---|---|
| Rule | Unevaluable if the last N completed buckets of any timeframe contain an invalid one: 3M/5M/1H/4H N = 16 (ATR 15 + deciding bar), 15M N = 50 (EMA) | Only data the decision can read at `t`. Closed-window instants are WAIT `MARKET_CLOSED` and read nothing. A context can only start at or after L = max(t − 4 h, session start) (§1.11, §2.6). Reads: 1M [L, t); 3M/5M [L − 16 bars, t); 15M [L − 50 bars, t). 1H/4H are read only via facts. | Buckets wholly inside closed windows are not inputs to any series. Policy A's windows are applied to the remaining buckets. |
| **Development** (68,640 instants, 46,871 open-market) | **2,621 = 3.82%** (open-market 2,020 = 4.31%; 601 are closed-window instants) | **261 = 0.38%** (0.56% of open-market) + an uncountable fact/history layer | **0 = 0.00%** |
| **Validation** (25,920 instants, 17,529 open-market) | **1,342 = 5.18%** (open-market 820 = 4.68%; 522 closed) | **0 = 0.00%** + an uncountable fact/history layer | **0 = 0.00%** |
| Holdout (26,264) | 0 | 0 | 0 |
| Exact excluded runs (3M decision closes, UTC) | Dev: 04-12 18:39 → 04-15 11:57 (1,307); 06-20 22:18 → 06-23 15:57 (1,314). Val: 07-11 20:54 → 07-14 15:57 (1,342). | Dev: 04-12 22:00 → 04-13 11:00 (261). Val: none. | none |
| Reasons (counts overlap) | Dev: 4H window 2,560 · 1H 640 · 15M EMA 500 · 5M 53 · 3M 32. Val: 4H 1,280 · 1H 340 · 15M 270 · 5M 46 · 3M 32. | Dev: 15M EMA5 warm-up of the stage-3 bar reaching the 04-12 18:30 bucket (261). The June and July gaps are more than 12.5 h (the 50-bar 15M reach) before their reopens, so no decision reads them. | — |
| Fact/history layer | Ignored | **Unevaluable until Stage 3.** Undeterminable HTF facts: 4H facts formed in the 14 + 9 + 9 open-market 4H bars listed in §1.2, the 4H swing candidate 04-13 00:00, and 1H facts in 12 bars after 04-12. Path state across the four buckets is unspecified. | **None.** The invalid buckets are wholly closed, so they never enter any series. |
| Applicable rate vs 2% | **FAIL** | Below 2% for what can be counted, but **not evaluable as a whole** | Below 2% |

Every excluded instant is listed in `resolution.json` → `policies.<period>.<A|B|S>.instants_utc`, with merged runs and
the invalid buckets behind each run.

### 1.4 What Proposal S would change (for the owner's decision — not activated)

S is not a threshold change. It changes **definitions**, so it would be `lq-0.2`, with a full re-run.

- ATR, EMA5, swings and structure state run over open-market buckets only. Monday's first EMA, for example, follows
  Friday's close.
- Weekend bars carry a median 1M range of 0.01 after DST (§3.2), so they stop influencing indicators.
- 1M bars inside closed windows are not inputs to takes or touches. A level traded through at the weekend is "taken"
  at the first open-market minute that is still beyond it. This needs explicit spec text.
- Mixed buckets (the Sunday-reopen 4H, the 1H/15M around the daily break) stay ordinary inputs. A hole in their
  closed part would still propagate; none occurred.
- **Open-market holes are still handled strictly** (Policy A windows). S relaxes nothing for open-market data.
- It is consistent with §1.11, which already excludes closed-window facts and decisions. It extends that exclusion to
  indicator inputs.

Policy B is the alternative that keeps definitions unchanged. Its fact and history layer would then need written
gap semantics (does state restart after an invalid bar, or carry over?) and Stage 3 measurement before the gate could
be judged.

---

## 2 · January discrepancy scope

### 2.1 Reconciling the counts

| Number | What it is |
|---|---|
| **27** | Cached native 15M vs 1M-aggregate OHLC mismatches (DQ-3): 26 open-signature + 1 native outage (2026-03-27 02:15) |
| **8** | Material among those 27: 7 open-signature + 1 outage (explained) |
| **26** | "Unexplained January" = the 26 open-signature cached-15M mismatches (2026-01-10 01:15 → 2026-01-18 10:45) |
| **115** | Fresh native mismatches (DQ-4): 5M 78 · 15M 27 · 1H 7 · 4H 3, including one outage row per timeframe |
| **111** | Open-signature among the 115 (5M 77 · 15M 26 · 1H 6 · 4H 2). The fresh 15M set is identical to the cached 26. |
| **33** | Material open-signature among the 111 (5M 23 · 15M 7 · 1H 2 · 4H 1) |
| **40** | Unexplained material rows in total: 7 cached-15M + 33 fresh, overlapping |
| 80 / 77 / **23** | Distinct bucket-start minutes: all fresh mismatches / open-signature only / unexplained material only (the same minute shows up as a 5M, 15M, 1H and 4H start) |

**Where they fall:**
- Open-signature bucket starts span 2026-01-09 22:50 → 2026-01-19 22:35 UTC.
- By NY session: 74 weekend, 2 daily break, 1 open market (2026-01-15 21:40, 0.10, not material).
- **All 23 distinct material starts are inside the weekend closures** of 01-09/11 and 01-16/18. The list is in
  `resolution.json` → `january.unexplained_material_rows`.
- No evidence fixes which open is correct. None was inferred.

### 2.2 Exclusion intervals (±24 h around each unexplained material bucket, every timeframe)

| Interval (UTC) | Warm-up | Development | Validation | Holdout |
|---|---|---|---|---|
| 2026-01-09 01:35 → 2026-01-12 20:30 | ✓ | — | — | — |
| 2026-01-16 02:10 → 2026-01-19 11:40 | ✓ | — | — | — |
| **Hours inside the period** | **172.4** | **0** | **0** | **0** |

### 2.3 Leakage check (development starts 2026-01-31 18:30 UTC)

| Channel | Last affected instant | Reaches development? |
|---|---|---|
| 4H ATR (16 bars after the last excluded bucket) | 2026-01-22 07:40 | No |
| 1H ATR (16 bars) | 2026-01-20 04:40 | No |
| 15M EMA5 (50 bars) | 2026-01-20 00:25 | No |
| Policy B 15M reach (4 h + 50 bars) | 2026-01-20 04:25 | No |
| 1H level age (120 bars) | 2026-01-24 11:40 | No |
| **4H level / POI age (120 bars)** | **2026-02-08 11:40** | **Yes: possible** |
| Structure state (path-dependent) | unbounded until re-established | **Possible** |

- **Fixed windows cannot leak** into development, through indicator warm-up, swing confirmation or aggregation.
- **History-dependent facts can.** A 4H level or POI that formed before or during the excluded spans, with an
  unknowable taken/touched status, could still be active in the first week of development. So could a 4H state
  derived through the excluded spans.

**Leak-proof option: cut history at 2026-01-19 12:00 UTC.** That is the first 4H boundary after the last excluded
minute. Nothing before it is used: no state, no levels, no POIs. This is the coach's own convention of not using
history before a gap.
- Warm-up becomes 294.5 h ≈ **73 4H bars**.
- Whether 73 bars initialise the 4H state before development opens can only be measured in Stage 3. If they don't,
  those development decisions are `HTF_UNKNOWN` and count against DQ-7.
- The earlier figure of "20 January" is superseded by this exact boundary.

---

## 3 · Timezone dependency (`tzdata`)

### 3.1 Installation (permission granted for `bots\.venv` only)

| | Value |
|---|---|
| Interpreter | `E:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe`, CPython 3.14.7 (base `C:\Users\Sunanda\AppData\Local\Programs\Python\Python314`, untouched) |
| pip | 26.2.1 (the venv's own) |
| Before | 27 packages, no `tzdata`; `zoneinfo.ZoneInfo("America/New_York")` → `ZoneInfoNotFoundError` — `storage/bot-sentinel/env/venv_before_tzdata.txt` |
| Installed | **`tzdata==2026.5`** (only change; `pip freeze` diff = one added line) — `storage/bot-sentinel/env/venv_after_tzdata.txt` |
| Pinned | `bots/tradegenome_sentinel/requirements.txt` |

**Reproducibility:**
- Session and trading-day results depend on the IANA rules shipped in `tzdata`. 2026.5 is pinned, and its version is
  recorded in every `resolution.json` (`environment.tzdata`).
- A different version could change results only if US DST law changed for the covered dates.
- Another machine must install the pinned file before running anything that uses sessions.

### 3.2 Verification (`tests/test_sentinel_sessions.py`, 24 tests)

- **Spring forward:** 2026-03-08 06:59 UTC = 01:59 EST, then 07:00 UTC = 03:00 EDT.
- **Fall back:** 2026-11-01 05:59 UTC = 01:59 EDT, then 06:00 UTC = 01:00 EST.
- **Session boundaries,** checked to the minute on both sides of each:
  - Friday close: 22:00 UTC (EST) / 21:00 UTC (EDT).
  - Sunday reopen: 23:00 / 22:00 UTC, including the DST Sunday 03-08 (reopens 22:00 UTC) and the fall-back Sunday
    11-01 (23:00 UTC).
  - Daily break: 22–23 / 21–22 UTC.
  - Saturday.
- **Whole-bucket classification, trading-day mapping, session start.**

**Session statistics on the 1M data, exact NY windows:**

| Regime | Open market | Weekend | Daily break |
|---|---|---|---|
| EST (to 03-08) | 55,904 bars · median range 2.46 · median volume 74.6 | 25,500 · 0.36 · 10.7 (7.55% flat) | 1,920 · 0.87 · 13.1 |
| EDT | 213,900 · 1.62 · 157.2 | 89,980 · **0.01** · 8.9 | 7,440 · 0.21 · 19.2 |

This confirms the §1.11 windows (DQ-8 evidence).

---

## 4 · Gate re-run (thresholds and definitions unchanged)

Dataset `fc03190649f0`. The 1M cache sha256 is `58fa3a12…dad59670` and the 15M cache sha256 is `3ed70e26…d5ba9b`,
both unchanged. The native reference files are as in the Stage 2 report.

| DQ | Status | Detail |
|---|---|---|
| DQ-1 Identity | **Passed** | — |
| DQ-2 1M integrity / volume | **Passed** | 4 weekend omissions, unfilled; volume on 394,644 / 394,644 bars |
| DQ-3 27 15M mismatches | **Failed (brief rule) → requires a policy decision** | 7 unexplained material, all weekend, January. Windowed contamination of development/validation is excluded (§2.3); history-dependent contamination is possible unless history is cut at 2026-01-19 12:00 UTC. |
| DQ-4 Native parity | **Failed (brief rule) → requires a policy decision** | Same root as DQ-3 (33 material, 23 distinct weekend minutes); 3M has no native reference (HTTP 400) |
| DQ-5 Alignment / completeness | **Passed** | — |
| DQ-6 Volume parity | **Passed (reported)** | Not used by `lq-0.1` |
| DQ-7 Exclusion ≤ 2% | **Failed** under production Policy A (3.82% / 5.18%). **Unevaluable** under Policy B (windowed 0.38% / 0.00%, fact/history layer not countable before Stage 3). **0.00% / 0.00% under Proposal S** (not active, needs a decision). | §1.3 |
| DQ-8 Closed-window profile | **Requires a policy decision** (owner confirmation); evidence supports §1.11 exactly | §3.2 |
| DQ-9 Never fabricate | **Passed** | Coach cache sha256 identical before and after; nothing filled, skipped or substituted |

**Gate: BLOCKED.**

---

## 5 · Decisions needed (proposed; none activated)

1. **DQ-7 policy.** Two options:
   - **Proposal S (recommended):** the session calendar, as `lq-0.2`. It brings development and validation to 0% for
     these gaps at every layer, keeps open-market holes strict, and matches §1.11.
   - **Policy B:** keeps `lq-0.1` definitions, but also needs written gap semantics for history-dependent state and a
     Stage 3 measurement before the gate can be judged.
   - Policy A stays failing as it is.
2. **January.** Cut history at **2026-01-19 12:00 UTC**, which makes leakage impossible by construction. The
   alternative is accepting the ±24 h exclusion and its possible 4H-level leak into development up to 2026-02-08.
   Under S, the material discrepancies sit in closed buckets that S never reads anyway. The history cut is still
   recommended, because whether the 1M data is right in that period is unproven.
3. **DQ-8.** Confirm the §1.11 windows (evidence in §3.2).

After the decisions, the gate is re-run with the chosen version. Stage 3 does not start without explicit approval.

---

## 6 · Files, tests, reproduction

**Changed or added this stage:**

| Path | Change |
|---|---|
| `bots/tradegenome_sentinel/data/sessions.py` | **new**: NY session calendar (closed windows, whole-bucket classification, session start, trading day) |
| `bots/tradegenome_sentinel/data/propagation.py` | **new**: Policies A, B and proposal S, per-gap dependency spans (diagnostic only) |
| `bots/tradegenome_sentinel/data/resolution.py` | **new**: the Stage 2.1 report (re-runs the unchanged gate) |
| `bots/tradegenome_sentinel/data/__main__.py` | `resolve` command added |
| `bots/tradegenome_sentinel/requirements.txt` | **new**: `tzdata==2026.5` |
| `bots/tradegenome_sentinel/tests/test_sentinel_sessions.py` | **new**: 24 tests, DST and session boundaries |
| `bots/tradegenome_sentinel/tests/test_sentinel_propagation.py` | **new**: 8 tests for the policies, spans and session buckets |
| `storage/bot-sentinel/env/venv_{before,after}_tzdata.txt` | **new**: environment record |
| `storage/bot-sentinel/reports/stage2_1_20261013_073009/resolution.json` | **new**: machine report |
| `bots\.venv` | `tzdata 2026.5` installed (not tracked) |

**Unchanged:**
- `01_DEFINITIONS.md`, `02_STAGE2_DATA_QUALITY_REPORT.md`, `gate.py`.
- Every coach file and the coach cache. Coach files in the working tree show modifications that predate and are
  unrelated to this task.
- All source and native data.

**Tests:** `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider` → **82 passed**
(50 Stage 2 + 24 sessions + 8 propagation). The coach suite was not run (no coach file touched).

**Reproduce** (about 3.5 min):

```
bots\.venv\Scripts\python.exe -I -c "import sys; sys.path.insert(0, r'E:/laragon/www/tradegenome'); from bots.tradegenome_sentinel.data.__main__ import main; main(['resolve'])"
```

---

## 7 · Remaining uncertainties

- **Which January open is correct** (1M vs native) is unknown, and no independent source was found or called.
- **Policy B's fact and history layer** cannot be quantified before Stage 3 detectors exist.
- **Warm-up sufficiency** after a 2026-01-19 12:00 cut (73 4H bars) is unknown until Stage 3.
- **1M volume** is below native in about 0.1% of buckets (unused by `lq-0.1`).
- **The weekend market** on CoinDCX is thin but not empty. Proposal S treats it as closed by rule, not by evidence of
  zero trading.
