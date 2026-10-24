# 33 · Journal trades in Sentinel: log, restore, replay, review

**Status:** implemented 2026-10-21 (working tree, uncommitted). Owner decisions below. The owner's gold trade of
2026-10-21 is **not saved yet**: its actual CoinDCX fees and its stop are still needed.

**Goal (owner):** record real CoinDCX trades in the TradeGenome journal (the main portal, for analysis), and two days
later open a trade from the journal → Sentinel restores the chart around it → replay the decision from before the entry
through the final exit → write the learning back against the same journal trade.

---

## 1. Owner decisions (2026-10-21)

| Topic | Decision |
|---|---|
| Account | **carol@tradegenome.test (id 14)** — the owner's journal account (owner, 2026-10-21; first alice id 12 was confirmed, then replaced by carol). |
| Currency | CoinDCX **USDT-margined** contract; P&L recorded in **USDT**. |
| Timestamps | Audit existing records first; present evidence and proposed corrections for approval (§4). **Nothing corrected.** |
| Strategy | **CoinDCX Gold — Discretionary** (carol: strategy 13, version 15) and **CoinDCX Natural Gas — Discretionary** (carol: strategy 14, version 16). The first gold strategy created on alice (strategy 12) is unused. |
| Fees | The **actual CoinDCX fee of each fill** — required, no default. |
| Stop time | Unknown; kept unknown — no timestamp invented. |
| Shape of a trade | **One journal execution per trade**: entry fill + every exit fill (partial exits) — not one entry per exit. |
| Sealed data | **Option A**: the live forward period is replayable for trade review and forward tracking, never used to fit a rule (§5). |
| Migration | Approved and run on the local dev MySQL (§2). |

## 2. Journal (Laravel) — what changed

- **Migration** `2026_10_21_120000_…` (additive, nullable; existing rows untouched):
  `currency` (USDT; null = legacy INR), `time_basis` ('utc' = verified UTC instants; null = legacy, unverified),
  `plan_recorded` ('after_trade' = logged after the fills: planned_at = the entry fill's time, the stop's time unknown).
