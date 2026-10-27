# 39 · struct-0.2 — Transition boundaries for CHoCH (PROPOSAL, not built)

Status: **specification for owner review, 2026-10-26.** Owner direction recorded: Option A for CH state transitions
(O-1), plus a separate ATR-qualified internal-structure marker (O-5). Nothing in production, tests, version defaults,
frozen artifacts or downstream modules has changed. struct-0.1 (`state/structure_events.py`, `01_DEFINITIONS.md`
§1.3, `24_…` §C) stays the served rule until implementation, regression tests and acceptance are complete.

## 1 · Problem (audited on struct-0.1)

struct-0.1 has two properties that, together, emit repeated CH markers inside a consolidation:

1. **The reference is always the most recently confirmed k = 2 swing** (`state/structure.py:89-96`). Any newer swing
   replaces it, including a minor swing inside a range.
2. **Any up break in TRANSITION_DOWN is a "failed CHoCH" and restores BULLISH** (§1.3 table; mirror for TRANSITION_UP).
   A close above a minor lower high inside the range is enough. The high the CHoCH leg came from is never consulted.

The result is a CH → BOS (failed_choch) → CH → … cycle while price only moves sideways. A synthetic
rally → decline → range series on the production detector:

| Close | struct-0.1 | Reference broken | Comment |
|---|---|---|---|
| 08:25 | CHoCH↓ | 131.9 (last higher low of the rally) | genuine |
| 08:34 | BOS↑ failed_choch → BULLISH | 138.1 (minor range high) | top of the rally (150.1) was never taken |
| 08:37 | **CHoCH↓** | 130.9 (minor range low) | range floor 127.9 never closed below |

Measured on real XAU-USDT data (gated cache 2026-01-09 → 2026-10-10 plus the live 1M recordings 10-13 → 10-26; the
same `observer_mtf.all_series` + `classify` path the viewer uses), the number of CHoCH events that immediately follow a
`failed_choch` BOS is 2,181 of 9,200 on 1M, 724 of 2,984 on 3M, 430 of 1,768 on 5M and 125 of 579 on 15M (≈ 22–24 %).

This is a gap in the **definition**, not an implementation defect: production equals an independent re-implementation of
§1.3 (`test_production_matches_an_independent_reading_of_the_definitions`).

## 2 · struct-0.2 rule (Option A)

Everything not listed here is struct-0.1 unchanged: swings (§1.1, k = 2, confirmed at pivot + 2), strict close
breaks, wick `attempt`, `close_at_level`, `break_failed` (N = 3), reset on an invalid entry, the state-set handling
after the history start or a reset, timestamps.

### 2.1 What establishes a CHoCH (unchanged)
A CHoCH↓ is a completed bar that closes **strictly below** the current low reference while the known state is the
single state BULLISH. The low reference is the most recently confirmed swing low of the run, exactly as in struct-0.1.
Mirror: CHoCH↑ = close strictly above the high reference while the state is BEARISH. Only a single known state
creates transition boundaries. A singleton TRANSITION_* can only follow a singleton trend state (proof: `DOWN_BREAK`
maps only BULLISH to TRANSITION_DOWN), so every singleton transition has an observed CHoCH in the current run.

### 2.2 The transition boundaries (new)
At the CHoCH↓ close the state becomes TRANSITION_DOWN and two boundaries are defined:

- **Ceiling `C` (origin):** the highest high of the completed bars from the bar of the last up break in the run
  (inclusive) through the CHoCH bar (inclusive). This is the top that the CHoCH leg fell from. Every bar involved has
  closed at the CHoCH close, so `C` is known at that instant. `C` is **fixed**: it never moves for the life of the
  transition. Recorded with the open time of the bar that made it.
- **Floor `F` (confirming level):** the price of the **first swing low confirmed at or after the CHoCH close**, any pivot
  inside the run. Usually the CHoCH leg's own low. Until it exists, no confirming break is possible on that side, the
  same as struct-0.1 where the low reference is cleared after the break. Once set, `F` is **fixed**.

Mirror at CHoCH↑ (TRANSITION_UP): floor `F` = lowest low from the bar of the last down break through the CHoCH bar
(the origin, fixed). Ceiling `C` = the first swing high confirmed at or after the CHoCH close (the confirming level, fixed).

Why the origin is a closed-bar extreme rather than a confirmed swing: at the CHoCH close the top is often not yet a
confirmed swing, because its two right-hand bars are still forming. `01_DEFINITIONS.md` §1.1 forbids a *developing*
extreme as a reference. `C` is not developing: it is fixed from closed bars at the CHoCH close and never updated. The
§1.1 wording must be amended to say so if this is approved.

