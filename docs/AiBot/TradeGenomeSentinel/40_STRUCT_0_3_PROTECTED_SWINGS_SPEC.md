# 40 · struct-0.3 — Protected swings (Option B): specification for owner review

| | |
|---|---|
| Version under specification | **`struct-0.3`** (proposed name; decision D-12) — **experimental, not built** |
| Status | Specification and evidence review only, 2026-10-27. No code, data, viewer, module or record changed. Not committed. |
| Authoritative today | **`struct-0.1`** (`state/swings.py`, `state/structure.py`, `state/structure_events.py`; `01_DEFINITIONS.md` §1.1 / §1.3; `24_EXECUTION_REFINEMENT_DESIGN.md` §C). It stays authoritative for regime, modules, zones and Stage A until a separate owner acceptance. |
| Builds on | `39_STRUCT_0_2_CHOCH_SPEC.md` (struct-0.2: fixed transition boundaries, `internal` events, ATR significance; owner decisions O-1 … O-6). struct-0.3 = struct-0.2 **plus** protected swings in the trend states. O-4 (Option B deferred) is the decision this document asks to reopen. |
| Purpose | Feed a read-only scalping analyst with events that say *which* swing mattered, *when* it became known, *which candle* interacted with it, *how* (wick or close), *which tier* (internal or external), the state change, the rule version and the *reason*. The engine records facts; the analyst explains them. |

Nothing below claims profitability or live-market validation. Every price in §8 comes from the recorded XAU-USDT
candles; every other number is a definition.

---

## 0 · The problem, in one paragraph

In struct-0.1 the level that a CH is measured against is **always the most recently confirmed 2-bar swing**
(`state/structure.py:89-96`). A newer swing replaces an older one regardless of its importance. In a trend, the first
small higher low after a new high therefore becomes the line whose break prints CH. struct-0.2 removed the repeated
CH → BOS → CH cycle **inside a transition** (fixed origin and confirming level) but kept struct-0.1 in the trend states
(`39_…` §2.7, "known limit"). The 26 October 3M case shows the consequence: struct-0.1 prints CH↓ at 18:27–18:30 IST on a
0.38-point break of a minor higher low (4026.07), while the low that produced the last upward break (4023.51) was still
intact (§8.1). Protected swings close that gap: in a trend, only the swing that **produced the last external break** can
end the trend.

---

## 1 · Definitions

Conventions as `01_DEFINITIONS.md` §0: prices in points, times stored UTC and shown IST, one timeframe at a time, a
"bar" is a completed bar of that timeframe. "Close beyond L" means **strictly** beyond (above for a high, below for a low).

| Term | Definition | New or existing |
|---|---|---|
| **Candidate swing** | A bar that satisfies the swing rule on its left side and on the right-hand bars completed so far, while fewer than k = 2 right-hand bars exist. Shown as provisional; never a reference; never produces an event. | Existing (`structure_events.provisional_swings`, D-5) |
| **Confirmed swing** | Swing high at bar i: `high(i) ≥ high` of the k bars before and `> high` of the k bars after, all 2k+1 bars valid and contiguous; **confirmed at the close of bar i + k**. Mirror for lows. k = 2. Each confirmed swing has a stable id `(tf, kind, pivot open time)`. | Existing (`state/swings.py`); id is new |
| **Internal swing** | Every confirmed swing. Internal swings are tracked exactly as struct-0.1 tracks references ("the most recent confirmed swing of each kind"). A close beyond one is an **internal break**. | Existing behaviour, renamed |
| **External swing** | A swing (or, by D-1, a leg extreme) that holds one of the **external roles** below. Only external levels can change the external state. | New |
| **Protected swing** | The external level that defends the current trend. Its break ends the trend (CH). | New |
| **Protected low** (`PL`) | In BULLISH: the low of the leg that produced the last external up-break, selected by §2. | New |
| **Protected high** (`PH`) | In BEARISH: mirror of `PL`. | New |
| **External high** (`EH`) / **external low** (`EL`) | In BULLISH, the level whose close-break continues the trend (`EH`); in BEARISH, `EL`. §2.4. | New |
| **Internal break** | A close beyond an internal swing that is **not** also beyond an external level. No state change. Recorded as evidence (`label = internal`). | Existing in struct-0.2 (transitions only); extended to trends |
| **External BOS** | A close beyond `EH` in BULLISH (or `EL` in BEARISH): trend continuation. Also the `failed_choch` close beyond a CH origin (§5). | Redefined reference |
| **CH (CHoCH)** | The first external break **against** the trend: in BULLISH, a close below `PL`; in BEARISH, a close above `PH`. State → TRANSITION_*. | Same meaning, new reference |
| **MSS** | The close beyond the **confirming level** while in TRANSITION_*: the change is confirmed. State → the new trend. **Meaning unchanged from struct-0.1 / D-2** ("second qualifying break in the same direction after a CH"). | Same meaning |
| **Wick sweep** | A bar trades beyond a level (high above / low below) and **closes back inside or exactly at it**. On an external level: `sweep` (external tier); on an internal level: `attempt` (as today). Never a break; never moves a level. | Existing as `attempt`; external naming new |
| **Failed break** | After a break, the first close strictly back across the broken level within N = 3 bars (`break_failed`, D-4). Recorded; the state is **not** reverted (D-8). | Existing |
| **CH origin** (`C`) | At a CH↓: the highest high of the bars from the bar of the last external up-break (inclusive) through the CH bar (inclusive). Fixed for the life of the transition. Mirror at CH↑. | Existing (struct-0.2 §2.2) |
| **Confirming level** (`F`) | At a CH↓: the first swing low confirmed **at or after** the CH close. Fixed once set. Mirror at CH↑. | Existing (struct-0.2 §2.2) |
| **Invalidation level** | For an analyst reading an event: the level whose close-break would reverse the event's meaning. CH↓ → `C`; MSS↓ / BOS↓ → the new `PH`; and mirror. | New (derived, display) |
| **Leg** | The bars from the pivot bar of the broken level (inclusive) through the break bar (inclusive). | New |

