# 101 · Auto trading: the development rule and the performance record

**Binding for every strategy that is, or will be, traded by Sentinel** (owner, 30 Nov 2026):

> "Create a proper documentation of auto trading rule development, so that every strategy's auto trading must follow
> the rules while development. What we record today for every live strategy must continue — backtest, paper trade,
> live test. Live test is now manual, One-click and Auto. I want to compare how all of them perform: what deviates,
> what is the reason, what we learn, change and optimise. It must answer reporting, learning and optimisation."

Read with: **doc 114 (who does what on NSE, MCX and crypto; built or only agreed)**, doc 81 (create / live / retire / delete), doc 49 (tracking: backtest · paper · real), doc 76 (sessions),
doc 66 (setup tag), doc 98 (auto trade panel), doc 99 (execution), memory `feedback-auto-trade-as-tested`,
`strategy-lifecycle`, `strategy-research-lessons`.

---

## 1 · The rules (short)

1. **As tested, always.** An automated strategy trades with its own entry, exit, filters and tested window. Nothing
   on the panel may add, remove or change a strategy rule (doc 99 §17). Sentinel only adds **safety** checks (data,
   spread, spike, chasing, margin, daily loss, streak, open trades, one idea one risk, max quantity).
2. **One record chain, never broken.** Every setup a strategy fires is recorded once, under one **setup key**, and
   followed through every track it reaches: backtest → paper → DRY decision → your manual trade / One-click / Auto.
   Nothing is deleted; a new version starts its own record beside the old one.
3. **Every track is measured the same way** (same R, same fees, same session table, same health checks), so tracks
   can be compared line by line.
4. **Every deviation has a reason code** (§5). "Unknown" is itself a finding to fix.
5. **Learning is written down** (§7), dated, with its evidence and the decision taken.
6. **Optimise execution freely, never the strategy.** Changing an entry, exit, filter or window = a **new version**
   through the full lifecycle (research → backtest with a sealed holdout → paper …). Execution (order type, sizing,
   safety thresholds, speed) may be tuned within the rules of §8.
7. **The owner decides** every step up (stage promotion), every new version, and every retirement. Steps down
   (demotion) are automatic when a trigger fires (§9).

---

## 2 · The stages of one strategy × market × wallet

| # | Stage | What happens | Who acts | Record |
|---|---|---|---|---|
| 0 | Plan | rule in plain words, owner OK | — | doc NN |
| 1 | Research | dev / validation / sealed holdout, random-direction control, fees first | — | research folder (doc 81) |
| 2 | Library + live engine | frozen version, engine with parity, registry `since`, baseline, session table | — | registry, baseline |
| 3 | **Paper** | the live engine on live candles; Telegram cards | nobody trades | tracker "paper" |
| 4 | **Manual** | you trade from the card (Left / Took, setup tag) | you | journal, `opened_by` = hand |
| 5 | **DRY** | the auto job checks every setup and logs the exact order it would send | nobody | auto log (`would_send` / `skip` + every gate) |
| 6 | **One-click** | ▶ Place on the card + your PIN; Sentinel sends, protects, follows (**a real order, also while the master switch says DRY**) | you approve, Sentinel executes | journal `opened_by` = one_click, intents |
| 7 | **Auto** | Sentinel sends with no question (locked until §9 allows) | Sentinel | journal `opened_by` = auto, intents |

Stages 3–6 run **at the same time** for the same setups: paper always records, DRY always decides, and the trade is
taken by hand or by One-click. That is what makes them comparable on identical setups.

**Automation readiness** (before stage 5 for any strategy), each item checked in the strategy doc:

| Item | Where |
|---|---|
| Registry `entry`: `market` or `limit`; `window` if the rule has a tested window | `strategies/registry.json`, session catalog `strategy_windows` |
| The engine's ready event carries entry, SL, target or `trail`, side, setup key | alerts state + `protect.core.setups` |
| A trailing rule exposes its own trail stop per setup key (`trail_stop`) | the engine's state (trail job style A follows it) |
| One card per setup (doc 86), Left / Took | alerts |
| Baseline + session table built for the market | tracker |
| Max quantity per market × wallet agreed (owner) | `RuleCatalog::QTY_CEILING` + panel |
| Tests for the engine's events and the auto path | `tests/` |

---

## 3 · What is measured — facts only (owner 30 Nov 2026: "no decoration, facts based on data")

Three questions, each answered by one number from data that already exists. Nothing is shown before it has enough
trades to mean something: **fewer than 20 trades → "too early (n = …)"**, never a verdict.

| Question | The number | From |
|---|---|---|
| **1 · Is the market still behaving like the backtest?** | paper vs backtest: win %, R per trade, drawdown inside the bands | tracker health (doc 49 §4) — already built |
| **2 · What does execution cost?** | on the **same setups**: real R − paper R per trade, split by **how** the trade was taken (hand · One-click · Auto); with the parts: entry slippage, exit difference, fees | journal (`opened_by`) linked to paper (doc 49 linking) |
| **3 · Which setups were not traded, and why?** | every paper setup with no real trade, with its reason (§5) and what it did on paper (R) — summed per reason | paper + auto log + offers + decisions (Left) |

Question 3 also answers what each safety check costs or saves: the paper R of the setups it blocked.

