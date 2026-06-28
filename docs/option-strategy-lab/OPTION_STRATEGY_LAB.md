# Option Strategy Lab — Design of Record (design only, no code)

> A **separate** authoring + validation surface for **multi-leg options strategies**
> (Stockmonk / Opstra / Sensibull-class), distinct from the equity/directional
> **Strategy Lab** (`docs/strategy-lab/STRATEGY_BUILDER.md`). Same product philosophy
> — pre-register, validate against reality, keep it descriptive — different engine,
> different data, different domain. **No code yet.** Reference UI: `./ref.png`.
>
> **STATUS: design v0.1 — PAUSED 2026-06-28.** Decisions §8 are locked (below); the build is
> parked while we finish the equity Strategy Lab (`/admin/lab`). Resume at **P0 · Payoff
> Visualiser** when picked up.

---

## 0 · Why this is its own lab (the separation decision, 2026-06-28)

The equity Strategy Lab models **one directional position in a single instrument's
OHLC candles** (entry at close, price stop/target). Options strategies are a different
universe:

- a **basket of legs** (CE/PE × Buy/Sell × strike × expiry × lots), not one position;
- **strike selection is a rule** ("ATM−100", "20Δ call", "closest 30-premium"), not a
  fixed instrument;
- **P&L is option P&L** (theta/vega/delta, not just underlying move);
- **expiry & rolling** are first-class;
- the payoff is a **curve**, not a line.

Forcing this into the directional state-machine would corrupt both. So: a sibling lab,
sharing only the *spine* (pre-registration → backtest/forward-test → verdict → ledger)
and the option-chain warehouse (MD-2). The two never share an engine.

---

## 1 · The reference model (`ref.png`) — annotated

The reference is a **time-based intraday leg builder**. Its anatomy (what we adopt):

**Add-a-leg row:** Index · Segment (Fut/Opt) · Option Type (Call/Put) · Action
(Buy/Sell) · Strike · Lots · Expiry (Weekly/Monthly).