### 2.3 Genuine failed CHoCH
In TRANSITION_DOWN, a close **strictly above `C`** = BOS↑ `failed_choch` → BULLISH. Mirror: in TRANSITION_UP, a close
strictly below the origin floor = BOS↓ `failed_choch` → BEARISH. A wick beyond the boundary with the close back inside
is an `attempt` on that boundary. A close exactly at it is `close_at_level`. Neither changes state.

### 2.4 Genuine continuation (MSS)
In TRANSITION_DOWN, a close **strictly below `F`** = MSS↓ `transition_confirmed` → BEARISH. Mirror: in TRANSITION_UP, a
close strictly above the confirming ceiling = MSS↑ → BULLISH.

### 2.5 Minor internal swings
While the state is a singleton TRANSITION_*, swings keep confirming and keep being tracked as **internal references**,
using the same "most recent confirmed swing" rule as struct-0.1. A close strictly beyond an internal reference that does
**not** also cross a boundary is a new event `internal` with a direction:

- no state change; the internal reference is consumed (no duplicate);
- not a BOS / CHoCH / MSS; not in `ExecSel.BREAKS`; no `break_failed` watch;
- it is not a reference for anything downstream (modules, zones);
- it carries a significance attribute (§2.9), which is display metadata only. No state, boundary, reference or other
  event reads it. This is what prevents an internal break from changing the CH/BOS state, silently or otherwise.

Wick and exact-level behaviour on internal references is unchanged from struct-0.1: a wick beyond with the close back
inside is an `attempt`; a close exactly at the level is `close_at_level`. Neither consumes the reference.

If one close crosses both a boundary and an internal reference, only the boundary event is emitted, and both references are consumed.
A close beyond the internal high and the internal low at once is `internal` with no direction. Unlike struct-0.1's
AMBIGUOUS, it does **not** reset the state. A boundary can never be crossed on both sides by one close, since `F < C`.

### 2.6 Return to BULLISH / BEARISH
Only by a boundary close (§2.3 or §2.4), or by a reset, which clears state, references and boundaries. A transition may
therefore last a long time inside a range. That is the intended reading: "changing, unresolved", which is what
struct-0.1's TRANSITION_* text already claims (`viewer/static/mtf.js:119-120`, to be reworded to name the boundary).

### 2.7 Trend states (unchanged, known limit)
In BULLISH / BEARISH the struct-0.1 rule stays: the CHoCH reference is the latest confirmed swing, which can be a minor
one. So a range that begins **while a trend state is still active** can produce **one** CH, at its first minor break,
and then stays in transition. Repeated CH inside the same range is no longer possible. Replacing the trend-state reference with a
"protected" swing (Option B) is out of scope for this proposal.

### 2.8 Timestamps, confirmation, markers, causality
- `formed_at` = break bar open, `confirmed_at` = its close (struct-0.1). The `ref_price` / `ref_opened_at` of a
  boundary event are the boundary's price and the open time of the bar or pivot that set it.
- `C` uses only bars closed at the CHoCH close; `F` uses only swings whose `confirmed_at` ≤ the bar being processed,
  applied from the next bar (struct-0.1 ordering: test the bar, then apply swings confirmed at its close).
- The viewer keeps `barAt(at - 1)`: the marker sits on the bar whose close is `confirmed_at`, i.e. the break bar.
- Deterministic and idempotent: event identity `(tf, label, ref_opened_at, confirmed_at)` (§C.7).
  `state/resumable.py` must implement the same walk and stay equal to the full recomputation at every step.

### 2.9 Significance of an internal break (ATR-qualified)

