# 34 · Alerts (setups, price, zones, open trades, health) — 2026-10-24

Owner request: "we want alert machenisum in our system . simple user friendly". Owner decisions on the plan:
**Telegram too · setup alerts on natural gas 15M and gold 5M · one chime.**

## What alerts

| Kind | Fires when | Set by |
|---|---|---|
| **Setup** | a new Stage A setup passes the page's chain rule (stagea-0.2) on a switched-on entry timeframe | panel checkboxes (default: natural gas 15M, gold 5M) |
| **Price** | a 1M candle (forming included) reaches the level: `high ≥ level` above the price at creation, `low ≤ level` below | 🔔 Alert + click the chart, or type a price |
| **Zone** | a candle trades inside the zone after price was outside it | 🔔 Alert + click a zone box |
| **Trade** | one of your open journal trades: price comes within *near* of its recorded stop / target, reaches it, or open P&L reaches your loss / gain amount | "alert on my open trades" (default on); near = gold 1.00 / natural gas 0.005 points; P&L amounts off until set |
| **Key level** | price comes within *near* of an **untouched** PDH / PDL, EQ highs / lows or 4H level, before it is taken; once per level, market hours only | "Key levels" (default on); near = gold 2.00 / natural gas 0.010 points |
| **Health** | a feed is stale for 5 minutes in session / recovers; the daily backup fails | always on (supervisor, backup) |

Rules:
- **Facts, never instructions:** "reached", "entered", "setup · valid rejection at …"; nothing places an order.
- **Setup alerts are the tracker's records.** `research/stagea_forward.mjs` reads the page's own chain in headless
  Chrome every 60 s and records each new passing setup once. The alert is raised for the page's rule. A setup
  first seen more than 15 minutes after its close is recorded but not pushed.
- **One fire per move:**
  - a one-time alert (the default) is done once it fires;
  - an "every time" alert re-arms only after a completed candle closes back across the level (or fully outside the
    zone);
  - each completed candle is processed once (a per-alert cursor).
- **Session only (default on):** price and zone alerts are not checked while the market is closed.
- Starting the loop never alerts setups that were already recorded.

## Open-trade alerts (plan phase 3, 2026-10-24 evening)

Owner: "complete end to end alert management".
- **Source:** the open trades of the journal account (`viewer/journal.py`: carol, verified UTC times, this market's
  symbol; read-only SELECTs, every 10 s).
- **Position:** the open quantity is the entry and scale-in fills minus every exit fill. The entry is their
  quantity-weighted average.
- **Open P&L:** quantity × the price move, **before fees**. This matches the journal's realized P&L for CoinDCX USDT
  futures, e.g. #73: 0.3 × 4.86 = 1.458. It is shown truncated to 2 decimals.
- **Events:** near stop, stop reached, near target, target reached, open P&L at −loss, open P&L at +gain.
  - **Near** is the distance in price points (decision: price points, as the rest of the rulebook).
  - Each event fires **once per trade and level**. A stop or target changed in the journal is a new level and can
    fire again.
  - A level reached on the same candle as its "near" sends only the reached one.
  - The fill's own minute never counts: that candle holds prices from before the fill.
- **Around the clock:** trade alerts ignore "market hours only", because CoinDCX trades on weekends too and the
  position is real.
