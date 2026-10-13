# TradeGenome Sentinel — Definitions `lq-0.3` (Good Friday closed, classified `thin_market`)

Version **`lq-0.3`**, approved by the owner on 2026-10-13. It resolves replay-review defect D-1
(`08_OBSERVER_REPLAY_REVIEW.md`) using option A: a closed window.

- **`lq-0.3` = `lq-0.2` plus one calendar amendment.** Everything else in `01_DEFINITIONS_LQ_0_2.md` is unchanged.
- **`lq-0.2` stays unchanged as the historical record.** Its snapshot `…_1a0025365383.json`, its dataset `1bc363b5ff5c` and its MySQL rows are untouched. The code still rebuilds it byte for byte when `lq-0.2` is selected, which is the default.

## 1 · The rule

**Closed trading days.** An explicitly listed trading day is closed as a whole: from 18:00 New York on the previous
calendar day to 17:00 New York on that day.

| Trading day | Classification | Closed window (New York) | UTC (EDT) |
|---|---|---|---|
| 2026-04-03 (Good Friday) | `thin_market` | Thu 2026-04-02 18:00 → Fri 2026-04-03 17:00 | Thu 22:00 → Fri 21:00 |

It joins the Thursday daily break (17:00–18:00) and the weekend (Fri 17:00 → Sun 18:00) into one continuous closure:
**Thu 2026-04-02 17:00 → Sun 2026-04-05 18:00 New York**.

- **The list is explicit.** Only 2026-04-03 is listed. No general holiday calendar is modelled. Other US holidays traded normally in this data (the review measured Presidents' Day at 73% of the median range), so they stay open.
- **Why this day:** a range of 11.38 against a 100.91 median, the only such day after the history cut. CME and London gold were closed.

## 2 · Consequences

The closure behaves exactly like the `lq-0.2` weekend under §0.2–§0.4, §1.1, §1.4 and §1.5. No new rule is introduced:

| Area | Behaviour |
|---|---|
| Session series | Buckets wholly inside the closure are omitted. Thursday continues straight into the Sunday reopen. The 4H buckets opening Thu 20:00 and Sun 20:00 UTC stay ordinary mixed entries (§0.3). |
| Swings / levels / pools | None can be anchored on Good Friday. A pivot whose 2 confirming entries fell inside it is now confirmed after the reopen. |
| Ages / expiry | Closed buckets do not age a fact. |
| PDH / PDL | Good Friday is not a trading day, so it has no PDH/PDL. **Monday 04-06's previous trading day is Thursday 04-02.** Thursday's PDH/PDL (4794.47 / 4557.60) expire at Monday's 17:00 New York close. |
| Taken / sweep / run | Only open-market minutes count. A level crossed only during Good Friday is taken at the first open-market minute after the reopen that is still beyond it, or not at all (§1.5). |
| Regime / ATR | Computed on the series without the closed buckets. ATR no longer includes the six near-flat Good Friday 4H bars, so later ATR values, and the pool tolerances that use them, differ exactly. |
| Decisions | No decision instant inside the closure (§3.3, `MARKET_CLOSED`). |

## 3 · Identity and versioning

- **New dataset.** The calendar is part of the dataset identity (DQ-1). `session_calendar.closed_trading_days = {"2026-04-03": "thin_market"}` and `definition = lq-0.3` give the new dataset **`ace688d457f7`**. The periods are unchanged (`ef5d6df58cda`).
- **Version-stamped fact IDs.** A fact's ID includes its definition, and the version is fixed when the fact is created, so an `lq-0.3` fact never shares an ID with an `lq-0.2` fact.
- **Implementation:**
  - `bots/tradegenome_sentinel/definition.py`: the version in force and its closed days.
  - `data/sessions.py`, `facts/model.py`, `data/gate_lq02.py` (identity), `observer.py` (`python -m … observer lq-0.3`) and `viewer/server.py` (`… viewer lq-0.3`).
- **Tests:** `tests/test_sentinel_lq03.py`.

## 4 · Gate

`storage/bot-sentinel/reports/lq-0.3/stage2_2_20261013_122852/gate.json`: **PASS**. DQ-1 to DQ-9 all pass, and
development, validation and holdout are each 0.00% unevaluable.