The tracks behind these numbers: **backtest** and **paper** (doc 49), **real** (journal, `opened_by` = null hand /
`one_click` / `auto`), and the auto job's own records (DRY log, offers, intents) used only to explain question 3.
DRY, One-click and Auto get **separate full statistics only once a strategy × market has ≥ 20 automated trades**
(deferred until then; see §10).

---

## 4 · How to read the gaps

| Gap | Means | Act when |
|---|---|---|
| Backtest → paper (Q1) | **the market** changed, or the backtest flattered the rule | health alert → learning entry → owner decides (research a new version, or retire) |
| Paper → real (Q2) | **execution**: slippage, late or missed entries, exits off the rule, costs | ≥ 20 trades and real R below paper R beyond noise → fix execution (§8) |
| Missed setups (Q3) | discipline and safety checks | a reason above 20 % of setups, or a check whose blocked setups made money on paper over ≥ 20 → learning entry |
| hand vs One-click (Q2 split) | **does automation help?** | only compared at ≥ 20 trades each |

---

## 5 · Reasons for a missed setup

Worked out from the records, never typed by hand; one main reason per setup.

| Reason | From |
|---|---|
| `check:<name>` — a safety check blocked it | auto log |
| `outside_window` — outside the strategy's tested window | auto log |
| `offer_expired` — ▶ Place not tapped in time | offers |
| `refused:<why>` — refused at the PIN (live-price checks, lease, STOP, mode) | offers |
| `not_filled` — a limit never filled | intents |
| `left` — you chose Left (your note shown) | decisions |
| `not_automated` — no One-click cell for it and no hand trade | registry / panel |
| `unknown` — none of the above → a task | — |

---

## 6 · Reporting

| When | Where | Shows |
|---|---|---|
| Each trade | the strategy's own card | decided, placed, filled, closed, or why not |
| Weekly / monthly / quarterly | the review (doc 60) | per strategy × market: Q1 · Q2 · Q3 with n, then three lines — **What deviated · Why · What we do** |
| Any time | `/strategies?id=…` (the existing page) | the "real trades vs the rule" table with a **how** column, the real − paper R line, and the missed-setups list |

---

## 7 · The learning log

Each strategy has `docs/AiBot/TradeGenomeSentinel/strategy_library/entries/<id>/LEARNINGS.md`: append-only, dated, never rewritten (the TODO rule).

```
## 2026-11-30 · crude · One-click
Observation: first One-click FVG trade; limit filled at 83.65, SL hit at 84.32 (−1.03 R), same as paper.
Evidence: 1 trade (too early).
Reason codes: —
Decision: none; keep collecting (≥ 20 trades before judging).
```

An entry is written when: a health check turns watch / alert, a reason code passes 20 % of a track's setups, a stage
changes, an incident happens, or the owner decides something.

---

## 8 · Optimisation: what may change, and how

| Kind | Examples | How |
|---|---|---|
| **Execution** (allowed, no new version) | market vs IOC vs resting limit where the strategy allows it, slippage cap, size method, a safety threshold, PIN flow speed, offer time | owner decision on the panel or a small code change; measured on Q2 (real − paper R); one change at a time; before/after compared on ≥ 20 trades |
| **Strategy** (new version only) | entry rule, exit, target, trail, filter, tested window, sessions dropped | doc 81: research branch → backtest with a sealed holdout + random control → owner yes → new version with its own baseline and record; the old version's record stays |
| **Never** | tuning a rule on live results alone; changing several things at once; reading the holdout twice | — |

Rules from `strategy-research-lessons` apply to every strategy change: fees first, same-risk random control,
islands, walk-forward, replicate on other markets.

---

## 9 · Promotion and demotion

| Step | Needs (all) | Decided by |
|---|---|---|
| Paper → DRY | automation readiness §2 | owner |
| DRY → One-click | ≥ 1 week of DRY, the gate log read, no `unknown` | owner |
| One-click → Auto | the strategy **passed its holdout**; ≥ 20 One-click trades; Q2 (real − paper R) inside the noise; no incident in the last 20; owner yes on the machine | owner (doc 98 §8) |

**Automatic demotion** (one step down, owner told): a health **alert** on paper or on the strategy's real track; an
`unprotected` or `lost` incident; the daily loss stop hit twice in a week; the live engine's settings differ from the
version's. Never automatic upward.

Automatic demotion is deferred with the full statistics (§10); until then the owner steps a cell down. Today (30 Nov 2026): EMA5 failed its holdout (memory `ema5-status`), so EMA5 can never reach Auto as it stands; a new
version would have to pass first.

---

## 10 · Status: built vs to build (trimmed 30 Nov 2026: facts first)

| Part | Status |
|---|---|
| Q1 backtest vs paper (health, sessions) | built (doc 49, 76) |
| DRY log, offers, intents, reconciler, lease | built (doc 99) |
| **101a** journal `opened_by`: null = hand · `one_click` · `auto` | built + deployed 30 Nov 2026 |
| **101b** strategy page: **how** column on real trades + real − paper R on the same setups (Q2) | built + deployed 30 Nov 2026 |
| **101c** strategy page: missed setups with their reason and paper R, summed per reason (Q3) | built + deployed 30 Nov 2026 |
| **101d** weekly review: Q1 · Q2 · Q3 with n + What deviated · Why · What we do | built + deployed 30 Nov 2026 |
| LEARNINGS.md per strategy | started 30 Nov |
| Full separate statistics for DRY / One-click / Auto; automatic step-down | **deferred** until a strategy × market has ≥ 20 automated trades |
