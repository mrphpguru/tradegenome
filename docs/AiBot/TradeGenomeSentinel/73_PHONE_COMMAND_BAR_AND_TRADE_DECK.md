# 73 · Phone command bar, session clocks and the trade deck

Status: **built and live, 12–13 Nov 2026** (commits `fce3b888` … `155b64a9`).

Owner's words, in order:
- "Same things are coming multiple times… taking too much space."
- "Think as an architect… one-tap change."
- "Use the area under the chart from a trader's perspective… no repeated things."
- "Never compromise the chart area."

Display only: nothing on the page places, moves or cancels an order. Order actions go through the Telegram PIN flows
(docs 61 and 63).

## Owner rules

1. **Nothing is shown twice.** The header owns the clock, the feed, Live/Replay, the market, the bias and session line,
   today's P&L and the alert count. The trade deck never repeats any of them.
2. **The chart keeps its full height.** It is `max(340px, 100svh − 250px)` on a phone. The deck sits below it, a short
   scroll away (owner 13 Nov: "do not make the chart area smaller").
3. **The position card's buttons open Telegram (option A).** Tap START, then the PIN. The page itself never orders.

## 1 · Header (phone ≤ 760 px)

The header is one row in Live, with ☰ always on screen:

`GOLD ▾ · ● LIVE 13:12 ⚡ · 📒 +3.40 · 🔔 27 · ☰`

| Piece | What it does |
|---|---|
| **GOLD ▾** | Opens the market sheet: all 6 markets with price, change since today's open, your open position with its P&L, the bias meter, a one-tap link to each, and ⌂ Home. Uses `GET /api/markets`: this market's view in-process, the other five over HTTP with a 3 s timeout. |
| **● LIVE ⚡ chip** | Tap: Live ⇄ Replay. Dot = feed (green live, amber slow, red disconnected). ⚡ = live price stream; tap it for the 10 s feed. In Replay the chip reads `⏪ dd-mm`. |
| **Clock in the chip** | The last closed minute. Tap it to cycle IST → NY → LDN → UTC (remembered per device; IST shows no label). Press and hold for the sessions sheet. |
| **📒** | Today's closed P&L; the count is in the tooltip. Opens the trades drawer, which now also holds the day line. |
| **🔔** | Count of today's fired alerts; opens the alert list. |
| **☰** | Positions (all markets), Replay / back to Live, Home, feed details. A green dot means a position is open. |

**Removed from the phone header:** the REPLAY/LIVE pair, the day picker in Live, the feed / PRICE LIVE / "open" pills,
⌂, ◉ and the session line (the chart draws its own session bands).

**Second row:** timeframe tabs `1M … 4H 1D` (scrollable) · ✎ (drawing; 🔒 when locked) · 🔬/🎯 (Analysis ⇄ Trading
view) · ⚙ (chart settings, now including Active only / Full day and the Legend).

**Bias ribbon, all widths** (doc 72): `▼ strong down −70 · 1D↔ 4H▼ 1H▼ 30M▼ 15M▼ ▕██▁▏ │ Asia · 1h 18m left`.
- Tap the bias part to jump to Market context.
- Tap the session part to open the sessions sheet.
- The session part shows a running kill zone first, then the overlap, then the open session, then the next one to open.

## 2 · Sessions sheet (hold the clock; on a computer, click the time)

- **Now in every zone:** IST · NY · LDN · UTC · Tokyo.
- **Sessions:** NY, London, the LDN/NY overlap, Asia and the NY kill zone, each open or closed with a countdown and its
  IST hours.
- **Key times today, in IST and New York:** London open, NY open, NY kill zone, **CME daily close (the 1D candle
  close)** and CME reopen.
- **Next gold-moving news,** when one is due within 8 days (`GET /api/news/next`).
- **Implementation:** `sessions.js` (`hhmm`, `board`, `cme`, `headline`). Daylight saving follows the zone data;
  holidays are not applied (the sheet says so). Tests: `test_sentinel_clocks.py`.

## 3 · Trade deck (under the chart)

It has four states, with the higher one shown first:

