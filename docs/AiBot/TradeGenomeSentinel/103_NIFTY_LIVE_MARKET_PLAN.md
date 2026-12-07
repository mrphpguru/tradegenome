# 103 · NIFTY as a live Sentinel market (like gold)

Status: **plan, owner-approved direction (4 Dec 2026: "make it live as gold"; "follow your recommendation and industry
standard")**. Implements doc 14 P5 and doc 96's goal (room for NIFTY). Memory: `nifty-into-sentinel`.

## 1 · What "live like gold" means

| | First release | Later |
|---|---|---|
| Live chart page `/s/nifty/` (all timeframes, replay, saved days), bias / regime, structure, zones, liquidity, setups | yes | |
| Home page, phone link, Feed Guard watch | yes | |
| Telegram alerts on levels / zones | after a clean data-quality (gate) report, a few days | yes |
| Strategy alerts (EMA5, FVG…) | none: gold's edges are not NIFTY's; each strategy via doc 81 | per strategy |
| One-click / auto trading | no: needs Kotak order placement + SEBI retail-algo check | owner decision |

## 2 · The finding that shapes the build: bar alignment

Sentinel aligns every bar to UTC clock boundaries (`data/bars.bucket_open`, epoch-aligned; 19 modules use it). That
matches gold. For NSE (IST = UTC+5:30) it would give a 1H bar 08:30–09:30 IST holding only 09:15–09:30, then
09:30–10:30…; 30M and 4H are off too (only 15M lines up). Kite / TradingView anchor NSE intraday bars to the session
open: 09:15–10:15 … 14:15–15:15, then 15:15–15:30. A chart that disagrees with Kite misleads the trader.

## 3 · Decisions (industry standard; owner delegated 4 Dec)

| # | Decision | Why |
|---|---|---|
| N1 | **One calendar object per market** (`Calendar`: closed, trading_day, session open/close, next trading day, bar anchor), the way exchange-calendar libraries model exchanges. Each viewer process is one market (doc 31 principle 4), so the process sets its market's calendar once at start; a module that serves several markets switches it in a scoped block (the existing `definition.active()` pattern). Modules keep calling `sessions.closed(...)` etc., which ask the active calendar. | Smallest blast radius on 17 modules; gold stays byte-identical (its calendar is today's code). Explicit calendar parameters can follow module by module later. |
| N2 | **NSE bars anchored to the session open (09:15 IST)**: 1H = 09:15–10:15 … 15:15–15:30 (short last bar); 30M / 4H likewise from 09:15; 15M is the same either way. Gold keeps epoch alignment. The calendar owns `bucket_open`. | Matches Kite / TradingView, what the trader reads. |
| N3 | **Trading days and hours from Laravel's `trading_calendar`** (the authority per date: holidays, special / muhurat sessions), catalog `config/sessions.json` `nse` (09:15–15:30) as the default; **D-N1 backfills it to Aug 2021 from the data** (bhavcopy days + NIFTY 1M bars; the 8 days with option files but no bars are examined there). Sentinel reads it from MySQL at start and refreshes daily. | One owner (Laravel), no second calendar. |
| N4 | **Closing Auction Session (from 3 Aug 2026)**: 15:15–15:30 minutes are kept as NSE publishes them (official index values), part of the session; the chart marks the window. Strategy research decides per rule whether to use them. | Data stays exact; no silent removal. |
| N5 | **Index for the chart and facts; front-month future beside it** for volume / OI (doc 14 D3). Tick 0.05. Gold's point values scaled by NIFTY's measured volatility ratio (as silver ÷32.4, crude ÷20.2). | Same method as the other markets. |
| N6 | **Live data**: NIFTY 1M from `instrument_bars` (Laravel writes it every minute; SmartAPI / Fyers / Kotak, no vendor mixing). No CoinDCX feed worker. | One store (doc 14 P3). |

## 4 · Build steps (each proven before the next; gold identical at every step)

1. **Calendar abstraction** — DONE 4 Dec (`data/calendars.py`; 584 engine tests unchanged).  `Calendar` interface; `CmeCalendar` = today's `data/sessions.py` (moved, not changed); the
   session functions and `bucket_open` ask the active calendar; default CME. Proof: every existing test + the slow
   real-history suite unchanged; the per-hour caches keyed by calendar too.