| Item | Rule |
|---|---|
| ATR | Wilder ATR, length 14, of the **same timeframe** as the break: the existing `ATR(tf)` of `01_DEFINITIONS.md` §0 (`state/indicators.py::atr_as_of`). No new indicator. |
| Sampling | ATR **as of the break bar's open**, i.e. through the previous completed bar, which is the §0 convention. The break bar never inflates its own threshold. |
| Leg | Up break of internal high `H`: `leg = close(break bar) − lowest low of the bars from H's pivot bar through the break bar` (both inclusive). Down: `highest high over the same span − close`. The leg is the move that made the break, measured to the **close** because breaks are close-based (a wick-extended close does not count). |
| When | Evaluated **once**, at the break bar's close, over completed bars only. It is never re-evaluated as the leg extends later, so it cannot repaint. |
| Threshold | `significant = leg ≥ m × ATR`, with **m = 2.75** (D). Sensitivity S: 2.5 / 3.0. Rationale in §4b. |
| Warm-up / gaps | ATR unknown (fewer than 15 contiguous valid bars, `ATR_WARMUP`) → `significance = unevaluable`. It is never treated as significant and is shown as unevaluable in the evidence list. A leg cannot span a reset: references, pivots and ATR all restart after an invalid entry, so no leg, ATR or reference crosses a data gap. |
| Values recorded | `leg`, `atr`, `m`, `significance ∈ {significant, minor, unevaluable}` on the event, so every flag can be audited and recomputed. |

Scope: only `internal` events carry significance. BOS / CHoCH / MSS are unchanged and are never filtered by size.
That keeps significance a presentation layer and leaves the struct-0.1 rule that a minimum break distance is 0.00 (P12) intact.

### 2.10 Labels and viewer presentation

| Event | Label (data) | Chart marker | Colour / shape | In `ExecSel.BREAKS` |
|---|---|---|---|---|
| CHoCH | `CHoCH` | `CH` | amber arrow (unchanged) | yes |
| BOS | `BOS` (+ qualifier) | `BOS` | green ↑ / red ↓ arrow (unchanged) | yes |
| MSS | `MSS` | `MSS` | magenta arrow (unchanged) | yes |
| Internal, significant | `internal`, `significance=significant` | `i` | small slate-blue **square**, below the bar ↑ / above ↓; never an arrow, never amber, green, red or magenta | **no** |
| Internal, minor / unevaluable | `internal` | none on the chart | evidence list only, muted | no |
| Failed break | `break_failed` | `✕` (unchanged) | grey circle | no |

The legend gets one line: "i: internal break inside a transition range, leg ≥ 2.75 × ATR; it does not change the
structure state." The evidence list shows `internal ↑ @ ref · leg 21.56 = 5.85 × ATR`. The marker text `i` must
never be used for any other event, and `CH` / `BOS` must never be drawn for an internal event (tested, §5).

## 3 · Worked examples (prototype outputs, synthetic `zig` series, 3 bars per leg, wicks 0.1)

Produced by a scratch prototype of §2 (not production code), next to the production struct-0.1 output.

**A · bullish → bearish, with consolidation** — pivots 100 112 106 124 118 140 132 150 128 138 131 139 129 137 132 135 126 130

| Close | struct-0.1 | struct-0.2 |
|---|---|---|
| 08:21 | BOS↑ 140.1 | BOS↑ 140.1 |
| 08:25 | CHoCH↓ 131.9 → T_DOWN | CHoCH↓ 131.9 → T_DOWN, `C` = 150.1, `F` = 127.9 (confirmed 08:28) |
| 08:34 | BOS↑ failed_choch 138.1 → BULLISH | `internal`↑ 138.1 |
| 08:37 | **CHoCH↓ 130.9** | `internal`↓ 130.9 |
| 08:49 | — | MSS↓ 127.9 → BEARISH (the range floor) |

**B · bearish → bullish, with consolidation** — pivots 200 188 194 176 182 160 168 150 172 162 169 161 171 163 168 174 170

| Close | struct-0.1 | struct-0.2 |
|---|---|---|
| 08:25 | CHoCH↑ 168.1 | CHoCH↑ 168.1, origin floor 149.9, `C` = 172.1 |
| 08:34 | BOS↓ failed_choch 161.9 | `internal`↓ 161.9 |
| 08:37 | **CHoCH↑ 169.1** | `internal`↑ 169.1 |
| 08:45 / 08:46 | MSS↑ 171.1 (08:45) | `internal`↑ 171.1 (08:45), **MSS↑ 172.1** (08:46) |

**C · genuine failed CHoCH** — pivots 100 112 106 124 118 140 132 150 128 138 131 153 147

| Close | struct-0.1 | struct-0.2 |
|---|---|---|
| 08:25 | CHoCH↓ 131.9 | CHoCH↓ 131.9, `C` = 150.1 |
| 08:32 | BOS↑ failed_choch 138.1 → BULLISH | `internal`↑ 138.1 |
| 08:34 | — | **BOS↑ failed_choch 150.1** → BULLISH |

**Worked example of `24_…` §C.6:** labels, directions and qualifiers are identical. Only the 08:37 failed-CHoCH
reference moves, from 102.9 (minor) to 99.9 (the origin floor).