- **No stop or target recorded** (the trade ticket's stop / target are optional): only the P&L alerts apply. The
  panel says so for each such trade.
- If the journal is not reachable, this is logged once and shown in the panel. The other alerts carry on.
- Facts only: "price 4148.10 is 0.90 from your stop 4149.00". Never "close now". Nothing is changed in the journal.

## Key-level alerts (2026-10-24 evening)

Owner: "just want to get alert to take trade before event occur … do not want too many noise … keep simple".
- **One alert, before the event.** Nothing is sent for taken / swept / run.
- **Levels:**
  - the live chart's own liquidity facts (`facts/liquidity.py`): 1D PDH / PDL, EQ pools (any timeframe) and 4H
    levels;
  - 1H levels are left out, because there are too many;
  - "untouched" means no lifecycle event yet at the facts build's as-of time;
  - the viewer serves them (`GET /api/alerts/levels`), so an alert never disagrees with the chart.
- **Near:**
  - a buy-side level (above price) when a candle's high comes within *near* below it; a sell-side level when the
    low comes within *near* above it;
  - a candle that trades beyond the level is a take, not "before", and never alerts;
  - only the last 3 minutes' candles count, and only after the level was confirmed.
- **Once per level.** A level leaves the list for good once it is taken or expires.
- **Market hours only:** the levels are session facts.
- Message (a fact): `NATGAS 3.193 is 0.007 below 1D PDH 3.200 · untouched · 15:32 IST`.

## Managing alerts (the panel)

- **Edit (✎):** change the note and "every time" in place. A new price level makes a **new alert** in the same place
  in the list: new id, direction from the current price, counted from now. The old one's arming never carries over,
  and the history keeps what the old one did.
- **Pause / resume one alert (⏸ / ▶):** a paused alert is not checked and keeps its place.
- **Pause pushes for 30 min / 2 h, then Resume:** alerts are still checked, recorded and listed (marked "paused: not
  pushed"). Health alerts always push.
- **Send to:** Windows and Telegram can each be switched off per market. With both off, alerts are recorded only.
- **Send test:** one test alert through the switched-on channels.
- **Right-click the chart:** a one-line menu "🔔 Alert at <price>", or "on <zone>" over a zone box. A right-click on
  a drawing keeps the drawing's own menu.
- **History** stays append-only (`fired.jsonl`). Nothing deletes it.

## Where they arrive

- **Windows notification.** Clicking it opens the chart at that moment (`?date=…&at=…&tf=…`).
- **Telegram:**
  - set `SENTINEL_TELEGRAM_TOKEN` in the gitignored `bots/tradegenome_sentinel/.env`;
  - message the bot once;
  - run `python -m bots.tradegenome_sentinel.alerts telegram-setup`, which saves the chat id and sends a test.
  - Without the token, Telegram is "off" and everything else works.
- **The page** (panel "🔔 Alerts", polled every 10 s): one chime (two soft tones, switchable) and a banner for each
  new alert. The panel also holds the setup timeframe switches, active alerts (✕ to delete) and the fired history
  ("show" opens that moment; 📱 = sent to Telegram).

## Code

| File | Role |
|---|---|
| `alerts/store.py` | `MARKETS`; per-market files in `storage/bot-sentinel/alerts/<market>/`: `alerts.json` (settings + alerts; **written only by the viewer**), `fired.jsonl` (append-only history), `state.json` (loop bookkeeping), the last two **written only by the loop** |
| `alerts/engine.py` | the rules (pure functions) and the message texts |
| `alerts/notify.py` | Windows toast (PowerShell WinRT), Telegram `sendMessage`; failures reported, never retried in a loop |
| `alerts/__main__.py` | the loop (every 10 s, both markets), `test`, `telegram-setup`, `notify` (health) |
| `viewer/server.py` | `GET /api/alerts`, `GET /api/alerts/levels` (untouched key levels for the loop), `POST /api/alerts/{add,edit,delete,settings,test}`; a new price alert's direction comes from the live last close; `test` runs the alerts `test` command in its own process |
| `viewer/static/app.js`, `index.html` | panel, 🔔 arm button (Esc cancels), chart click → zone or price alert, chime, banner |
| `ops/start_sentinel.ps1` | job `alerts`; health alerts go through `alerts notify` (fallback: message box) |
| `ops/backup_data.ps1` | a failed backup goes through `alerts notify` |
| `research/stagea_forward.mjs` | entry timeframes 1M / 3M / 5M / **15M** (D-3a) |

The alert files are under `storage/bot-sentinel/`, so the daily backup pushes them.

Tests: `test_sentinel_alerts.py` (22) — price above/below, forming candle, re-arming, creation time, zone waiting,
setups (switched-on timeframes, page rule, late, no repeats, no flood at start), the one-writer split, session switch,
settings validation, facts-not-instructions, page wiring; open trades (position from legs, near → reached once each,
opening minute, changed stop, short + P&L, truncation, around the clock, closed trade dropped, journal down, switch
off), edit / pause, pause-all + channel switches, trade messages facts-only, management wiring; "show" marks; key levels
(which levels, near before reached, once, dropped when taken, never through, market hours only).
