# 77 · Live chart history, weekend candles and small updates (ld-0.1)

Status: **built 16 Nov 2026**. The owner asked "why only few chart", then "sentinel says below EMA200, CoinDCX says
above". Then: "do 1 to 3" and "an option in settings to include Sat and Sun, but by default exclude them, like
TradingView OANDA". Display only. Nothing here changes a fact, a label, an alert or a rule.

## What was wrong

- **Few candles on Monday.** Live mode showed the last 24 **clock** hours plus each timeframe's look-back. On a Monday
  morning most of those hours were the weekend, when spot gold is closed. 15M showed about 90 candles: Friday plus a
  few hours of Monday.
- **EMA200 differs from CoinDCX.** This was not a bug. CoinDCX trades 24/7, so its EMA uses Saturday and Sunday
  candles. Sentinel uses market-hours candles. On 16 Nov the weekend fell to about 3,777:
  - CoinDCX 15M EMA200 (weekend included): 3,864.37
  - Sentinel (weekend left out): 3,921.40
  - TradingView OANDA XAUUSD (no weekend): 3,914.83. This agrees with Sentinel; the gap is the OANDA spot price vs the
    CoinDCX perp price.

## 1 · Live windows count market hours

`live/source.py::market_start`: a Live window of 24 h (plus a timeframe's look-back) now means 24 h **of open market**.
The closed windows are the weekend, the daily break and the listed closed days. A Monday morning therefore reaches back
into Friday, and a Wednesday window is 25 h of clock time (one daily break). The steps are quarter hours, so only the
step cut by "now" is approximate, by at most 15 minutes.

## 2 · Older candles when you scroll left

`GET /api/live/older?tf=15M&before=<epoch s>&n=500&hours=market|all`. Near the chart's left edge (Live), the page asks
for the next 500 older candles of the shown timeframe. Derived timeframes such as 30M ask for their source timeframe. The
page puts them in front, and the view stays on the same candles.

- They are candles only. No facts or labels come with them.
- It stops at the start of the history (`more: false`).
- Candles that slide out of the Live window as time passes stay on the chart, so a scrolled-back chart has no gap.

## 3 · Small 5-second updates (ld-0.1)

`viewer/live_delta.py` + `viewer/static/livedelta.js`. The page loads the full Live view once. Each 5 s poll then
sends `have=<token>` and gets back only what changed:
- new candles
- the forming candle
- changed facts
- new label rows

The server keeps the last 48 views it sent. An unknown token (after a restart, or an evicted view) gets the full view
again. The page also takes a full view every 10 minutes as a self-check. Tests apply every patch in Python and in the
page's JavaScript and check the result equals the server's view exactly.

The full view was about 1.4 MB of JSON, or about 220 KB gzipped, every 5 s. The server had to compress it on every
poll. An old page (no `have`) still gets the plain view.

## Candle options (chart ⚙ menu)

**Owner rule (16 Nov 2026): OANDA style is the default.** The owner follows OANDA for analysis but trades on CoinDCX, so
there are two options. Both are **off by default**.

| ⚙ Chart | Candles | `hours=` |
|---|---|---|
| both off (default) | market hours only: no weekend, daily break or holiday, like TradingView OANDA | `market` |
| **Include Sat & Sun (CoinDCX weekend)** | plus the Saturday and Sunday candles; the daily break and holidays stay out | `weekend` |
| **Include holidays & daily break (all CoinDCX candles)** | every CoinDCX candle 24/7, matching CoinDCX exactly. It holds the weekend too, so the first box shows ticked | `all` |

Winter times in India (New York on standard time; an hour earlier from mid-March to early November):
- weekend: Saturday 03:30 to Monday 04:30
- daily break: Monday to Thursday, 03:30 to 04:30
- holiday: a listed closed trading day. Today that is Good Friday, `definition.CLOSED_TRADING_DAYS`.

**The options affect:**
- Live chart candles
- scroll-back candles
- the fixed timeframe EMA (`/api/fema?...&hours=`)
- the normal EMA, which follows the candles drawn

**They do not affect:**
- facts, regime / structure labels, zones and Telegram alerts (EMA buy, EMA5, FVG and others). These always use
  market hours. Changing that would be a rule change and a new version: owner decision.
- replay days. These stay on market hours, and so does their fixed EMA.

The Live window is counted in market hours in every mode, so the extra candles add to it.

The choice is saved in this browser. A phone and the PC each keep their own.

A candle is built only from complete minutes, as session candles are. A bucket with a missing minute is left out and
nothing is filled.

On 16 Nov (gold, 15M EMA200): 3,910.58 market hours vs 3,864.43 with all CoinDCX candles. CoinDCX's own chart read
3,864.37.

## Candle-close countdown (owner 7 Dec 2026: "15 mins box goes like 14 13 12"; "no mockup, just do it")
**Placement (owner 7 Dec 10:05, "no new row, keep the header compact"):** the status chip (phone; a "⏱" pill on wide
screens where the chip is not shown) carries the NEXT close — the first chosen timeframe above the one in view (viewing
15M → 1H; 1H → 4H or the Day), else the Day; any chosen close inside its last minute takes over in seconds and amber
("15M 0:45"). It replaces the chip's clock, so the chip keeps its width. Tap it: a popover with every chosen close
(time and time left); tap outside closes it. NSE closed: the chip says "opens 09:15". The viewed timeframe's countdown
sits on the price scale under the live price. Whole minutes (14m, 13m …), "2h 05m" above an hour. Boundaries are the chart's own candles: NSE from the 09:15 session open (1H closes
10:15 … 15:15, the last at 15:30; 4H at 13:15 and 15:30; Day at 15:30), CoinDCX on UTC (1H at :30 IST, 4H at 01:30 /
05:30 / 09:30 … IST) and the Day = the chart's 1D candle, the CME trading day (doc 72: 17:00 New York, 02:30 / 03:30
IST), not 05:30. Defaults NIFTY 15M · 1H · Day, CoinDCX markets 15M · 1H · 4H · Day; ⚙ → Candle countdown, kept per
market. Hidden while NSE is closed; Replay counts on the replay clock. No sound or Telegram. app.js candleClose /
countdownTick; checked by tests/e2e/story_journeys.cjs J7.

**Same chart on every market (owner 7 Dec 2026, "keep UI/UX the same"):** on a phone (checked at 360 and 400 px) the
header is one row on every market, live and replay: market ▾ · status chip (short countdown "1H 57m", "1D 4h23") ·
icons with their counts on the corner. The bias strip always shows (no labels yet → it says so, the session part
stays). The footer line shows the position, else a live setup, else the two nearest levels (NSE: opening range and
previous day; CoinDCX: levels and the Asian range), never empty. tests/e2e/story_journeys.cjs J8 checks all five markets.