**Strike-selection modes (the heart of it):**
- **ATM Point** — `ATM`, `ATM±n` points (the ref's `ATM-100`, `ATM+200`).
- **ATM Percent** — offset as % of spot.
- **Closest Premium (CP)** — the strike whose LTP is nearest a target premium.
- **CP by Straddle Premium (SP)** — premium target expressed as a fraction of the ATM
  straddle. *(Delta-based selection is NOT in the reference — see §4 / §7.)*

**Per-leg automation:** Target Profit (₹/%), (Trailing) Stop Loss, Move SL to Cost,
Wait & Trade, Re-Entry / Re-Execute, per-leg Square-off.

**Basket-level:** Spot-vs-Futures as ATM ref; Square-off One Leg vs All Legs; Range
Breakout entry; **Entry Time / Exit Time** (e.g. 09:20 → 15:15); Same-Day vs BTST/STBT.

This is the **MVP shape** of our builder. Note it is **time-driven** (enter 09:20, exit
15:15) — simpler than the owner's RSI-flip strategy, which is **signal-driven + delta
strikes + position-flipping + weekly roll** (a later, harder tier — see §8).

---

## 2 · What we're actually building (scope in one line)

> A leg-based **options strategy builder** + a **payoff/Greeks visualiser** + a
> **validator** that runs the strategy three ways — **backtest** (history),
> **forward-test** (live paper), and (later) **live** — all reading the MD-2 chain
> warehouse, all descriptive, all pre-registered.

---

## 3 · The data reality — what decides everything (read first)

The Option Strategy Lab can only do what MD-2 (`docs/MD-2_OPTION_CHAIN_WAREHOUSE.md`)
has captured. The hard facts:

| Capability needs… | Have it? | Source / gap |
|---|---|---|
| Per-strike CE/PE **LTP, OI, volume** | ✅ | `option_chain_strikes` |
| **Nearest-expiry** chain | ✅ | warehouse is nearest-expiry, auto-roll |
| **Next / far expiry** chain (for rolls, calendars) | ❌ | only nearest is captured |
| **Greeks / delta / IV** | ❌ | not stored — must be **derived** (BS from LTP) §7 |
| **EOD daily history (~1y)** | ✅ | bhavcopy backfill (NSE/BSE); MCX forward-only |
| **Intraday 5-min history** | ⚠️ thin | accrues forward only; continuity = MSC Gate-0, unsolved |
| `OptionChainHistory::series()` per-day read model | ✅ | already powers PCR/max-pain backtests |

**The three consequences:**

1. **EOD / positional backtests are feasible *now*** on ~1y of nearest-expiry daily
   data (enter at close, exit at close/expiry). Strike modes ATM-offset and
   closest-premium work directly off stored LTP.
2. **Intraday backtests** (09:20 entry, trailing SL, the ref's core) are **data-blocked**
   until continuous 5-min capture exists — they accrue forward from capture-on.
3. **Forward-test / live paper is the strongest near-term play** (feed-first): build
   legs off the live chain, mark-to-market forward, manage SL/target/roll. No history
   required.

→ **Recommended sequencing follows the data: visualiser + EOD backtest first, forward-test
next, intraday backtest when the warehouse has earned it.**

---

## 4 · Proposed domain (new bounded context `app/Domain/OptionStrategy/`)

Sketch (names provisional):

```
OptionStrategy (DTO/model)   name, underlying, expiryRule (weekly|monthly|nearest),
                             entry (time|signal|breakout), exit (time|signal|expiry),
                             legs[], basketRules (squareOff, reentry, slToCost…)
OptionLeg                    side(buy|sell), right(CE|PE), lots,
                             strikeRule (AtmPoint|AtmPct|ClosestPremium|StraddlePct|Delta),
                             perLeg (targetProfit, stopLoss, trail, moveSlToCost)
StrikeResolver               strikeRule + a chain snapshot → a concrete strike
ChainSnapshot                one capture's strikes (reuse MD-2 read models)
GreeksEngine (§7)            LTP + spot + t + r → IV → delta/theta/vega/gamma
PayoffEngine                 legs + chain → payoff curve, breakevens, max P/L, net greeks
OptionBacktestRunner         strategy + historical captures → trades + P&L + verdict
OptionForwardTest            strategy + live captures → paper position tracked forward
```

Reuse from MD-2: `OptionChainAnalytics`, `OptionChainHistory`, `ChainMath`, the
captures/strikes tables. **Do not** re-capture or duplicate chain data.

---

## 5 · Three run modes (the validation spine, options-flavoured)

- **Visualise** (no time axis) — pick legs against the *current* chain → payoff curve,
  breakevens, max profit/loss, net delta/theta/vega, margin estimate. Pure, instant,
  shippable first. This alone is a real product (a payoff calculator).
- **Backtest** — replay historical captures: at each entry point resolve strikes from
  that day's chain, open the basket, mark forward through captures, apply per-leg
  SL/target/exit, close at exit/expiry, roll if configured. **EOD granularity now**,
  intraday later.
- **Forward-test / live** — same loop but driven by live captures going forward; records
  a paper basket as evidence (ties into the existing forward-test ledger philosophy).

All three emit the same trade/verdict shapes so the ledger + Thesis-vs-Reality reads
identically (descriptive, evidence-gated — the forbidden-vocabulary guards apply).

---

## 6 · Greeks / delta layer (§7 detail) — the one genuinely new computation

The warehouse has **no delta**, but the owner's strategy (and any delta-based selection)
needs it. Plan: a `GreeksEngine` that, per strike, inverts Black-Scholes to get **implied
vol from the stored LTP** (spot = `future_ref`, t = time-to-expiry, r = config rate),
then computes delta/theta/vega/gamma. This makes "20Δ call" resolvable and unlocks the
payoff visualiser's net-greeks. It's approximate (European BS on Indian weeklies, no
dividend/borrow nuance) and must be labelled as **derived/estimated**, never quoted as
broker truth. Validate against a known chain before trusting it.

---

## 7 · Phase plan (proposed — sequenced to the data, §3)

- **P0 · Payoff Visualiser** — leg builder UI (the `ref.png` add-leg row) + `PayoffEngine`
  + `GreeksEngine` against the **live** chain. Ship a real payoff/greeks calculator. No
  history needed. *Highest value-per-effort; de-risks the leg + strike + greeks model.*
- **P1 · EOD Backtest** — `StrikeResolver` (ATM-offset + closest-premium first) +
  `OptionBacktestRunner` over bhavcopy daily history; positional strategies (enter→expiry).
  Verdict + ledger wired.
- **P2 · Forward-test (paper)** — record a live basket, mark-to-market forward, manage
  SL/target/roll; evidence into the ledger. Feed-first, no history dependency.
- **P3 · Delta strikes + signal/flip lifecycle** — delta-based selection, indicator-driven
  entries (RSI etc.), position-flipping, weekly auto-roll → **the owner's RSI strategy
  becomes expressible.** Gated on the GreeksEngine (P0) + signal plumbing.
- **P4 · Intraday backtest** — when MD-2 has continuous 5-min history (MSC Gate-0),
  enable time-based intraday entries/exits + trailing SL at 5-min resolution.

The owner's "Nifty RSI 10/3 15m, sell 20Δ / buy 10Δ, flip on 60↔40, weekly roll" strategy
lands at **P3** (P0–P2 build the machinery it needs).

---

## 8 · Locked decisions (walked through with owner, 2026-06-28)

1. **First deliverable = P0 Payoff Visualiser.** Shippable on the live chain (no history);
   forces the three reused primitives (leg model, strike resolver, greeks engine); validates
   greeks instantly against a live chain.
2. **Greeks = build a BS engine, derive IV from stored LTP, label "estimated".** Spot =
   `future_ref`, t = time-to-expiry, r = config rate. Used for **strike selection + display
   only** — P&L always marks with **actual stored LTP**, never model price, which lowers the
   accuracy bar. Guards: clamp, flag low-confidence near expiry (0–1 DTE), validate delta vs a
   known broker/NSE chain before trusting it.
3. **Backtest = EOD/positional first** (1y bhavcopy, unblocked). **Honest caveat:** the owner's
   15-min-closing-basis RSI strategy needs *intraday* option history to *backtest* (→ P4), but
   can be **forward-tested (paper, live)** at P2/P3. So for that strategy the path is
   **forward-test first, historical backtest later.**
4. **Launch underlyings = NIFTY + BANKNIFTY** (NIFTY alone for P0). MCX deferred (different
   specs + historical backfill blocked by Akamai).
5. **UI = dedicated dark surface at `/admin/option-lab`,** payoff-curve-centric, desktop-first,
   **server-rendered SVG** payoff curve (no JS-charting dep, Livewire-safe — as the OI history charts).
6. **Margin = omit precise SPAN in v1.** Show net premium, max profit, **max loss (defined
   risk)**, breakevens, net greeks (all exact from the payoff). Approximate margin can come later.

---

## 9 · Non-goals (v1)

- No live order placement / broker execution (paper + analysis only).
- No multi-expiry structures (calendars/diagonals) until far-expiry capture exists.
- No American-style / dividend-adjusted greeks nuance.
- No mobile optimisation (desktop-first, like the OI terminal).
- No LLM commentary (rule-based/descriptive only, consistent with the rest of TradeGenome).

---

## 10 · Relationship to existing work

- **Builds on:** MD-2 (chain warehouse + read models), MD-3 (OI terminal, dark-UI pattern),
  marketdataarchitecture.md (the seam-first market-data north star).
- **Sibling of:** the equity Strategy Lab — shares the pre-registration/verdict/ledger
  *philosophy* and forbidden-vocabulary discipline, **not** the engine.
- **Reference:** `./ref.png` (Stockmonk-style intraday leg builder).
