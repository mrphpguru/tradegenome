# 101 · Auto trading: the development rule and the performance record

**Binding for every strategy that is, or will be, traded by Sentinel** (owner, 30 Nov 2026):

> "Create a proper documentation of auto trading rule development, so that every strategy's auto trading must follow
> the rules while development. What we record today for every live strategy must continue — backtest, paper trade,
> live test. Live test is now manual, One-click and Auto. I want to compare how all of them perform: what deviates,
> what is the reason, what we learn, change and optimise. It must answer reporting, learning and optimisation."

Read with: doc 81 (create / live / retire / delete), doc 49 (tracking: backtest · paper · real), doc 76 (sessions),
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
| 6 | **One-click** | ▶ Place on the card + your PIN; Sentinel sends, protects, follows | you approve, Sentinel executes | journal `opened_by` = one_click, intents |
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

## 3 · The tracks: what is recorded, from where, linked how

All tracks are per **strategy · version · market · wallet**, linked by the **setup key** (the engine's key for one
setup, e.g. `ngfvg|1796039100000`).

| Track | What | Source (one owner each) |
|---|---|---|
| **Backtest** | the live engine's code over stored history; dev / validation / holdout | `strategies/baselines/…` (doc 49) |
| **Paper** | the same code on live 1M candles, after the backtest ends | tracker (doc 49) |
| **DRY** | per setup and wallet: would send / skip, every gate with its number, the exact order and size | `storage/bot-sentinel/auto/log.jsonl` (hash-chained) |
| **Manual** | your trades, tagged with the setup (doc 66), Left / Took and notes (doc 60) | journal (`opened_by` null = hand) |
| **One-click** | offer → your PIN → entry → fill → SL → target / trail → close; refusals and expiries with the reason | `auto/offers.json`, `auto/intents.jsonl`, journal `opened_by` |
| **Auto** | the same without the PIN step | same |

For each track the same numbers, overall and by session (doc 76):

- setups fired · taken · not taken (with reason) · **take rate**
- trades · won % · average R · total R · worst drawdown R · longest losing run
- entry slippage (points and R vs the rule's entry) · exit slippage (vs the rule's SL / target)
- fees and funding (R) · result **after** costs
- time: signal → order (latency), order → fill, fill rate (limits), time in trade
- incidents: SL refused / exited / unprotected / lost / reconciled

---

## 4 · The comparison chain — what each gap means

```
Backtest ──(1)── Paper ──(2)── DRY ──(3)── One-click / Auto
                   └──────────(4)── Manual
```

| Gap | Measures | Typical causes (reason codes §5) |
|---|---|---|
| (1) Backtest → Paper | **the market** | regime change, overfit backtest, data differences |
| (2) Paper → DRY (would send) | **Sentinel's safety checks** | which gate skipped which setup, and what those skipped setups did on paper (cost or saving of each gate) |
| (3) DRY → One-click / Auto | **execution by Sentinel** | your PIN delay, offer expired, refused at the live price, slippage, limit not filled, exchange refusal |
| (4) Paper → Manual | **your execution** | skipped signals, late entry, own exit, size off the rule |
| One-click vs Manual | **does automation help?** | same setups, both measured against paper |

Health checks (doc 49 §4: confidence bands, drawdown, streak, frequency, stop size, last 20, slippage, result gap)
run on **every** track against the one before it. A gap inside the band is noise; outside is a deviation.

---

## 5 · Deviations and their reason codes

Every setup that did not become the expected trade, and every trade that ended differently from paper, gets **one
reason code** (more than one allowed, the first is the main one). Codes come from the records automatically where
possible; the rest from your Left reply notes.

| Code | Meaning | Recorded from |
|---|---|---|
| `gate:<name>` | a safety check blocked it (e.g. `gate:daily loss stop`) | auto log |
| `outside_window` | outside the strategy's tested window | auto log (`tested window`) |
| `offer_expired` | ▶ Place not tapped in time | offers |
| `refused:<why>` | refused at the PIN (checks at the live price, lease, STOP, mode) | offers note |
| `exchange_refused` | CoinDCX refused the entry / SL / target | intents |
| `not_filled` | a limit never filled (cancelled 05:30, SL side first) | intents |
| `slippage` | filled worse than the rule's entry by more than the band | intents vs signal |
| `exit_diff` | closed at a different price / time than paper (SL moved, manual close, trail) | journal vs paper |
| `manual_left:<note>` | you chose Left (your note) | decisions |
| `manual_late` / `manual_size` | your entry later / your size off the rule | journal link |
| `market_change` | paper outside the backtest band (gap 1) | tracker health |
| `data` | a feed / data fault touched it | Feed Guard incidents |
| `unknown` | nothing explains it → a task to find out | — |

---

## 6 · Reporting

One owner per report; Telegram stays a short conversation (memory `feedback-telegram-conversation-not-dashboard`),
the detail is on the web.

| When | Where | Answers |
|---|---|---|
| Each trade | the strategy's own card (doc 86 + 99 §7) | what was decided, placed, filled, closed, and why not |
| Daily | the one daily Telegram message (market + me + improve) | trades by track today, any deviation with its code |
| Weekly / monthly / quarterly | the review (doc 60) + `/strategies` | per strategy × market: the comparison table §3 for every track, the gaps §4, deviations counted by code, learning entries added, proposed changes |
| On demand | `/strategies?id=…` "Execution" tab | every setup in one row across all tracks (backtest · paper · DRY · manual · One-click · Auto), filterable by code |

The weekly report always ends with three plain lines: **What deviated · Why · What we do about it.**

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
| **Execution** (allowed, no new version) | market vs IOC vs resting limit where the strategy allows it, slippage cap, size method, a safety threshold, PIN flow speed, offer time | owner decision on the panel or a small code change; measured on gap (3); one change at a time; before/after compared on ≥ 20 trades |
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
| One-click → Auto | the strategy **passed its holdout**; ≥ 20 One-click trades; gap (3) inside the bands; no incident in the last 20; owner yes on the machine | owner (doc 98 §8) |

**Automatic demotion** (one step down, owner told): a health **alert** on paper or on the strategy's real track; an
`unprotected` or `lost` incident; the daily loss stop hit twice in a week; the live engine's settings differ from the
version's. Never automatic upward.

Today (30 Nov 2026): EMA5 failed its holdout (memory `ema5-status`), so EMA5 can never reach Auto as it stands; a new
version would have to pass first.

---

## 10 · Status: built today vs to build

| Part | Status |
|---|---|
| Backtest · paper · manual tracks, health checks, session tables | built (doc 49, 66, 76) |
| DRY log with every gate, offers, intents, reconciler, lease | built (doc 99 §12–18) |
| Journal `opened_by` | built, but One-click is stored as `sentinel_auto` — **to split**: `hand` (null) · `one_click` · `auto` |
| Tracker tracks for DRY / One-click / Auto with the same numbers as paper | **to build** |
| Reason codes recorded automatically (§5) | partly (gates, offers, intents); **to build**: one table across tracks |
| "Execution" tab on `/strategies` (every setup across all tracks) | **to build** |
| Weekly review extended with the comparison + "What deviated · Why · What we do" | **to build** |
| `LEARNINGS.md` per strategy | **to start** (first entries from today) |
| Automatic demotion triggers | **to build** |

The build order is in `docs/TODO.md` (item "doc 101").
