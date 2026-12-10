---
name: nifty-into-sentinel
description: "Project: NIFTY LIVE as a chart 4 Dec 2026 (doc 103 steps 1-7 done; BTC/ETH viewers paused for memory); NEXT gate report → alerts, Mon 7 Dec auction change"
metadata:
  type: project
---

**10 Dec 2026 — Higher-timeframe context panel empty on NIFTY (owner).** Two causes: (1) the 1D series
(data/daily.py) used gold's 18:00 New York day for every market → no NIFTY day ever whole; FIXED: day open/close from
the active calendar (`Calendar.trading_day_open`), test in test_sentinel_daily.py. (2) 4H / 1H "unknown": days before
7 Dec miss 15:20–15:29 minutes (SmartAPI's settled history ends 15:14, Fyers live minutes partly kept; `market:dataset
status` NIFTY 361/375), so the strict runs break every 1–3 days and ATR(14) / structure never warm up. Whole days from
7 Dec: 1H fills in days, 4H ~16 Dec, 1D ~end Dec — unless the owner decides how the old closing minutes are treated
(same open question as BANKNIFTY in TODO 2026-12-09).

Owner 2 Dec 2026: "nifty first" (BANK NIFTY after), industry standard = bar-by-bar compute before adding load.
Plan of record: docs/api-work/14 P5 + doc 96; hand-over in docs/task.md "Next, in order".

**LIVE 4 Dec 2026 (e124d52f): NIFTY chart on 8780 /s/nifty/ (viewer from 1 Jan 2025, minutes from instrument_bars,
NSE calendar); BTC / ETH stage "paused" (owner: T40 swaps; back after 16→32 GB RAM). NEXT: gate report, then level / zone
alerts; Mon 7 Dec auction 15:30-15:40 + F&O to 15:45; Feed Guard flag for a Fyers 15:29.**

**STATUS 4 Dec 2026 — the plan is doc 103 (docs/AiBot/TradeGenomeSentinel/103_NIFTY_LIVE_MARKET_PLAN.md), owner "make it
live as gold".** Steps 1-4 DONE: (1) calendar abstraction data/calendars.py, (2) NseCalendar + D-N1 calendar backfill,
(3) doc 96 speed-ups proven exact under NSE, (4) identity contracts/venues/nse.json + profile `nifty` (gold x 6.12) +
registry row `"stage": "building"` (nothing that runs markets sees it), (5) live/db_feed.py: history + DbFeed from
instrument_bars (arrival = created_at, broker per live minute). NEXT: 6 viewer service sentinel@viewer-nifty on 8780
(measure T40 CPU/RAM first), 7 go live = flip stage to live + wire like the others (test_every_market_is_wired_the_same),
chart only; alerts after a gate report. Before go-live: Feed Guard flag when the 15:29 minute came from Fyers; check
Mon 7 Dec (auction moves to 15:30-15:40, index F&O to 15:45) and adjust config/sessions.json.

1. DONE + LIVE 2 Dec: one market registry `config/markets.json` + `bots/tradegenome_sentinel/markets.py` (every module
   reads it; golden test `test_sentinel_markets_registry.py`). New market = registry row + venue contract + profile.
2. NEXT, in parallel: (A) doc 96 bar by bar B1 zones+setups → B2 entry zones → B3 liquidity+structure → B4 bias rest,
   each proven equal to the full rebuild (slow tests `--slow` are the proof); (B) NSE prep with no CPU cost: venue
   contract (tick 0.05, lot history 50→25→75→65 by contract, index + front future), NSE calendar (9:15–15:30, holidays,
   muhurat, Closing Auction Session since 3 Aug 2026: 15:15–15:30 is an indicative auction price), gate report.
   FOUND 2 Dec (do not redo): Laravel already OWNS NSE identity (`instruments`: tick, lot_size per contract, expiry)
   and the trading calendar (`trading_calendar`, TradingCalendar service; NSE_IDX only from 25 May 2026). So NO
   `contracts/venues/nse.json` for Sentinel (it would duplicate Laravel, SC-1); Sentinel's NIFTY profile must READ
   identity + calendar from Laravel (doc 14 P5 "profile from identity").
   OWNER DECISIONS 2 Dec 2026: D-N1 = backfill the NSE calendar back to Aug 2021 FROM THE DATA (a day with an NSE
   bhavcopy file / NIFTY option rows + NIFTY 1M bars is a trading day; session times from the bars), written through
   Laravel's TradingCalendar. D-N2 = EXTEND Laravel's BhavcopyBackfillService to keep EVERY expiry (not only the
   nearest) in the option-chain warehouse, then load Aug 2021 → today and keep it daily. BUILT 2 Dec (config
   all_expiries=NIFTY, NSE legacy-format fallback before Jan 2024). The files in ~/work/nifty-rsi-backtest/data/bhav
   are filtered, own-format copies: Laravel's parsers cannot read them, so the backfill downloads from NSE again.
   ORDER (owner): Track A B1 first, Track B after / beside it.
   STATUS 3 Dec: B1a + B1c (rejections) + B1d (setups) LIVE, exact (live checks all identical): zones per market per
   minute 6-12.5 s → 1.9-4.4 s, setups → 0.15-0.4 s. B3a (trading_day cache) + B3b (regime-0.2 resumable) LIVE:
   facts+regime 5.6-10.6 → 4.9-8.5 s. B3c (liquidity lifecycle memo) LIVE 4 Dec: facts+regime 4.7-7.0 s, all live
   checks identical. doc 96 B1 + B3 DONE. NEXT (owner to choose): B2 entry zones, or NIFTY prep (D-N1 calendar, then
   the NIFTY viewer in shadow — measure T40 CPU/RAM first). D-N2 DONE + LIVE: NIFTY bhavcopy every expiry Aug 2021 → now
   (1,317 days, 24,752 captures, 1.18 M strikes) in option_chain_captures source=bhavcopy, kept daily. D-N1 calendar
   backfill NOT started (8 days have option files but no NIFTY 1M bars: check them there).
   SCOPE (owner 2 Dec): option backfill = NIFTY index options ONLY (every strike, CE+PE, every weekly + monthly
   expiry); no BANKNIFTY / FINNIFTY / NIFTY futures for now. Source: NSE F&O bhavcopy archive (old format to early
   Jul 2024, UDiFF after; Laravel's UdiffFoBhavcopy parses UDiFF only, so the old format needs a parser).
3. NIFTY viewer in SHADOW (charts only) once B1+B2 are proven and the T40 has CPU/RAM; then alerts.
4. Strategies only via doc 81 per market. The Nifty 1h RSI credit-spread study (about break-even after costs, all
   2021–2026 data already seen) sits outside the repo in `~/work/nifty-rsi-backtest` → move to `exp/nifty-rsi-spread`.

Data: NIFTY index 1M in instrument_bars from 20 Aug 2021; NSE option EOD prices from the NSE bhavcopy archive (not
stored in the repo yet); intraday NIFTY chains in option_chain_captures from Jun 2026. Related: [[strategy-research-lessons]].

India VIX (6 Dec 2026): onboarded via MarketOnboardService (SmartAPI 'INDIA VIX' name needed a space-insensitive match),
1-min policy 91, backfill to 5 years running on weeknights (SmartAPI timed out on Sunday). ~67 MB for 5 years of 1-min.
