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

## EMA5 strategy signals (gold, 2026-11-01)

Owner request: the EMA5 rule 0.5 (47_EMA5_SNAPBACK_SPEC.md §10.14) as live signals, to test it on the live market.
Code `alerts/ema5.py` (pure rule, same logic as the backtest) + `pass_ema5` in the loop; gold only (markets with a
live recorder folder, `Market.live_dir`). Settings in `alerts.json` → `settings.ema5`, set on the page (Alerts →
"EMA5 strategy signals"): on, sells, buys, heads-up, gap, body %, cancel, confirm, stop, target (defaults = rule 0.5:
0 / 45 / 0.25 / 0.35, stop 10 / target 10, all on).

- Candles: the gold viewer's live recorder (`storage/bot-sentinel/live/1m/`, settled minutes) → 3M candles of three
  recorded minutes, spot session only (as the backtest's session series), EMA(5) of 3M closes. Checked each pass;
  recomputed only when a new minute was recorded (≈ 20–80 s after a minute closes).
- Messages (Windows + Telegram, the usual channel switches and pause): **forming** when a return candle closes
  (heads-up, with the close the confirm candle needs); **setup ready** when the confirm candle closes (entry candle,
  ≈ entry, stop, target); **result** when the followed trade reaches its stop or target, with the live score.
  Each once (`state.json` → `ema5.sent`); a setup seen more than 3 minutes after its candle closed is recorded, not
  pushed; the first pass after a restart pushes nothing.
- Live test: every ready setup is followed on recorded 1M (fill at the entry candle's first-minute open; both levels
  in one minute = the stop; fee 0.01 % per fill; 0.40 lots). The score counts trades taken one at a time, as the
  backtest; a setup during an open EMA5 trade is messaged and followed but marked overlap.
- Facts only, never an order. The backtests found no edge (§10.15–10.18): this is a live test, not a strategy.
- Rule 0.6 exits (2026-11-01, 47 §10.19): stop "fixed pts" or "setup high/low ± buffer" (void when that stop is not beyond the entry: a "void" message, no trade); target "fixed pts" or "× risk"; a "Use rule 0.6" button sets every 0.6 value. Gold switched to 0.6 on 2026-11-01. Tracking page: `/strategies` (49_STRATEGY_TRACKING.md); its "chart ↗" links open `/?mode=live&ema5past=30&e5sel=<entry ms>` (past setups now 1–30 days).
- Every message is on the chart (owner request 2026-11-02): the newest trading day's setups of both strategies are
  always drawn, whatever the checkbox says. The API's `watch` list adds the ones that had a heads-up but never became
  ready (a minute the loop was not running has no message): `forming` (G and R marks, dashed line at the close the confirm candle needs) and `failed` (grey marks and
  "✕ no confirm"). They come from the same scan as the loop.
- Earlier days (owner request 2026-11-01): under the EMA5 settings, "Show earlier days and the list" +
  last 1 / 2 / 3 / 5 / 7 / 10 days (IST dates holding candles, so a weekend is skipped). This browser's own choice
  (localStorage `sentinel.ema5past`; a link with `?ema5past=N` opens with it on), never sent to the alert loop.
  `GET /api/alerts/ema5/past?days=N` runs `ema5.past` with the saved settings on the recorder's minutes: the same
  scan as the loop, each ready setup followed to its stop / target one trade at a time (a setup entering while the
  previous trade is open is marked skipped, followed for reference, not counted). The page shows a summary (net
  points and $, trades, won / lost, win %, sells / buys, best / worst, skipped), a list of every setup (time, side,
  entry → exit, result) and, on a click, the setup candle by candle (gap, last gap = cancel level, waiting candles,
  return with its body share, confirm with its margin, entry, stop / target hit) while the chart moves to it
  (a timeframe above 3M switches to 3M; a day the chart does not hold — Live over a weekend holds no 3M candles —
  opens in Replay at once, at that day's end so all its setups show). The clicked setup gets a yellow band from its
  first gap candle to its entry candle with a label (side, gap → entry time, result), framed on screen with the
  formation first. On the chart: markers
  G (gap) / R n% (return) / C (confirm) / SELL·BUY price (entry) / ±points (exit), each with its sentence on hover;
  a position box per trade (green entry → target, red entry → stop, entry → exit in time), dashed grey for skipped;
  a dashed amber line at the cancel level from the first gap candle to the return candle. Replay shows only what
  happened by the replay time.

## EMA buy 15M signals (gold, 2026-11-01)

Owner request: the researched buy (rule 1.0, 50_EMA_BUY_15M.md) live on Sentinel like EMA5. Code `alerts/emabuy.py`
+ `pass_emabuy` in the loop; gold only (`Market.live_dir`). Settings `settings.emabuy` on the page (Alerts → "EMA buy
15M signals"): on, heads-up, trail after 1R, gap, body %, cancel, confirm, stop buffer, ATR skip ("Use rule 1.0"
restores them). Messages (kind `emabuy`): forming, setup ready, skipped (stop over the ATR limit), void, 1R reached
(stop to entry, trailing), result. Past setups: `GET /api/alerts/emabuy/past?days=N`, its own "Show earlier days and
the list" (15M, trail stop drawn), deep link `?ebpast=N&ebsel=<entry ms>`.

## EMA5 near misses (2026-11-03)

Owner: a visible gap under the filter gave no message, so moves looked missed. Settings, EMA5 panel: **near-miss messages** (default on), **every
small gap** (default on), **from gap > 0.50 pts**. Off when "from gap" is not below the gap filter, so natural gas, with no filter, gets none.

- **Small gap:** a gap candle above "from gap" and not above the filter, when the rule itself is not armed that way. About 9 a day on gold, late Oct to 3 Nov.
- **Near miss forming:** the return candle has closed, one candle before the setup could be ready. This is the owner's time to react.
- **Near miss:** a setup that the same rule would make with the filter at "from gap". About 2 to 3 a day. Entry, stop and target as the rule would set them.
- **Result:** followed on 1M and shown in the panel. No message.

`alerts/ema5.py near_view`, `alerts/__main__.py pass_near`. Fired kind `ema5_near`, state `ema5.near`. They are messages only: never in the rule, the live
test, its score, the chart's EMA5 marks or the strategy tracking. A setup is sent once, and what was already in the recording when switched on is not sent.
