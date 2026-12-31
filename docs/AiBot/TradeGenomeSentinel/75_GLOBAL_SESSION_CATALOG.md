# 75 · One session catalog for Sentinel and TradeGenome

Status: **built 13 Nov 2026** (catalog version `sess-1.1`).

Owner: "create a global session management so that everywhere we use and maintain consistency in sentinel and
tradegenome"; then "in Indian market session defines otherway, NSE fix and MCX fix".

## Why

Four ideas were all called "session" and were defined in eight places:
- market hours (CME rules in code; NSE/MCX partly in the database, partly hard-coded);
- world sessions (the chart used local city time; the Strategies page and library used fixed UTC hours, ignoring
  daylight saving);
- the FVG strategy's IST blocks;
- two unnamed day boundaries.

The same trade could be "London" on one page and "New York" on another.

## The file and its readers

`config/sessions.json` is the only definition. Three readers give the same answers:

| Reader | For |
|---|---|
| `bots/tradegenome_sentinel/session_catalog.py` | Sentinel Python (tracker, library, FVG engine, CME calendar) |
| `/session-catalog.js` (served by the viewer) + `viewer/static/sessions.js` | The chart and the pages |
| `app/Domain/MarketData/Sessions/SessionCatalog.php` | TradeGenome (Laravel) |

`tests/test_sentinel_session_catalog.py` runs about 3,500 instants through all three, including every half hour around
the four 2026 daylight-saving changes, for world, NSE and MCX. They must agree exactly.

## Session sets (owner decisions, 13 Nov 2026)

`session_of(time, market)` returns exactly one session, from the market's set (`market_sets`):

| Set | Markets | Sessions (in order) |
|---|---|---|
| **world** (the standard) | CoinDCX gold, silver, crude, natural gas, BTC, ETH; anything unlisted | **Asia** (Tokyo 09–18) · **London** (08–17) · **LDN/NY overlap** · **NY** (08–17) · **After-hours**, each in its city's local time with daylight saving followed, Monday–Friday |
| **nse** | NSE, BSE, NFO | **Pre-open** 09:00–09:15 · **Opening** 09:15–10:15 · **Mid-day** 10:15–14:30 · **Closing** 14:30–15:30 IST · Closed |
| **mcx** | MCX | **India day** 09:00–13:30 · **Europe** 13:30–18:00 · **US evening** 18:00–close · Closed. The close is **23:30 IST while New York is on daylight saving time, 23:55 IST on standard time** |

**World partition rule:** the first of overlap → London → New York → Asia that is open, else after-hours. The kill zones
(London 07–10, NY 07–10 local) stay in the catalog for the chart, but are not session buckets.

## What else lives there

| Key | What |
|---|---|
| `days.analysis` | The analysis / CoinDCX day, 05:30 → 05:30 IST (the UTC day). |
| `days.cme` | The CME trading day of the 1D candle and PDH / PDL: 18:00 → 17:00 New York. |
| `markets.cme` | CoinDCX metals and energy hours: daily break 17:00–18:00 NY, weekend Fri 17:00 → Sun 18:00 NY. `data/sessions.py` reads its times from here, with values unchanged. |
| `markets.nse`, `markets.mcx` | Laravel's **default** hours (NSE 09:15–15:30; MCX 09:00 open, 23:30 stored close). The database trading calendar stays the authority per date. |
| `ist_blocks` | The four IST blocks, only so the FVG backtest rows made with them keep their labels (doc 58). Not a standard. |
| `strategy_windows.ngfvg_a` | FVG rule A's frozen tested window, 18:00–23:00 IST: part of the rule, not a session. |

## What changed in the code

**Sentinel:**
- `strategies/tracker.py` and `library/metrics.py` group by world session. Stored baselines keep their files; the page
  regroups their trades by the catalog when it loads.
- The Strategies page shows the new labels.
- `alerts/ngfvg.py` reads its tested window and IST blocks from the catalog, with offsets unchanged.
- `sessions.js` takes its windows from the catalog and adds `sessionOf()` and `sessionLabel()`.

**Laravel:** the hard-coded defaults in `ReasonBIdentityRegistrar`, `TradingCalendarBootstrapper`,
`MarketOnboardService` and `OptionGreeksCalculator` now come from `SessionCatalog`. One real change: **new MCX segments
default to a 09:00 open** (was 09:15), as MCX opens at 09:00.

## Changing a session

Edit `config/sessions.json` only, raise its `version`, and run `test_sentinel_session_catalog.py`. Then restart the
viewers and the alert loop (they read the file when they start), and reload PHP-FPM and the queue worker for Laravel.

## Next (doc 58 follow-up)

FVG after CHoCH (natural gas, crude):
- alerts for every session, tagged with its world session and marked inside or outside the tested window;
- the signal record;
- a by-session table of backtest vs paper vs live vs your trades.

All of it on this catalog.

## 17 Dec 2026 · Sessions for the strategy builder (BUILT 17 Dec, sess-1.2 `named`; SB-3 §4h): what we had, what we needed (owner: "we must have universal session management and builder must pull"; PROPOSAL, no code until the owner says "start building")

**What we have (this catalog, sess-1.1, and the calendars):**