| State | What it shows |
|---|---|
| **Candle selected** | The candle turns violet with a "selected" marker; the card has the same violet edge. Shows its window, OHLC, range against ATR(14) of its own timeframe, body % and wick %, and ✕ to clear. In a trade it sits **above** the position card. |
| **In a trade** (this market, Live) | The position card. |
| **Flat** | Stage A in one line: WAIT · ENTER (with entry / stop / target / R) · "No setup · stopped at <step>". Then the nearest active level above and below price, with distance in points and in ATR(15M); tap a level to select it. A news chip appears when news is due within 2 h. |
| **Replay** | The player (◀ ▶ ⏯ speed slider) comes first under the chart, then the deck. |

**Position card:**
- P&L in points, R, USD, ₹ and ROE, plus time in trade.
- An SL → TP bar with the entry mark and the price.
- SL / TP distance in points and in R; a missing SL shows in red.
- The active trail (`GET /api/deck`).
- **🛡 Move SL · 🎯 Target · ✖ Close** open `t.me/<bot>?start=<sl|tp|close>_<market>_<wallet>`. The listener runs the same
  PIN flow as the `/trades` buttons, from the owner's chat only.
- `/start trades` answers like `/trades`.
- It replaced the side panel's position line.

**Tools under the deck:**
- **＋ Alert here** opens presets: price ±½ ATR(15M), the nearest level above / below, the selected candle's high / low,
  or "Tap a price or zone on the chart".
  - In tap mode a bar on the chart says so (✕ Cancel).
  - A green note confirms a set alert ("🔔 Alert set · 3931.20 (above)"); a red note shows a refusal.
  - It uses the same `/api/alerts/add` as the alert drawer.
- **📏 Size** takes entry (the current price), a stop (typed, or quick fills from levels and the selected candle) and a
  risk in ₹ or USDT (remembered).
  - It gives the side, and the **quantity rounded down to CoinDCX's lot step**.
  - It also shows the risk at that size, the stop in ATR, the order value and 1R / 2R / 3R.
  - A warning appears below CoinDCX's minimums: min quantity, min notional, and the ₹612 refused on 07-11-2026.
  - The rules come from CoinDCX's public instrument API (`GET /api/instrument`, cached 6 h), for example gold 0.001,
    natgas 0.1, crude 0.01, BTC min 60 USDT.
  - Function `TV.size`; tests in `test_sentinel_trade_view.py`.

## 4 · Drawing on a phone

- **Finger input:** drawing uses pointer events (finger, mouse, pen). While a tool is active or a drawing is being
  placed / dragged, the chart does not pan, and a finger gets a wider hit area.
- **✎ position:** it sits in the timeframe row; the tools open along the top of the chart.
- **🔒 lock, on by default and remembered per device:**
  - Locked drawings cannot be selected, moved or resized; new ones can still be drawn.
  - On a phone a drawing is editable only while ✎ is open **and** unlocked, so scrolling never grabs a line.
- **Not done:** sharing drawings and the lock across devices on the T40 was proposed. The owner declined the new store
  file, and nothing was built.

## 5 · Fixes found on the way

| Fix | Detail |
|---|---|
| **Scale stretched to 5000 on load** | The fixed-timeframe EMA reused the first replay day's values for up to 15 s after the page switched to Live. The 15 s guard now applies only to small live top-ups, and points are shown only for the span actually fetched. |
| **CoinDCX position SL / TP missing** | A lot without its own order now falls back to the position's SL / TP ("position SL / TP"), as `/trades` already did. The chart draws CoinDCX's SL / TP unless the journal draws the same level. Test in `test_sentinel_account_lots.py`. |
| **`/api/markets` and `/api/news/next` never answered** | They were registered inside the `/api/live/…` branch. They are now in the main handler; a test guards the routing. |
| **1M / 3M rows always "stale"** | One build lag is allowed: 1M ≤ 2 min, 3M ≤ 3 min. The page and `stage_a_bias.tf_state` share the rule. |

## Endpoints added (viewer, read-only)

| Endpoint | Returns |
|---|---|
| `GET /api/markets` | Every market's price, change since today's open, open position and bias meter. |
| `GET /api/news/next` | The next tier-1 event for this market (8 days). |
| `GET /api/deck` | This market's active trail and the bot's @username (never the token). |
| `GET /api/instrument` | CoinDCX lot rules for both wallets. |
| `GET /api/live/bias`, `GET /api/live/record` | Doc 72. |

## Not built (owner's choice or later)

- The chart's time axis in NY / London / UTC (plan given 13 Nov; to follow the deck).
- Drawings shared across devices (declined, §4).