2. **NseCalendar** — DONE 4 Dec (data/nse_calendar.py; D-N1 backfill run: 1,317 trading days, 83 holidays, 8 special
   sessions; closing-auction era 3 Aug-6 Dec 2026; real NIFTY bars start at Kite's times). Was planned as:  catalog hours + Laravel `trading_calendar` days (special sessions), session-anchored bucket_open,
   closing-auction window. D-N1 backfill (Laravel side) to Aug 2021. Tests on real NSE days: holidays, muhurat,
   special Saturdays, DST irrelevance, the 1H 09:15 anchor; NIFTY 1M bars aggregate to Kite's bars.
3. **Reuse assumptions** — DONE 4 Dec (tests/test_sentinel_nse_reuse.py: zones, rejections, live series, liquidity
   memo and regime scanners exact under NSE; zone caches keyed by calendar). Was planned as:  B1/B3 rely on "every bar fits a 4H epoch block"; for NSE the block is the trading day
   (no bar crosses it). Generalise the cut to the calendar's block; prove identical for gold.
4. **NIFTY identity + profile** — DONE 4 Dec: contracts/venues/nse.json (index NSE:NIFTY:INDEX, future root
   NSE:NIFTY:FUT, tick 0.05, INR); profile `nifty` (gold x 6.12 = measured median ATR(5M) NIFTY 21.51 / gold 3.514,
   1 Apr-10 Oct 2026; stop buffer 3.05, pool floor 1.20, slippage 0/0.60/1.55/3.05, min room 61.20; history from
   20 Aug 2021 09:15 IST; development to 31 Jul 2026, sealed after; fee 0, the index is not traded); registry row
   `nifty` (port 8780, slug nifty) with `"stage": "building"`: markets.all() / CLI / viewers / feed watch / home /
   alerts do not see it until step 7 flips it to live (tests/test_sentinel_nifty_profile.py). Was planned as: from Laravel `instruments` (index + front future), registry row `nifty`
   (`config/markets.json`), profile units by volatility ratio, history start Aug 2021.
5. **Live reader** — DONE 4 Dec: live/db_feed.py. History = instrument_bars from the profile start to today's midnight
   IST (dataset identity rows + sha256, per-day broker counts; real DB: 486,896 minutes in 7.9 s, 554 MB peak). Live =
   DbFeed, a LiveFeed whose poll reads instrument_bars every 15 s (30-min overlap, whole-day re-read every ~10 min for
   holes Laravel fills late); first copy wins, revisions counted; each live minute keeps Laravel's created_at as its
   arrival and its broker. Stale only after 5 min (Laravel writes NIFTY in ~2-min batches: arrival median 107 s, p95
   160 s after the open). LiveFeed's poll / stale timings became fields (gold unchanged: 10 s / 3 min). Viewer wiring =
   step 6. Was planned as: NIFTY minutes from `instrument_bars` for the viewer (archive + live), arrival times recorded.
6. **Viewer service** — DONE 4 Dec: viewer/state.py MarketState reads an NSE market from instrument_bars (window
   profile.viewer_from = 1 Jan 2025), live = DbFeed; viewer/server.py sets the NSE calendar from trading_calendar at
   start. MEASURED: the T40 already swapped 3.8 GB; a trial NIFTY viewer stalled from swapping. OWNER 4 Dec: BTC / ETH
   stage "paused" (no viewer / feed watch / page; price alerts, SL, close, trail, auto, decisions, archive, account
   sync keep them; store.MARKETS = every synced market, store.VIEWERS / markets.viewers() = viewer callers only).
   Was planned as: `sentinel@viewer-nifty`, app map slug `nifty`, Feed Guard / feed watch entry — all from the
   registry. Measure T40 CPU / RAM (a viewer ~1–1.5 GB) before enabling.
7. **Go live** — DONE 4 Dec (e124d52f): registry live, sentinel@viewer-nifty enabled on 8780 (/s/nifty/),
   viewer-btc / viewer-eth disabled, Feed Guard, home and alerts restarted. Chart only. NEXT: gate report after a few
   days (bars vs Kite, 15:29 source, holes), then level / zone alerts; Mon 7 Dec NSE auction 15:30-15:40 + index F&O to
   15:45 (calendar era); Feed Guard flag for a Fyers 15:29; BTC / ETH viewers back after a RAM upgrade (16 → 32 GB).
   Was planned as: (chart, no alerts) → gate report → level / zone alerts.

## 4b · Found while building step 2 (4 Dec 2026)

- The calendar keeper wrote every NSE trading day from 24 Nov as a HOLIDAY (its today-check ran after 15:30, when
  Fyers says CLOSED). Fixed (judge only inside the session; bars beat status) and the 7 rows repaired.
- NIFTY 1M pre-open minutes (09:00-09:08) are stored since 14 Jul 2026: closed in the NSE calendar, never in a bar.
- 3 Aug - 6 Dec 2026 the index minutes 15:15-15:19 (closing auction order entry) are missing from SmartAPI on most
  days: a dated session era makes that window a break (config/sessions.json markets.nse.session_eras).
- **From 7 Dec 2026 NSE moves the auction to 15:30-15:40 and index F&O trade to 15:45** — check Monday's data and the
  front future's hours (doc 103 N5) then.
- Bars are mixed SmartAPI / Fyers minute by minute in instrument_bars: owner 4 Dec = keep doc 18 (live failover,
  labelled; research reads the canonical series). MEASURED 4 Dec (instrument_bars_raw, 26 Nov-3 Dec, 2,166 common
  minutes): NIFTY Fyers is NOT equivalent to SmartAPI — OHLC identical on 98.1 % (open 98.2 %, high / close 99.8 %, low
  99.6 %); intraday differences are a different first tick (< 2.5 points), BUT at 15:29 Fyers misses the closing-auction
  price: 30 Nov SmartAPI 26,150.55 (= NSE's official close) vs Fyers 25,971.55 (-179), 3 Dec -35.1. So Fyers stays a
  live fallback only; backtests treat Fyers-only minutes as gaps. TO DO before NIFTY goes live: the Feed Guard flags a
  day whose 15:29 minute came from Fyers (the official close is then wrong in daily bars, PDH / PDL, regime).
- MEASURED 4 Dec (step 5): about a quarter of NIFTY's live minutes come from Fyers every day since 25 Nov (67-160 a day;
  today 67 of 291). The nightly settle stores SmartAPI's final copy in instrument_bars_raw for ~92 % of them, but the
  canonical row stays Fyers; only 6 of ~550 differ, mostly 15:29. Recommended fix at the source (owner to decide):
  the settle replaces a canonical minute from a non-equivalent standby with the primary's settled copy (doc 18 D1),
  which also fixes the 15:29 close for daily bars; the Feed Guard flag stays for the live day.
  OWNER YES 4 Dec → BUILT (d36adea3): BarWriter::promote + market:dataset settle promotes, `promote` repairs a day;
  config marketdata.dataset.promote_from = [fyers]. Live preview (read-only): 26 Nov-3 Dec 9,328 Fyers minutes (all
  NSE / MCX / BSE instruments) have SmartAPI's settled copy, 1,361 with a different price. Fyers minutes before 26 Nov
  (Aug-Nov, ~2-7 k a day) have no settled SmartAPI copy (raw store started 26 Nov) and stay Fyers, labelled.
  DEPLOYED 4 Dec 14:17 IST (live 9a824278, config:cache) and REPAIRED 26 Nov-3 Dec: 9,328 minutes promoted (price or
  volume restated on 6,452), 0 left. NIFTY Fyers minutes now 3-9 a day (minutes SmartAPI's own final data lacks too,
  e.g. 2 Dec 15:29 = Fyers 25,670.00): the Feed Guard 15:29 flag is still needed. From tonight the settle does it.

## 5 · One calendar, one writer (owner question, 4 Dec)

The NSE calendar exists once: MySQL `trading_calendar` (dates, open / close, special flag) + `config/sessions.json`
default hours. Only Laravel writes it (bootstrapper for history, calendar keeper daily); Laravel and Sentinel both read
it. Sentinel's NseCalendar holds no calendar of its own: it loads the table at start, refreshes daily, and refuses to
start a NIFTY viewer if it cannot (never guesses). Later: move gold's CME calendar (today in data/sessions.py +
definition.py) into the same table, so every market has one calendar system.

Not in this plan: strategies on NIFTY (doc 81), Kotak trading, BANK NIFTY (after NIFTY, same path).

## Session settings on NSE (owner 7 Dec 2026: "in NIFTY session settings not working")
The chart's Sessions settings showed the FX set (kill zones, Asian high / low, London / New York) and did nothing on
NIFTY. On an exchange market they are now the exchange's own, from the one session catalog (config/sessions.json
`indian.nse`, no hard-coded times): **Session backgrounds** (pre-open 09:00–09:15, opening hour 09:15–10:15, mid-day
10:15–14:30, closing 14:30–15:30), **Session & day boundary lines** (open 09:15 and close 15:30 solid with the day,
the inner sessions dashed), **Opening range** (first 15 minutes and first hour high / low, from the 15M candles, from
when it is known to the close), **Previous day high / low / close** (PDH / PDL / PDC on the day), **Session labels**.
Levels are drawn for the clock's trading day only. Kill zones / Asian range are hidden on NSE; the legend lists NSE's
times and today's levels. Settings are kept per market. The ribbon says "opens today / tomorrow 09:15" when it is.
Checked by tests/e2e/story_journeys.cjs J6 (each toggle changes the chart, kept after a reload; phone + laptop).