| Area | Crypto / world (CoinDCX gold, silver, crude, gas, BTC, ETH) | India · NSE / BSE (NIFTY) | MCX |
|---|---|---|---|
| Analysis sessions | Asia (Tokyo 09–18), London 08–17, NY 08–17, LDN/NY overlap, after-hours, each in its own city time (DST right) | Pre-open, Opening hour 09:15–10:15, Mid-day, Closing (IST) | India day, Europe, US evening; close 23:30 / 23:55 IST following New York DST |
| Kill zones | London 07–10, NY 07–10 local | — | — |
| Trading day | `days.cme` 18:00 → 17:00 NY (1D candle, PDH / PDL); `days.analysis` 05:30 IST | NSE 09:15–15:30 | MCX 09:00 → close |
| Market open / closed | `markets.cme`: daily break 17–18 NY, weekend; CME holidays in `definition.py`; BTC / ETH 24/7 | Laravel `trading_calendar` + Sentinel `nse_calendar.py`: holidays, special sessions (Muhurat), auction-era breaks | Laravel `trading_calendar` (MCX from 8 Jul 2026) |
| Readers | Python `session_catalog.py`, chart `sessions.js` (shading, labels), Laravel `SessionCatalog.php`; one cross-language test | same | same |

**What the builder does today:** none of the above. A step's window is two clock times in ONE zone per rule (London, New
York, IST, Tokyo, UTC); days are a weekday list; holidays are skipped only because no candles exist. Live engines keep
their own frozen windows (Asia box 00:00–06:00 London, Asia sweep FVG, News bracket times from the news engine).

**What we need:**
1. **Named windows in this catalog** (one place, every reader): session opens as anchors in their own city time
   (Globex open 18:00 NY, Tokyo open 09:00 Tokyo, London open 08:00, NY open 08:00 and NY cash open 09:30, NSE 09:15,
   MCX 09:00) and ranges built from them: pre-Tokyo = Globex range (Globex open → Tokyo open), Tokyo / London / NY / NSE
   initial balance (first N minutes after the open, N a setting), pre-London (Tokyo close → London open), the sessions
   and kill zones above, previous trading day (per market's own day), previous session.
2. **Builder pulls them:** a step's "When" gets a third choice, "A session", listing only the windows of the chosen
   market's set (world for crypto / CoinDCX metals, NSE for NIFTY, MCX for MCX). The rule stores the window's name
   (additive to rule format v1); Sentinel's evaluator resolves it per date with `session_catalog.py`, so Tokyo vs New
   York daylight saving is always right (fixes the "one clock per rule" hour shift). Plain words: "Tokyo initial balance
   (09:00–10:00 Tokyo = 19:00–20:00 New York today)".
3. **Market calendar in every test:** a rule's days follow its market's calendar (holidays, special sessions, early
   closes, the CME break) through the one calendar owner per market, and the builder says so.
4. **Picture and chart draw the same sessions** (the chart's `sessions.js` shading; the rule picture labels them).
5. **AI drafts pick from the list:** the Gemini prompt gets the named windows, so "Globex range" or "initial balance" maps
   to a name instead of a guessed clock time.
6. **Not yet / never silently:** value area (VAH / VAL / POC) is a volume-profile piece, not a session; live engines'
   frozen windows move only with trade-for-trade parity and the owner's yes.

### Session ranges on the Sentinel chart (18 Dec 2026, owner "this session must be available in the Sentinel chart too, put it in the gear button under session")

- ⚙ Chart → Sessions → **Session ranges (high / low)**: a tick per named window of the market's set (world: Pre-Tokyo /
  Globex range, Tokyo / London / NY initial balance, London, NY, kill zones, NY cash, CME day; NSE: NSE day, NSE IB;
  MCX: MCX day, MCX IB). Kept per viewer (localStorage `sentinel.sessionOverlay[.market]`, `named`), off by default.
- `sessions.js` `namedWindow / namedResolve / namedRanges`: the same instances as `session_catalog.resolve` (Python) on
  winter and summer days (test `test_named_windows_match_python_resolve_and_ranges_are_causal`); high / low from the
  finest candles the page holds, closed by the clock only; a light box while the window runs (dashed lines while
  forming), then named lines ("Globex H 3704.48", "Tokyo IB L 3691.58") that run on with the market until the next
  instance starts, the name at the line's newest end. Named windows carry a `short` name for these labels.
- Checked live data 18 Dec: gold Globex 3704.48 / 3693.51 and Tokyo IB 3706.44 / 3691.58 on the chart = the builder's
  engine (`ir_eval.b_marks`) = raw candles.

### Later: session levels as liquidity (owner 18 Dec 2026, "we will do later")

Liquidity version lq-0.6 beside lq-0.5: every chosen named session's high / low becomes a buy-side / sell-side
liquidity fact once the session has ended, with the usual lifecycle; sessions only from this catalog. Plan and open
question in `docs/TODO.md` (18 Dec 2026 LATER lines). Volume profile levels (VAH / VAL / POC) are a separate piece.

## 25 Dec 2026 · sess-1.3

Named windows gain `ldn_ny` (London–New York overlap, the same window as `world.overlap`, by test) and `newyork_ib` (first hour from 08:00 New York; `ny_ib` stays the stock market's, 09:30). `pick` is gone: the builder's Session card lists every window by its catalog name (`SessionCatalog::sessionStarts`). A rule window may say `{session, part: 'after'}`: from the session's end to the end of the trading day.

31 Dec 2026: `ny_0830_1530` (New York 08:30–15:30, anchors `ny_0830` / `ny_1530`) for the owner's Asian-session gold rule: "mark the New York 8:30 to 3:30 high and low".
