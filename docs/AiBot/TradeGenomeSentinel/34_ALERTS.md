# 34 · Alerts (setups, price, zones, health) — 2026-10-24

Owner request: "we want alert machenisum in our system . simple user friendly". Owner decisions on the plan:
**Telegram too · setup alerts on natural gas 15M and gold 5M · one chime.**

## What alerts

| Kind | Fires when | Set by |
|---|---|---|
| **Setup** | a new Stage A setup passes the page's chain rule (stagea-0.2) on a switched-on entry timeframe | panel checkboxes (default: natural gas 15M, gold 5M) |
| **Price** | a 1M candle (forming included) reaches the level: `high ≥ level` above the price at creation, `low ≤ level` below | 🔔 Alert + click the chart, or type a price |
| **Zone** | a candle trades inside the zone after price was outside it | 🔔 Alert + click a zone box |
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
| `viewer/server.py` | `GET /api/alerts`, `POST /api/alerts/{add,delete,settings}`; a new price alert's direction comes from the live last close |
| `viewer/static/app.js`, `index.html` | panel, 🔔 arm button (Esc cancels), chart click → zone or price alert, chime, banner |
| `ops/start_sentinel.ps1` | job `alerts`; health alerts go through `alerts notify` (fallback: message box) |
| `ops/backup_data.ps1` | a failed backup goes through `alerts notify` |
| `research/stagea_forward.mjs` | entry timeframes 1M / 3M / 5M / **15M** (D-3a) |

The alert files are under `storage/bot-sentinel/`, so the daily backup pushes them.

Tests: `test_sentinel_alerts.py` (10) — price above/below, forming candle, re-arming, creation time, zone waiting,
setups (switched-on timeframes, page rule, late, no repeats, no flood at start), the one-writer split, session switch,
settings validation, facts-not-instructions, page wiring.