- **Log a completed trade** — `/admin/executions/log` (button on the Executions page): strategy, symbol, market, side,
  currency, Live/Paper, stop (optional, for R), target (optional), the entry fill and every exit fill (time, quantity,
  price, **actual fee — required**, how it closed: exit / target order / stop order, order id). Times are typed in the
  trader's timezone and stored as UTC. Exits must be in time order and may not close more than the entry opened; exits
  that flatten the position close the trade, otherwise it stays open. One transaction:
  `ExecutionService::recordCompletedTrade` (plan + entry, partial exits, close; the orchestrator replays after each
  fill, so P&L and R come from the journal's own calculator).
- **Trade page**: times shown in the trader's timezone for verified-UTC trades (legacy rows exactly as before),
  "Realized P&L (USDT)", "Logged after the trade · stop time unknown", and **Analyze in Sentinel ↗**
  (`config/sentinel.php`: XAUUSDT → :8766, NATGASUSDT → :8768; offered only for verified-UTC trades).
- **Timestamp audit**: `php artisan executions:audit-timestamps [--user=] [--json=]` — read-only (§4).
- **Prefill from Sentinel**: `/admin/executions/log?symbol=&side=&at=&price=&stop=` (the viewer's "Log a trade here").

The owner's trade (one execution, three legs): BUY 0.50 @ 4123 12:18 IST · partial SELL 0.25 @ 4133 12:48 · SELL
0.25 @ 4143 14:18. Before costs: +7.50 USDT (+15 points on the average exit). Saved once the actual fees (3 fills) and
the stop (if any) are known.

## 3. Sentinel (viewer) — what changed

- **Read-only journal reader** `viewer/journal.py` (SELECT only): carol's trades of this viewer's market with
  `time_basis = utc`; endpoints `/api/journal/meta`, `/api/journal?date=`, `/api/journal/trade?id=`.
- **Analyze in Sentinel** → `?trade=<id>`: opens the trade's day on the entry timeframe, zoomed from before the entry to
  after the final exit, the clock at the final exit.
- **On the chart** (both views): your fills (`You BUY 0.5 @ 4123`, `You SELL …`), the position line with the green
  target zone and red stop zone, your entry / stop / target lines; every fill shown only once it happened at the clock.
- **Panel "Your trades · journal"**: the day's trades; for the selected one its fills (fee each), stop ("time set:
  unknown"), the journal result (USDT, R), **at the clock**: open quantity, realized and open P&L, best / worst move
  since entry (points and R, closed 1M candles); **replay jumps**: Before entry (−30 min), Entry, each partial exit,
  Final exit; **System at your entry**: the Stage A decision card computed from what was known at the entry minute
  (setup / wait / nothing to do, bias and reason); links **Write review in Journal ↗**, **Open in Journal ↗**;
  **Save chart image** (PNG for the journal's evidence).
- **Log a trade here ↗** (under the chart, after selecting a candle): opens the journal form prefilled.
- Step 4 (learning) is written in the journal's own review (execution notes / mistakes / lessons / emotions / setup /
  confidence, versioned review form, screenshots) — one record, no write access from the viewer.

## 4. Timestamp audit (read-only evidence; corrections need owner approval)

`executions:audit-timestamps`, judged per trade from the session hours (NSE 09:15–15:30, MCX 09:00–23:55 IST):

| User | Market · source | Trades | Finding | Proposed correction |
|---|---|---|---|---|
| 12 alice | nse · manual (1–4) | 4 | stored as IST wall-clock in a UTC column (12 of 12 fills inside the session only when read as IST) | subtract 5h30m from planned / opened / closed and every fill; mark `time_basis = utc` |
| 12 alice | nse · manual (54, 55) | 2 | consistent with UTC | mark `time_basis = utc` |
| 12 alice | nse · Kotak positions (28–52) | 25 | 09:15 / 15:30 session placeholders (the positions import has no fill times) | keep; mark as placeholders; real fill times unknown |
| 12 alice | other · manual (27) | 1 | no session hours to test | review by hand |
| 14 carol | nse · manual (5–8) | 4 | IST wall-clock | subtract 5h30m; mark utc |
| 14 carol | nse · manual (53, 56) | 2 | consistent with UTC | mark utc |
| 14 carol | mcx · manual (9–12) | 4 | inside the session either way | review by hand |
| 14 carol | nse · Kotak positions (57–69) | 13 | placeholders shifted +5h30m (converted twice: 14:45 / 21:00) | subtract 5h30m back to the placeholders |
| 16 eve | nse · manual (13–26) | 14 | IST wall-clock | subtract 5h30m; mark utc |

Cause (code): the manual forms (`OpenExecutionForm`, `CloseGroupForm`, `ExecutionActionTicket`) parse the typed local
time as UTC; the trade pages print stored values as-is; the analytics (calendar, periods) convert stored values from
UTC to the trader's timezone — so for those rows the calendar is 5h30m late. The new completed-trade form stores true
UTC and marks it. **Fixing the three old forms and correcting the rows above is one package for owner approval**
(each correction then re-runs the orchestrator replay so P&L / R stay consistent; executions 54/55/53/56 are already
correct and must not be shifted).

## 5. Sealed data — Option A

`instrument/profile.py` `forward_from`: gold **2026-10-10 11:44 UTC** (end of the gated dataset; holdout 17 Aug → here),
natural gas **2026-10-20 08:41 UTC** (start of its live recording; sealed 1 Aug → here). From `forward_from` on, data is
the live forward record: ez-0.1 replay is served (`ReplayDays(forward_from=…)`) and Stage A can be replayed for a
trade; it is never used to fit or tune a rule. Days between the development end and `forward_from` stay sealed. The
zone-0.1 analysis overlay keeps its own development scope.

## 6. Known limits

- **Summary pages** (cockpit, calendar, lab) still show ₹ and add P&L across markets; a USDT trade is counted there in
  its own units. Per-currency totals are a follow-up (R is currency-neutral).
- The portal's MFE / MAE uses its own market-data warehouse, which has no CoinDCX gold; Sentinel shows best / worst move.
- "Analyze in Sentinel" opens a local viewer: it works on the machine running Sentinel.
- A trade crossing UTC midnight (05:30 IST) opens on its entry day; the next day's part is one day forward.
- Unrelated: `ComputeExecutionExcursionActionTest::test_computes_and_persists_excursion_from_the_warehouse` fails in this
  working tree; it builds its own rows and does not use any code changed here.

## 8. Logging without leaving the chart (owner, 2026-10-21: A now, B next — both built)

**A · popup.** "Log a trade here ↗" opens the journal's completed-trade form in one reused popup window beside the
chart (prefilled from the selected candle), instead of a new tab.

**B · trade ticket (Live mode).** In "Your trades · journal": a new trade (strategy — the market's CoinDCX strategy is
preselected —, Live / Paper, quantity, price prefilled with the live price, stop, target, fee) with **▲ Buy / ▼ Sell**;
for the open trade **Exit ½ / Exit all / Exit qty** (as exit, target or stop). The fill time is the click.

- Path: page → viewer server `POST /api/journal/ticket/{open,fill}` → journal `internal/sentinel/*` with the shared key
  `X-Sentinel-Key` (`SENTINEL_JOURNAL_KEY`, in the two local, gitignored `.env` files; never in the browser or code),
  bound to one account (`SENTINEL_JOURNAL_USER_ID` = 14). The endpoint can only list that account's active strategies
  and open ticket trades, open a trade and add exit fills — through `TradeTicketService` → `ExecutionService`, the
  same plan / open / add-leg / close path and replay as every journal trade (USDT, `time_basis = utc`,
  `plan_recorded = at_entry`). Exits larger than the open quantity, out of order, in the future or for another
  account are refused.
- **Fee pending:** a fill sent without a fee has `trade_legs.fees_pending = true` (migration
  `2026_10_21_130000`), P&L "before fees"; the trade page shows **Fees pending · N fills** with a field per fill; the
  actual fee is saved and the orchestrator replays P&L / R. The viewer marks such fills "fee pending".
- Not exercised against the live journal from the browser (it would create a real trade); covered by the journal API
  tests and the viewer proxy tests. The first real ticket trade is the end-to-end check.

## 7. Tests

Trade ticket: `tests/Feature/Domain/Execution/SentinelTradeTicketTest.php` (4) and the viewer proxy tests in
`test_sentinel_journal_view.py` (8 in total); execution suites 65 passed, the same 1 unrelated failure; page suites 231
passed.


Laravel `tests/Feature/Domain/Execution/LogCompletedTradeTest.php` (10: one trade three legs, USDT P&L 7.10 and 1.42 R,
open trade, refused orders / oversize exits, IST → UTC, required fees, future time, other user's strategy, prefill,
SentinelLink + local time, pages render, audit read-only) — with the execution and Livewire execution suites 61 passed,
1 unrelated failure (§6). Sentinel `tests/test_sentinel_journal_view.py` (6: read-only reader, symbols, position,
excursion, jumps, markers, log link, wiring, Option A) and the page / live suites (334 passed). Browser check on natural
gas (test trade injected in the page only): fills, box, zones, panel, jumps, system at entry, no page errors.