---

## 2 · Protected-swing selection

### 2.1 When protection is set
Protection is set or replaced **only at the close of an external up-break while the result is BULLISH**: an external BOS↑,
an MSS↑, or a BOS↑ `failed_choch`. Mirror for `PH`. Nothing else sets it: internal breaks, wick sweeps, failed breaks,
newly confirmed swings and CH events do not.

### 2.2 The relationship to the leg that produced the break
The protected low must be the low **from which the breaking move started**: the last point the market defended before it
closed through the external high. It lies between the broken level's pivot and the break bar, the **leg** (§1). It is
*not* "the most recent confirmed swing low" (struct-0.1's rule), which after the break moves with every minor pullback.

### 2.3 Selection among several eligible lows: alternatives (decision D-1)

| | Rule | Known at the break close? | Strength | Weakness |
|---|---|---|---|---|
| **P1** | The **lowest confirmed swing low whose pivot lies in the leg** and that is confirmed by the break close. If none: the first swing low with its pivot in the leg confirmed later becomes `PL` from its confirmation; until then `PL` is pending. | Only if a swing is already confirmed | `PL` is always a confirmed swing (no §1.1 amendment) | Pending gaps: a fast V-break has no confirmed leg low, so no CH is possible until one confirms. If price keeps falling, it never confirms → a reversal can be missed entirely. |
| **P2** (recommended) | The **lowest low of the bars in the leg** (ties: the later bar). Recorded with that bar's open time. | **Always** (only bars closed at the break close) | Always defined; deterministic; identical to the accepted CH-origin construction (struct-0.2 §2.2, O-1); equals P1 whenever the leg low is also a confirmed swing | A bar extreme is not a confirmed swing → needs the same §1.1 wording amendment struct-0.2 needed for `C` |
| P3 | The most recent confirmed swing low at the break close | Yes | Simplest | This **is** struct-0.1's rule; it re-creates the problem. Rejected. |
| P4 | The lowest low since the previous **opposite** external event (the start of the whole impulse) | Yes | Very stable | Too far away: after a long trend the protected level sits at the trend's origin, so CH comes after most of the reversal; contradicts "the leg that produced the break" |

On the real breaks examined in §8, P1 and P2 select the same price three times out of four. They differ in *when*
protection becomes active (§8.2: P2 at 12:42, P1 at 12:45), in the pending case, and when the leg's lowest bar is not a
confirmed swing (§8.2, 13:54: P2 4021.15, P1 4021.59). Recommendation: **P2**, because the CH-origin rule has
already been accepted on exactly this construction, and because P1's pending case can silently disable CH detection.

### 2.4 The external continuation level (`EH` / `EL`) (decision D-3)
In BULLISH, `EH` = the **highest confirmed swing high whose pivot is at or after the last external up-break bar**.
- Until such a swing is confirmed, no external BOS↑ is possible. Internal up-breaks can still be recorded.
- `EH` can only **rise** while BULLISH: a newer confirmed swing high replaces it only if it is higher. A lower high inside
  a pullback stays internal.
- A close above `EH` = external BOS↑: `EH` is consumed and `PL` is re-selected for the new leg (§2.3).

Alternative D-3b: `EH` = the leg extreme (highest high since the last up-break) without requiring confirmation. Rejected:
in a straight rally every bar that closes above the previous bar's high would print BOS.

### 2.5 Worked selection (real data, §8.1)
Break bar 17:54–17:57 IST closes 4028.98 above the swing high 4026.90 (pivot 17:45). The leg is bars 17:45 … 17:54, with lows
4025.09, **4023.51**, 4024.46 and 4026.43. P2 gives `PL` = 4023.51 (17:48 bar). P1 gives the same: swing low 17:48 is confirmed at
17:57, the break close itself. struct-0.1 instead moved its low reference to 4026.07 (pivot 18:09, confirmed 18:18) and printed CH there.

---

## 3 · Internal versus external structure

| Event | Tier | Can change state? | Kept as evidence? |
|---|---|---|---|
| Close beyond `PL` / `PH` (CH) | external | yes | yes |
| Close beyond `EH` / `EL` (BOS) | external | yes (continuation; re-selects protection) | yes |
| Close beyond `C` (failed CH) or `F` (MSS) in TRANSITION_* | external | yes | yes |
| Close beyond any other confirmed swing | **internal** | **no** | yes, `label = internal`, with significance (struct-0.2 §2.9, m = 2.75, display only) |
| Wick beyond an external level, close back inside / at it | external `sweep` / `close_at_level` | no | yes |
| Wick beyond an internal level | internal `attempt` / `close_at_level` | no | yes |
| Failed break (N = 3) | the tier of the broken level | no (D-8) | yes |
| Reset (invalid bar) / warm-up events | — | resets all | yes |

Rules that keep the tiers apart:
1. An internal break **never** writes `PL`, `PH`, `EH`, `EL`, `C` or `F`. Only the §2.1 and §5 transitions do.
2. A close beyond both an internal level and an external level on the same side emits **only the external event**.
   The internal reference on that side is consumed too (struct-0.2 §9.2 rule).
3. Internal references keep struct-0.1's behaviour: the newest confirmed swing of each kind, consumed when broken.
   This keeps the internal evidence stream comparable with struct-0.1.
4. Significance (ATR) stays presentation only. No state, level or downstream reader may use it (struct-0.2 R7).

---

## 4 · Protected-swing lifecycle

| Phase | Rule |
|---|---|
| **Begins** | At the close of the external up-break that created it (§2.1). The level is computed from bars closed at that instant; it is usable from the **next** bar (same ordering as swings: test the bar, then apply what its close made known). |
| **Replaced** | Only by the next external up-break (BOS↑, MSS↑, failed-CH↑), which selects a new `PL` from its own leg. A newer or higher swing low does **not** replace it on its own (D-5). |
| **Wick sweep** | A low below `PL` with the close at or above it: `sweep` event (external tier). `PL` **unchanged** (consistent with O-2). |
| **Close break** | A close below `PL`: CH↓. `PL` is consumed. The transition boundaries `C` and `F` take over (§5). |
| **Failed break** | If a close returns above the broken `PL` within 3 bars: `break_failed` recorded, state **not** reverted (D-8). Reverting would let one bar undo a CH, which is exactly the noise this version removes. |
| **Invalid bar / data gap** | Reset: state = all five possible states, every level (`PL`, `PH`, `EH`, `EL`, `C`, `F`, internal refs) cleared. No leg, level or ATR spans a gap. |
| **Insufficient history** | Warm-up as struct-0.1 (D-4): the state is a set of possible states. While the set has more than one member, breaks are judged against the internal references and labelled with struct-0.1's set rules (`BOS initial` …). The **first** break that leaves a single trend state also selects `PL` / `PH` from its leg (§2.3). From then on the protected rules apply. |
| **Ambiguous close** | Beyond both `EH` and `PL` at once is impossible (`PL < EH`). Beyond both internal references: `internal`, no direction, no reset (struct-0.2 §2.5). During warm-up the struct-0.1 `ambiguous` reset applies. |

---

## 5 · CH / MSS / BOS semantics (state-transition table)

States: UNKNOWN (warm-up set), BULLISH, BEARISH, TRANSITION_UP, TRANSITION_DOWN. The meanings of CH and MSS are unchanged;
only the levels they are measured against change.

| State | Close beyond | Event | New state | Levels after the event |
|---|---|---|---|---|
| warm-up set | an internal ref | struct-0.1 set rules (`BOS initial`, or the label all possible states agree on) | mapped set | when the set becomes a single trend state: `PL` / `PH` from this break's leg |
| **BULLISH** | above `EH` | **BOS↑** | BULLISH | new `PL` = leg low (§2.3); `EH` cleared until a new swing high confirms |
| BULLISH | below `PL` | **CH↓** | TRANSITION_DOWN | `C` = highest high from the last external up-break bar through the CH bar; `F` = first swing low confirmed at/after the CH close |
| BULLISH | any other confirmed swing | `internal` | BULLISH | none |
| **BEARISH** | below `EL` | **BOS↓** | BEARISH | new `PH` = leg high; `EL` cleared |
| BEARISH | above `PH` | **CH↑** | TRANSITION_UP | `C` = lowest low from the last external down-break bar through the CH bar; `F` = first swing high confirmed at/after the CH close |
| BEARISH | any other confirmed swing | `internal` | BEARISH | none |
| **TRANSITION_DOWN** | below `F` | **MSS↓** `transition_confirmed` | BEARISH | `PH` = leg high (leg = `F`'s pivot bar … break bar); `C`, `F` cleared |
| TRANSITION_DOWN | above `C` | **BOS↑** `failed_choch` | BULLISH | `PL` = leg low (leg = `C`'s bar … break bar); `C`, `F` cleared |
| TRANSITION_DOWN | any other confirmed swing | `internal` | TRANSITION_DOWN | none |
| **TRANSITION_UP** | above `F` | **MSS↑** | BULLISH | `PL` = leg low; `C`, `F` cleared |
| TRANSITION_UP | below `C` | **BOS↓** `failed_choch` | BEARISH | `PH` = leg high; `C`, `F` cleared |
| TRANSITION_UP | any other confirmed swing | `internal` | TRANSITION_UP | none |
| any | invalid bar | `reset` | warm-up set | all cleared |

Wick-only interactions with any external level → `sweep` (external) / `close_at_level`. With an internal level →
`attempt` / `close_at_level`. No state change.

### 5.1 Current versus proposed (one table)

| Aspect | struct-0.1 (authoritative) | struct-0.2 (proposed, built, not accepted) | **struct-0.3 (this spec)** |
|---|---|---|---|
| Swing definition | k = 2, confirmed at pivot + 2 | same | same |
| Level a CH breaks (trend) | newest confirmed swing | newest confirmed swing | **protected `PL` / `PH`** (leg low of the last external break) |
| Level a BOS breaks (trend) | newest confirmed swing (may be a lower high) | same | **`EH` / `EL`** (highest confirmed high since the last external break) |
| Inside a transition | newest swing either side; any opposite break = failed CH | fixed `C` / `F`; others `internal` | same as 0.2 |
| Minor breaks in a trend | BOS or CH | BOS or CH | **`internal`** |
| Wick beyond a level | `attempt` | `attempt` | `attempt` (internal) / **`sweep`** (external) |
| Break margin | 0.00 minimum; not recorded | not recorded on BOS / CH / MSS | 0.00 minimum (D-7); **recorded** in points and ATR |
| Failed break | ✕, state unchanged | same | same |
| Warm-up / gaps | state set; reset on gap | same | same; protection starts at the first singleton trend |
| Meaning of CH / MSS / BOS | §1.3 / D-2 | same | **same** (references change, meanings do not) |

### 5.2 Bullish worked example: synthetic, illustrative prices
Pivots (3 bars per leg): 120 · 100 · 112 · 106 · 118 · 110 · 124 · 116 · 121 · 113 · 130. State BEARISH before.

| Step | Bar close | Event | Why | Levels after |
|---|---|---|---|---|
| 1 | above `PH` = 112 | CH↑ | bearish trend's protected high broken by close | `C` = 100 (lowest low from the last down-break through the CH bar), `F` pending |
| 2 | swing high 118 confirms | — | first swing high confirmed after the CH | `F` = 118 |
| 3 | close above 118 | **MSS↑** | close beyond the confirming level | BULLISH; `PL` = 110 (lowest low of the leg 118-pivot … break bar); `EH` pending |
| 4 | swing high 124 confirms; pullback makes swing low 116, then a lower high 121 | — | 124 = `EH`; 116 and 121 are internal | `EH` = 124, `PL` = 110 |
| 5 | close below 116 | `internal`↓ | 116 is internal; `PL` 110 intact | unchanged |
| 6 | (variant) a bar trades to 109.8 and closes 110.4 | `sweep`↓ on `PL` | wick only | unchanged |
| 7 | close above 124 | **BOS↑** | close beyond `EH` | `PL` = 113 (leg low, 124-pivot … break bar); `EH` pending |

struct-0.1 on the same series would print **CH↓ at step 5** (116 was its newest low), and BOS↑ again at step 7 after a
"failed" transition.

### 5.3 Bearish worked example: synthetic (mirror)
Price → `K − price` of §5.2 with K = 240: every label and direction mirrors. CH↓ below `PL`; `C` = the highest high;
MSS↓ below `F`; `internal`↑ on the minor high; `sweep`↑ on `PH`; BOS↓ below `EL`. R5 in §9 requires the mirrored
output exactly.

Real-data examples of both directions are in §8.

---

## 6 · Event schema

One row per event, JSON. ✔ = exists today (struct-0.1 `StructureEvent.to_json` and/or struct-0.2 `StructureEventV2`); ✚ = proposed.

| Field | Meaning | Status |
|---|---|---|
| `instrument` | `xau` / `natgas` | ✚ (implicit today: one viewer per instrument) |
| `tf` | timeframe | ✔ |
| `version` | rule version, e.g. `struct-0.3` | ✔ on 0.2 rows; ✚ on every row |
| `event_id` | `(instrument, tf, version, label, ref_id, confirmed_at)`: stable across rebuilds | ✚ (identity rule exists, `24_…` §C.7; not a field) |
| `label` | `BOS` / `CHoCH` / `MSS` / `internal` / `sweep` / `attempt` / `close_at_level` / `break_failed` / `reset` / `ambiguous` | ✔ (+ `sweep` ✚) |
| `direction`, `qualifier` | up / down; `initial` / `transition_confirmed` / `failed_choch` | ✔ |
| `tier` | `external` / `internal` | ✚ |
| `ref_role` | `protected_low` / `protected_high` / `external_high` / `external_low` / `ch_origin` / `confirming` / `internal_high` / `internal_low` | ✚ |
| `ref_id` | swing id `(tf, kind, pivot open)`, or the leg-extreme bar id for P2 / `C` | ✚ |
| `ref_kind` | `confirmed_swing` / `leg_extreme` | ✚ |
| `ref_price` | the level | ✔ |
| `ref_opened_at` | pivot (or extreme) bar open | ✔ |
| `ref_confirmed_at` | when the level became known: swing confirmation, or the close that fixed a leg extreme | ✚ |
| `formed_at`, `confirmed_at` | break bar open / close | ✔ |
| `bar` | break bar `{o, h, l, c}` | ✚ |
| `interaction` | `close_break` / `wick_sweep` / `close_at_level` / `close_back` (failed) | ✚ (implied by label today) |
| `margin_pts` | close − level (signed, in the break direction) | ✚ |
| `margin_atr` | `margin_pts` / ATR(tf) as of the break bar open | ✚ (ATR exists, struct-0.2) |
| `wick_pts` | how far the bar traded beyond the level | ✚ |
| `state_before`, `state_after` | state sets | ✔ |
| `levels_after` | `{PL, PH, EH, EL, C, F}` in force after the event, each `{price, id, confirmed_at}` | ✚ (0.2 has `transition` = C, F only) |
| `invalidation` | the level whose close-break reverses this event's meaning (§1) | ✚ |
| `reason` | machine code + one plain sentence, e.g. `ch_down_protected_low`: "closed 0.16 below the protected low 4023.51 (low of the leg that broke 4026.90 at 17:57)" | ✚ |
| `leg`, `atr`, `atr_m`, `significance` | internal events only (struct-0.2 §2.9) | ✔ (0.2) |
| `status` | `confirmed` | ✔ |

The analyst's card (8 questions) is a pure function of one row plus context rows (higher-timeframe state, cost model).
It writes nothing back.

---

## 7 · Temporal integrity

Hard rules, each with a test in §9:
1. A swing is usable only from the bar **after** its confirming close. Same for every level chosen at a close (`PL`, `PH`,
   `EH`, `EL`, `C`, `F`): it is applied from the next bar.
2. A leg extreme (P2, `C`) reads only bars closed at the instant it is fixed. It is **never re-selected** later, also not
   when a later bar would make a "better" protected low (no retroactive justification).
3. An event's timestamps are its bar's open (`formed_at`) and close (`confirmed_at`). No event is emitted, moved or
   relabelled after that close. A later `break_failed` is a **new** event and never edits the break.
4. Data gaps: an invalid bar resets everything; nothing spans it.
5. Determinism: the same input bars give byte-identical rows, in both the batch classifier and the resumable live path.

---

## 8 · Historical examples (XAU-USDT 3M, 2026-10-26, IST bar open–close)

Source: the recorded live 1M candles, aggregated by the production 3M rules (`observer_mtf.all_series`, lq-0.5), the
same reconstruction as `39_…` §9.5. Swing and event lists were produced read-only with the production struct-0.1 /
struct-0.2 code. Protected levels below were derived **by hand** from those bars and swings using §2–§5; no struct-0.3 code
exists.

**Status of both cases: partially resolved.** The bar-level facts are certain. The struct-0.3 *state* at the start of each
case is assumed (BULLISH in 8.1, BEARISH in 8.2). It depends on the protected-rule walk through the earlier hours, which
can only be established reliably by the experimental build's replay. Once built, both cases become pinned tests (R18).

### 8.1 Bearish change: the owner's screenshot (the two questioned CH markers)

Facts: 17:54–17:57 closes 4028.98 above swing high 4026.90 (pivot 17:45, confirmed 17:54). struct-0.1 labels it MSS↑ → BULLISH.

| Time (IST) | Bar O / H / L / C | struct-0.1 | struct-0.3 (assuming BULLISH at 17:57) | Reason |
|---|---|---|---|---|
| 17:54–17:57 | 4026.79 / 4028.98 / 4026.43 / 4028.98 | MSS↑ | external up-break → `PL` = **4023.51** (17:48 bar; swing confirmed 17:57) | leg 17:45…17:54 low (P1 = P2) |
| 18:03 pivot, conf 18:12 | H 4034.01 | — | `EH` = 4034.01 | first confirmed swing high after the break |
| 18:09 pivot, conf 18:18 | L 4026.07 | becomes the low reference | internal low | not part of the breaking leg |
| **18:27–18:30** | 4028.16 / 4028.17 / 4023.70 / 4023.86 | **CHoCH↓** (ref 4026.07) | **`internal`↓** | close 4023.86 is below 4026.07 (internal) but 0.35 **above** `PL` 4023.51 |
| **18:36–18:39** | 4025.37 / 4026.54 / 4023.02 / 4023.35 | — | **CH↓** on `PL` 4023.51, margin 0.16 pts (0.07 × ATR 2.41) | first close below the protected low; `C` = 4034.01 (18:03 bar, the highest high from 17:54 through 18:36) |
| 19:27 pivot, conf 19:36 | L 3997.50 | — | `F` = **3997.50** | first swing low confirmed after the CH close |
| 19:48–19:51 | 4016.18 / 4024.47 / 4016.18 / 4019.06 | BOS↑ failed_choch → BULLISH | `internal`↑ (4018.75 high, pivot 19:00), significant 5.85 × ATR (struct-0.2 value) | above an internal high, far below `C` |
| 20:27–20:30 | H 4036.00, C 4032.27 | BOS↑ (4031.88) | `internal`↑ on 4031.88 **and** `sweep`↑ on `C` 4034.01 | wick through the origin, close back inside |
| 20:33–20:36 | H 4034.60, C 4032.38 | — | `sweep`↑ on `C` | same |
| **20:54–20:57** | C 4029.00 | **CHoCH↓** (marker 1) | `internal`↓ | 4029.31 is internal; still TRANSITION_DOWN |
| 21:30–21:33 | C 4028.28 | BOS↑ failed_choch | `internal`↑ | — |
| **22:03–22:06** | C 4026.08 | **CHoCH↓** (marker 2) | `internal`↓ | — |
| through 22:15 | — | — | TRANSITION_DOWN; invalidation = close above 4034.01; confirmation = close below 3997.50 | — |

Expected analyst explanation at 18:39: *"CH↓ on 3M (struct-0.3): the 18:36 candle closed at 4023.35, 0.16 below the
protected low 4023.51, the low of the leg that broke 4026.90 at 17:57 (confirmed 17:57). External change, close break, not a
wick. State BULLISH → TRANSITION_DOWN. It is confirmed by a close below the first swing low that forms after this; it fails
on a close above 4034.01."*

Two findings this case exposes:
- The struct-0.3 CH comes **9 minutes later** than struct-0.1's, at the level that actually defended the move, and both
  later "CH" markers the owner questioned become internal.
- The CH margin is **0.16 points (0.07 × ATR)**. With D-7's "no buffer" that is a full CH. This is the evidence for
  deciding D-7 (a buffer), not a reason to decide it here.

### 8.2 Bullish change: the same day, 12:39–13:57

Facts: 12:39–12:42 closes 4013.80 below swing low 4013.84 (pivot 12:30, confirmed 12:39), a margin of **0.04 points**.
struct-0.1 labels it MSS↓ → BEARISH.

| Time (IST) | Bar O / H / L / C | struct-0.1 | struct-0.3 (assuming BEARISH at 12:42) | Reason |
|---|---|---|---|---|
| 12:39–12:42 | 4015.04 / 4015.54 / 4013.72 / 4013.80 | MSS↓ (margin 0.04) | external down-break → `PH` = **4016.98** (12:36 bar) | leg 12:30…12:39 high. **P2: active from 12:42. P1: the 12:36 swing confirms at 12:45 → pending for one bar.** |
| 12:45 pivot, conf 12:54 | L 4011.87 | — | `EL` = 4011.87 | first confirmed swing low after the break |
| **13:00–13:03** | 4016.29 / 4019.20 / 4016.29 / 4018.60 | CHoCH↑ (ref 4016.98) | **CH↑** on `PH` 4016.98, margin 1.62 (0.84 × ATR 1.92) | same bar and level in both versions; `C` = **4011.87** (12:45 bar, lowest low from 12:39 through 13:00) |
| 13:03 pivot, conf 13:12 | H 4019.28 | — | `F` = **4019.28** | first swing high confirmed after the CH close |
| 13:21–13:24 | C 4014.95 | **BOS↓ failed_choch** → BEARISH (ref 4016.09) | `internal`↓ | above `C` 4011.87: the CH has not failed |
| **13:30–13:33** | 4017.98 / 4021.92 / 4017.98 / 4021.24 | **CHoCH↑** (ref 4018.58) | **MSS↑** on `F` 4019.28, margin 1.96 (0.97 × ATR 2.03) → BULLISH; `PL` = **4014.44** (13:24 bar; P1 = P2, swing confirmed 13:33) | — |
| 13:36 pivot, conf 13:45 | H 4024.92 | — | `EH` = 4024.92 | — |
| 13:51–13:54 | C 4025.00 | MSS↑ (ref 4024.92) | **BOS↑** on `EH`, margin 0.08 | continuation; new `PL` = 4021.15 (13:39 bar, lowest low of 13:36…13:51; P1 would pick the confirmed swing 4021.59 of 13:48: **P1 ≠ P2 here**) |

In struct-0.1 the sequence 13:00–13:54 reads CH↑, failed (BOS↓), CH↑ again, MSS↑. In struct-0.3 it reads CH↑ → MSS↑ → BOS↑.
The margins 0.04 (12:42) and 0.08 (13:54) are further evidence for D-7.

### 8.3 Unresolved cases
- The two CH markers in the owner's screenshot are identified (8.1). Other marked screenshots (`Downloads\ref.png` /
  `ref1.png` of 2026-10-27) show no structure label that can be tied to a single candle with certainty: **unresolved**.
- Natural gas: no owner-marked case yet: **unresolved**.

---

## 9 · Validation matrix and acceptance criteria

All struct-0.3 tests are new; struct-0.1 and struct-0.2 tests stay unchanged. "Synthetic" = `zig` series; "real" = pinned
slices of the recorded XAU (and natgas) candles.

| # | Area | Test | Acceptance criterion |
|---|---|---|---|
| R1 | Protected selection | §5.2 / §5.3 synthetic legs; ties (equal lows → later bar); leg with several lows; leg whose low is not yet a confirmed swing | `PL` / `PH` = the specified bar for every case; P1 / P2 behaviour as decided in D-1 |
| R2 | Selection is not "most recent" | a series where the newest swing low ≠ the leg low | `PL` = leg low; newest low stays internal |
| R3 | Internal handling | breaks of every non-external swing in all four non-warm-up states | `internal`, state unchanged, no level written |
| R4 | External confirmation | close beyond `EH` / `EL` / `PL` / `PH` / `C` / `F` | the §5 table row, exactly |
| R5 | Symmetry | every synthetic case mirrored (`K − price`) | mirrored labels, directions, levels, margins |
| R6 | Replacement | consecutive BOS↑; a higher swing low forming above `PL` | `PL` changes only at an external up-break |
| R7 | Invalidation | close beyond `PL` → CH; then `C` / `F` take over; reset clears all | as §4 / §5 |
| R8 | Wick vs close | wick beyond `PL` (close inside, at, exactly equal, 0.01 beyond) | `sweep`, `close_at_level`, `close_at_level`, CH |
| R9 | No look-ahead | classify on data truncated after **every** bar equals the full run up to the cut (events, levels, reasons) | 100 % equal on synthetic and ≥ 30 real days per timeframe |
| R10 | Level timing | a level chosen at a close is not used on that bar; a swing confirmed at the CH close can become `F` | as §7 |
| R11 | Deterministic replay | two full runs and the resumable live path, including late gap fill and a revised bar | byte-identical rows |
| R12 | Independent oracle | a second implementation written only from this document (not from the production code) | 100 % agreement on all events of all timeframes over the full XAU history; any difference is a spec defect to resolve before acceptance |
| R13 | Gaps and warm-up | invalid bar inside a leg / inside a transition; first 2 trend breaks after a reset | reset clears all; protection starts at the first singleton trend |
| R14 | Real pinned cases | §8.1 and §8.2 (after the replay confirms the starting state) | exactly the tabled sequence |
| R15 | Downstream isolation | with 0.3 served beside 0.1 / 0.2 | regime-0.3, modules, zone-0.1, Stage A, P4 / P6 ledgers and the 0.1 artifact byte-identical to before |
| R16 | Downstream candidate differences (report, not pass/fail) | re-run Stage A / module candidate generation **in a sandbox** with 0.3 as the reference | report per timeframe: candidates added / removed / changed, with examples, for the owner review |
| R17 | Explanation completeness | every event row | all §6 fields present; `reason` sentence regenerable from the row alone |
| R18 | Owner review of real days | ≥ 10 replay days per timeframe (1M–15M), both instruments, reviewed in the existing review register | owner verdict per sampled event (correct / minor / wrong); acceptance threshold set by the owner (D-11) |

**Success is not "fewer markers".** Acceptance requires R1–R15 and R17 to pass, R12 to agree 100 %, R16 to be reviewed, and
R18 to meet the owner's threshold. Marker counts are reported as context only.

---

## 10 · Compatibility and migration

1. struct-0.1 stays authoritative and byte-identical (code, artifact `mtf_regime-0.3_struct-0.1_e05527ad0a0e.json`,
   MySQL rows). struct-0.2 stays as built.
2. struct-0.3 would be a **separate module** (as struct-0.2 is), served beside the others under its own key
   (e.g. `events_v3`), selectable in the viewer's Structure selector, **default unchanged** (struct-0.1).
3. Regime, Stage A, trade modules, zones and existing event records are not changed. R15 enforces it.
4. Status remains *experimental* until the owner accepts it after R18. Promotion into `structure.py`, and so into regime,
   modules, zones and Stage A, is a further, separate decision with its own full replay comparison (as struct-0.2 §7.6).
5. Two-meaning risk (as struct-0.2 §6): while markers come from 0.3 and regime from 0.1, the viewer must keep naming the
   version on every structure display.

---

## 11 · Open decisions (register)

| # | Decision | Options | Recommendation | Trade-off |
|---|---|---|---|---|
| **D-1** | Protected-level selection | P1 lowest confirmed swing in the leg (pending if none) · **P2 lowest bar low of the leg** · P3 newest swing · P4 impulse origin | **P2** | P2 is always defined and matches the accepted CH-origin rule; it needs the §1.1 wording amendment ("a fixed closed-bar extreme may be a reference"). P1 keeps pure swings but can disable CH. |
| **D-2** | Leg span | **broken level's pivot bar … break bar** · since the last opposite external event | **pivot … break** | the narrower leg is "the move that broke the level"; the wider one drifts to the impulse start (P4's weakness) |
| **D-3** | External continuation level | **highest confirmed swing high since the last up-break (rising only)** · unconfirmed leg extreme | **confirmed, rising only** | the unconfirmed variant prints BOS on every bar of a rally |
| **D-4** | Warm-up | **keep struct-0.1 state-set rules until the first singleton trend** · start protected at the first break | **keep** | keeps compatibility and avoids guessing a trend from one break |
| **D-5** | Can a higher swing low replace `PL` without a BOS? | **no** · yes (trailing protection) | **no** | trailing would bring back "newest swing" behaviour by another door |
| **D-6** | Inside transitions | **struct-0.2 boundaries unchanged** · re-specify | **unchanged** | already decided (O-1, O-2) and built |
| **D-7** | Break buffer | **0 (record margin only)** · k × ATR · fixed points | **0 now, margins recorded; decide a buffer later on R18 evidence** | §8 shows margins of 0.04–0.16 pts on external events; a buffer is the next lever, but deciding it before seeing margin distributions would be guessing |
| **D-8** | Does a failed external break revert the state? | **no** · yes | **no** | reverting re-creates the flip-flop |
| **D-9** | Terminology | **keep CH / MSS / BOS meanings** · adopt textbook "MSS = shift" | **keep** | any change is a separate owner decision; the analyst card explains the meaning in words |
| **D-10** | External wick label | **`sweep`** · keep `attempt` for all | **`sweep`** | lets the analyst say "liquidity taken at the protected low" without guessing the tier |
| **D-11** | Acceptance threshold for R18 | owner sets, e.g. ≥ 90 % correct, 0 wrong on external events | owner | — |
| **D-12** | Version name / base | **`struct-0.3` = struct-0.2 + protected swings** · a fork of struct-0.1 | **struct-0.3 on 0.2** | reuses the accepted transition rules |
| **D-13** | Scope | **1M, 3M, 5M, 15M; both instruments** · add 1H / 4H | **1M–15M, both** | higher timeframes stay in regime until promotion |
| **D-14** | Internal significance (ATR m = 2.75) | **keep as display** · retune | **keep** | out of scope here |

---

## 12 · Recommendation: the minimum the owner must approve before any implementation

1. **Reopen O-4** (Option B was deferred on 2026-10-27) and approve struct-0.3 as an *experimental* version beside 0.1 / 0.2 (D-12).
2. **D-1: protected selection = P2** (leg low of the breaking leg), with the §1.1 amendment.
3. **D-2 + D-3: the leg and the external continuation level** as recommended.
4. **D-4, D-5, D-8: keep warm-up, no trailing replacement, no revert on failed breaks.**
5. **D-7: no buffer yet, margins recorded.** Revisit with the R18 evidence.

D-6, D-9, D-10, D-13 and D-14 can be accepted as recommended in one line. D-11 is needed before acceptance, not before
the build. Nothing is built until these are approved.