Trade-off: boundary events can come later than struct-0.1's minor-swing events (B: MSS one bar later; C:
failed_choch two bars later). That is the cost of not reacting to minor swings.

**D · real case: XAU-USDT 3M, 2026-10-26 (owner screenshot `ref.png`, both questioned CH markers)**. Times are IST
bar open–close, from the live 1M recordings.

| Close | struct-0.1 | Reference | prototype 0.2 |
|---|---|---|---|
| 18:30 | CHoCH↓ | 4026.07 | CHoCH↓; origin `C` = 4034.01 (18:03 high), `F` = 3997.5 (19:27 low, confirmed 19:36) |
| 19:51 | BOS↑ failed_choch → BULLISH | 4018.75 (minor lower high) | `internal`↑ |
| 20:09 / 20:30 | BOS↑ / BOS↑ (+ ✕ 20:33) | 4024.47 / 4031.88 | `internal`↑ ×2 (20:27 bar's wick to 4036 closes 4032.27, inside `C`) |
| **20:57** | **CHoCH↓** (screenshot marker 1) | 4029.31 (minor low, pivot 20:45, confirmed 20:54) | `internal`↓ |
| 21:33 | BOS↑ failed_choch → BULLISH (+ ✕ 21:36) | 4027.69 (minor high in the range) | `internal`↑ |
| **22:06** | **CHoCH↓** (screenshot marker 2; ✕ at 22:09) | 4026.63 (minor low, pivot 21:51, confirmed 22:00) | `internal`↓ |

Under Option A the whole 3997.5 → 4036 rally is printed as `internal`, because no 3M bar closed above the 18:03 origin
4034.01: the 20:27 bar only wicked through it. That is consistent with the rule (a range 3997.5–4034.01 with a failed
sweep of its top), but it removes every BOS from a 38-point impulse. See O-5.

**D2 · the same case with §2.9 significance** (m = 2.75, fixed before this case was evaluated; leg and ATR(3M) as
defined in §2.9; the original reconstruction is unchanged, the same cut at 22:15 IST)

| Bar (IST) | struct-0.1 | struct-0.2 | Ref | Close | Leg | ATR(3M) | Leg/ATR | Chart under 0.2 |
|---|---|---|---|---|---|---|---|---|
| 18:27–18:30 | CHoCH↓ | CHoCH↓ → T_DOWN (`C` 4034.01, `F` 3997.5) | 4026.07 | 4023.86 | 6.39 | 2.15 | 2.98 | **CH** |
| 19:48–19:51 | BOS↑ failed_choch | internal↑ | 4018.75 | 4019.06 | 21.56 | 3.69 | **5.85** | **i** (significant) |
| 20:06–20:09 | BOS↑ | internal↑ | 4024.47 | 4026.39 | 10.25 | 3.81 | 2.69 | none (minor; significant at S = 2.5) |
| 20:27–20:30 | BOS↑ | internal↑; the bar's 4036 wick vs `C` 4034.01 with close 4032.27 = attempt on the boundary | 4031.88 | 4032.27 | 7.24 | 3.84 | 1.89 | none |
| 20:54–20:57 | **CHoCH↓** (marker 1) | internal↓ | 4029.31 | 4029.00 | 3.90 | 3.51 | 1.11 | none |
| 21:18–21:21 | attempt↓ 4024.51 (low 4023.82, close 4024.61) | attempt↓ (unchanged) | 4024.51 | 4024.61 | — | — | — | none |
| 21:30–21:33 | BOS↑ failed_choch | internal↑ | 4027.69 | 4028.28 | 4.46 | 2.89 | 1.54 | none |
| 22:03–22:06 | **CHoCH↓** (marker 2) | internal↓ | 4026.63 | 4026.08 | 2.90 | 2.25 | 1.29 | none |

Reading, level by level:
- **Both questioned CH markers** become minor `internal` breaks (1.11 and 1.29 × ATR). No CH or BOS remains between them.
- **The 3997.5 → 4036 rally** keeps one visible mark, the significant internal break at 19:51 (5.85 × ATR). The two later
  rally breaks are smaller than the rule requires. The state stays TRANSITION_DOWN because price never closed above the origin.
- **4034.01** (the outer-range high, the origin `C`): only wicked through (4036 high, 4032.27 close), so it is an
  attempt, not a failed CHoCH. This matches the viewer's existing "Sweep failed" label at that bar.
- **4024.51 / 4023.82** (range floor, internal references): wick-tested at 21:18 and never closed below. The lowest
  later close was 4024.77. They are internal levels, not the transition floor; the transition floor `F` is 3997.5.

## 4 · Measured effect on XAU-USDT (prototype, same data as §1)

| TF | struct-0.1 BOS / CHoCH / MSS | prototype 0.2 BOS / CHoCH / MSS / internal | CHoCH change | MSS change |
|---|---|---|---|---|
| 1M | 13,743 / 9,200 / 4,772 | 9,847 / 7,071 / 4,578 / 8,178 | −23 % | −4 % |
| 3M | 4,443 / 2,984 / 1,482 | 3,076 / 2,202 / 1,373 / 2,929 | −26 % | −7 % |
| 5M | 2,672 / 1,768 / 862 | 1,790 / 1,298 / 832 / 1,776 | −27 % | −3 % |
| 15M | 881 / 579 / 301 | 603 / 430 / 288 / 556 | −26 % | −4 % |

The removed CHoCH count is close to the count of struct-0.1 CHoCH that directly followed a `failed_choch` BOS, i.e.
the range-cycle events. Continuation (MSS) is almost untouched. Data note: the MySQL archive minutes between the cache
end (10-10) and the first live file (10-13) were not loaded, so a reset falls there. Proportions, not served counts.

## 4b · ATR threshold evidence (prototype, same data)

Leg / ATR (§2.9 definitions) for every prototype struct-0.2 break, by event type:

| TF | trend BOS p50 / **p75** / p90 | CHoCH p50 / p75 | MSS p50 / p75 | internal p50 / p75 / p90 |
|---|---|---|---|---|
| 1M | 2.26 / **2.91** / 3.67 | 2.45 / 3.30 | 2.74 / 3.88 | 2.20 / 2.83 / 3.57 |
| 3M | 2.16 / **2.80** / 3.44 | 2.27 / 3.10 | 2.62 / 3.79 | 2.09 / 2.71 / 3.38 |
| 5M | 2.16 / **2.75** / 3.47 | 2.29 / 3.09 | 2.68 / 3.90 | 2.06 / 2.63 / 3.26 |
| 15M | 2.10 / **2.75** / 3.61 | 2.20 / 3.12 | 2.77 / 3.86 | 2.00 / 2.56 / 3.14 |

Findings:
1. **Internal legs and genuine trend-BOS legs have nearly the same distribution.** Size alone does not separate them;
   their location does (inside vs outside the transition range). That is why significance must stay presentation and
   never become a state input: a size rule could not tell a range swing from a trend leg.
2. **The rule for m, fixed before the real case was evaluated:** an internal break is shown only when its leg is at
   least as large as the **top quarter of genuine trend-continuation BOS legs** on the same timeframe. That p75 is
   stable at 2.75–2.91 across 1M–15M. Take the lowest value (2.75) so one constant applies to every timeframe. It is a
   frozen constant of struct-0.2, not a trailing quantile: an adaptive quantile would need history the system would
   then have to version, and a constant is trivially causal.
3. The median (≈ 2.2) was rejected: it would show about half of all internal breaks and reproduce the clutter that
   struct-0.2 removes.

Share of internal breaks shown:

| TF | m = 2.5 | **m = 2.75** | m = 3.0 |
|---|---|---|---|
| 1M | 37 % (12.6 / day) | **27 % (9.3 / day)** | 20 % (7.0 / day) |
| 3M | 33 % (4.0 / day) | **24 % (2.9 / day)** | 17 % (2.1 / day) |
| 5M | 30 % (2.2 / day) | **21 % (1.6 / day)** | 15 % (1.1 / day) |
| 15M | 28 % (0.7 / day) | **19 % (0.5 / day)** | 13 % (0.3 / day) |

Days = distinct UTC dates with any event. No ATR warm-up case occurred among internal breaks on this history; the
`unevaluable` path is covered by tests (§5), not by data.

## 5 · Regression matrix (to add when the build is approved)

struct-0.1 tests stay as they are; every struct-0.2 test is new and uses `classify_v2`. "Synthetic" = `zig` series in
`test_sentinel_structure_spec.py` style; "real" = a pinned slice of the gated XAU data.

| # | Case | Expectation | Today |
|---|---|---|---|
| R1 | Valid CH after a trend impulse (example A 08:25; `24_…` §C.6 08:19; real 18:30) | CHoCH at the same close and reference in 0.1 and 0.2 | 0.1 covered |
| R2 | Minor internal breaks inside a range (A, B; real 20:57 and 22:06) | 0.2: `internal`, no CHoCH / BOS; state unchanged | missing |
| R3 | Minor swing break with the floor / ceiling intact (A 08:37; real 21:30) | `internal`; state stays TRANSITION_* | missing |
| R4 | Genuine boundary breaks: MSS (A 08:49, B 08:46) and failed CHoCH (C 08:34) | correct label, qualifier; `ref_price` = boundary; `ref_opened_at` = its bar / pivot | missing |
| R5 | Bullish ↔ bearish symmetry | each synthetic case mirrored (price → `K − price`) gives mirrored labels, directions, boundaries, leg / ATR | missing |
| R6 | Internal significance | leg exactly `2.75 × ATR` → significant; one tick below → minor (Decimal, no float); real 19:51 significant (5.85), 20:09 minor (2.69) | missing |
| R7 | Significance can never change state | the same series with m = 0 and m = ∞ gives identical labels, states, boundaries and refs; only `significance` differs | missing |
| R8 | ATR warm-up and missing data | internal break within the first 14 bars of a run → `unevaluable`, not shown; invalid entry inside a leg → reset, no leg / ATR across it | missing |
| R9 | Wick vs close on boundaries and internal refs | wick beyond → `attempt`; close exactly at → `close_at_level`; strictly beyond → break (real 20:27 wick through `C` = attempt) | 0.1 refs only |
| R10 | Delayed swing confirmation | `F` / `C` (confirming side) and internal refs apply from the bar after `confirmed_at`, incl. a pivot confirmed at the CHoCH close itself; the origin uses only bars closed at the CHoCH close | missing |
| R11 | No look-ahead | `classify_v2` on data truncated after every bar equals the full run up to the cut, events and significance included | 0.1 covered |
| R12 | Replay / live parity | `state/resumable.py` v2 equals full recomputation at every step on irregular and real data, incl. late gap fill and a revised bar | 0.1 covered |
| R13 | Deduplication | one event per boundary break; one close crossing internal + boundary emits only the boundary event; internal ref consumed once; identity `(tf, label, ref_opened_at, confirmed_at)` stable across rebuilds | partly |
| R14 | Reset inside a transition | boundaries cleared; next break uses the set rules (`initial`) | partly |
| R15 | Marker placement | `execMarkers` puts every event, internal included, on the bar whose close is `confirmed_at` (Node test, as `test_sentinel_viewer_p6review.py:312`) | missing |
| R16 | Labels cannot be confused | `internal` ∉ `BREAKS`; markerText gives `i` only for a significant internal, never `CH` / `BOS`; minor internal → no marker; legend covers `i` | missing |
| R17 | Downstream isolation | with 0.2 served next to 0.1: regime-0.3 rows, `structure()` timeline, module references, zone-0.1 rows, Stage A chain results and the 0.1 artifact / MySQL rows are byte-identical to before | missing |
| R18 | Real case D2 pinned | the 3M 2026-10-26 slice gives exactly the D2 sequence (labels, refs, leg, ATR, significance) | missing |

## 6 · Downstream consumers and compatibility risk

| Consumer | Reads | Risk if 0.2 replaced 0.1 | Under the plan (§7) |
|---|---|---|---|
| `facts/regime.py` (regime-0.2 / 0.3) | `structure()` states (TRANSITION_* → `transition_*`) | Transition rows last longer; regime labels and every regime-gated result move | untouched (0.1) |
| MSS (`structure_events.py`, D-2) | the transition-confirming break | MSS fires on `F` instead of the latest minor low (−3 to −7 % count; can be later) | 0.2 only in `events_v2` |
| `modules/common.py:299`, `modules/sweep_reclaim` (SR), `context/market_context.py` | `structure()` timeline events as **references** (parity with `structure.py` tested at every 4H close) | Changing references changes module setups and the P4/P6 ledgers | untouched |
| `facts/zones01.py:127-150`, `facts/zones.py` | `structure()` + `label_break` for each zone's origin break | Zone origin labels change; zone-0.1 accepted artifact hash breaks | untouched |
| `setups/stage_a_chain.py` (structure step), `viewer/static/chain.js` | zone origin break "BOS / CHoCH / MSS" | Pass/fail of Stage A steps changes; Stage A forward status changes | untouched |
| `state/resumable.py` | its own incremental mirror of swings → structure → classify | Must be re-implemented in lockstep or the verifier disables Live resumable | v2 mirror added, 0.1 mirror unchanged |
| `observer_mtf.py`, `store/mtf_load.py` (MySQL `sentinel_structure_events`, keyed by version) | `classify()` output, `struct_version` | A new artifact name and version key; 0.1 rows untouched if versioned | new artifact only on a D-6 write; no migration needed (the version is in the key) |
| Viewer `execsel.js`, `app.js` `execMarkers`, `mtf.js` texts | event labels, `BREAKS`, legend, transition texts | New `internal` label, `i` marker, transition wording | marker-set switch, default 0.1 |

Main compatibility risk: **two meanings of TRANSITION at once.** If only the event layer moves to 0.2 while
`structure.py` / regime stay on 0.1, a chart can show 0.2 "still transition" while the regime row says BULLISH after a
minor flip (real case: 19:51–20:57 and after 21:33). The viewer must label which version the markers come from, and the
context panel's 1M / 3M "latest break" rows (`ExecSel.latestBreak`) must say which version they read.

Second risk: **significance mistaken for a signal.** It is a size label on a range swing. It is not part of any gate and
no module may read it. R7 and R17 enforce this.

## 7 · Smallest implementation plan (each step needs owner approval)

1. **Event layer only, side by side.** Add `classify_v2()` (VERSION `struct-0.2`, `INTERNAL_ATR_M = Decimal("2.75")`)
   next to `classify()` in `state/structure_events.py`. It reads swings, `atr_as_of`, and the unchanged `structure()`
   timeline only for the set / reset path. `classify()`, `structure.py`, `swings.py` and `indicators.py` are not touched.
   `StructureEvent` gains optional `leg`, `atr`, `significance` fields, emitted in JSON only when not None, so 0.1 JSON
   stays byte-identical. Tests R1–R11, R13, R14, R17, R18.
2. **Resumable mirror** of `classify_v2` in `state/resumable.py`, with R12 parity on irregular and real data.
3. **Serve both** in `observer_mtf.compute` under `events` (0.1, default) and `events_v2` (0.2). A new
   content-addressed artifact when written (D-6). The 0.1 artifact and MySQL rows stay as they are.
4. **Viewer:** a struct-0.1 / struct-0.2 marker-set choice in the existing entry / exit evidence panel (not the chart
   navigation controls), the `i` marker and its legend line; R15, R16. Default remains 0.1.
5. **Acceptance:** a replay review of real days on 1M–15M under both versions; owner sign-off.
6. **Separate later decision:** promote 0.2 into `structure.py` (and so regime, modules, zones, Stage A) as a new
   definition version with a full replay comparison. Not part of this proposal.

## 8 · Owner decisions

- O-1 **Decided 2026-10-26:** Option A for CH state transitions.
- O-5 **Decided 2026-10-26:** keep significant internal breaks as a separate ATR-qualified marker. Proposed values
  (§2.9): same-TF Wilder ATR(14) as of the break bar's open, leg from the broken ref's pivot to the break close,
  m = 2.75, evaluated once at the break close. **Decided 2026-10-27: m = 2.75 provisional**, compared with 2.5 / 3.0
  in replay (§9.4).
- O-2 **Decided 2026-10-27:** boundaries stay fixed after wick-only sweeps.
- O-3 **Decided 2026-10-27:** minor internal breaks are recorded in the evidence list; the slate-blue `i` marker is
  drawn only when the ATR qualification passes.
- O-4 **Decided 2026-10-27:** the protected-swing alternative (Option B) is deferred.
- O-6 **Decided 2026-10-27:** struct-0.1 stays the viewer default until formal acceptance. Promotion is a separate
  owner decision.

## 9 · Implementation record (2026-10-27; built beside struct-0.1, not promoted)

### 9.1 Where it lives, and departures from §7's wording
- `state/structure_events_v2.py` (new): `classify_v2`, `StructureEventV2`, `INTERNAL_ATR_M = 2.75`. §7 step 1 said
  "next to `classify()` in `state/structure_events.py`"; it is a **separate module** instead, so the struct-0.1 file
  stays byte-identical (its hash is recorded in the D-6 artifact's `code_sha256`). For the same reason struct-0.2 has
  its own event type rather than optional fields on `StructureEvent`.
- `state/resumable.py`: an incremental mirror (`_classify_v2`, running extremes instead of slices), opt-in per scanner.
- `observer_mtf.py`: `events_v2`, `struct_v2_version`, `struct_v2_atr_m`, `cache_hits_v2` beside the struct-0.1 keys;
  verification parts `struct2:<tf>` in their own rotation and status (`parts_v2`). `rows_sha256` and `artifact()` are
  unchanged and do not include struct-0.2. A struct-0.2 mismatch disables the resumable path like any other part.
- Rows carry `"version": "struct-0.2"`, internal rows `leg`, `atr`, `atr_m`, `significance`, and every row emitted while
  a transition is active carries `transition: {origin, confirm}` (the boundaries in force after that event). The last
  is an addition to §2: without it neither a reader nor a test can see the range an internal break happened in.
- Viewer: a Structure selector (struct-0.1 default) in the entry / exit panel; every structure display names its version;
  the `i` marker and legend line appear only with struct-0.2.

### 9.2 Clarifications applied (no rule change)
- **Reference consumption on a boundary break.** A boundary close consumes the internal reference on its side only when
  the same close also crosses it (§2.5, and struct-0.1's "a reference is consumed once it is broken"). The §3 / §4
  prototype consumed it unconditionally. Example: 1M 2026-01-19 15:48 UTC MSS↑ at the fixed confirming level 4672 leaves
  the wick-formed swing high 4672.38 standing; the next close above it is BOS↑. With only this rule aligned, prototype
  and production give identical BOS / CHoCH / MSS / internal events on 1M, 3M, 5M and 15M (29,838 / 9,633 / 5,747 /
  1,888 events).
- **Origin ties** go to the later bar (as the swing plateau rule); tested (R4: example C's 150.1 top on two bars).
- **Wick attempts** are evaluated per reference (origin, confirming level, internal swing), once per reference per bar.

### 9.3 Open specification point (reported, not decided)
- §2.5's two-sided internal close (beyond the internal high and low at once) has no defined significance. It is recorded
  as `unevaluable`: never drawn, no state effect. Occurrences on the full XAU history: **0** on every timeframe.

### 9.4 Threshold comparison on identical replay inputs (production code)
Gated 1M cache + recorded live 1M (canonical candle per minute by `LiveCache`), 2026-01-09 → 2026-10-26, lq-0.5 series
(`python -m bots.tradegenome_sentinel.research.struct02_thresholds`). Outputs at the three m are identical except
`significance` / `atr_m` on every timeframe.

| TF | internal | m = 2.5 shown | **m = 2.75 shown** | m = 3.0 shown | unevaluable |
|---|---|---|---|---|---|
| 1M | 8,179 | 3,000 (37 %, 12.5/day) | **2,220 (27 %, 9.2/day)** | 1,675 (20 %, 7.0/day) | 0 |
| 3M | 2,929 | 956 (33 %, 4.0/day) | **693 (24 %, 2.9/day)** | 502 (17 %, 2.1/day) | 0 |
| 5M | 1,776 | 530 (30 %, 2.2/day) | **379 (21 %, 1.6/day)** | 271 (15 %, 1.1/day) | 0 |
| 15M | 557 | 155 (28 %, 0.7/day) | **108 (19 %, 0.5/day)** | 70 (13 %, 0.3/day) | 0 |

Owner case (3M 2026-10-26): m = 2.75 and 3.0 draw `i` only at 19:48–19:51 IST; m = 2.5 also at 20:06–20:09 (2.69).

### 9.5 Owner case 2026-10-26 XAU-USDT 3M: reproduced from data (R18)
Reproduced from the recorded live candles (2026-10-13 onward; a reset precedes the first recorded minute, so the gated
cache does not change this window), bar by bar through the resumable path and by the batch classifier, identically:
CH↓ 18:27–18:30 (origin 4034.01 at the 18:03 bar, transition floor 3997.5), then internal ↑ 19:48–19:51 (5.85, `i`),
↑ 20:06–20:09 (2.69), ↑ 20:27–20:30 (1.89), ↓ 20:54–20:57 (1.11), ↑ 21:30–21:33 (1.54), ↓ 22:03–22:06 (1.29), with
no CH / BOS / MSS after the CH. Additional fact from the data: the origin was wick-tested twice, 20:27 (H 4036,
C 4032.27) and 20:33 (H 4034.6, C 4032.38), both attempts. 4024.51 was wick-tested at 21:18 and never closed below.

### 9.6 Integrity
The frozen artifact `mtf_regime-0.3_struct-0.1_e05527ad0a0e.json` recomputes with the modified code to the same
dataset id, `rows_sha256`, struct-0.1 events and regime rows; all six recorded `code_sha256` entries are unchanged.
