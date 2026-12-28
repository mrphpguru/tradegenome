# 53 · Home page: one address for everything

Status: **built 2026-11-03.** Owner: "need home page with beautiful design and all the things properly arrange and
link mobile link, even all the experiment link, easy navigation, no need to ask you". Read-only: it reads files and the
viewers' status, never places an order and never changes a live process.

| | Address |
|---|---|
| This machine | http://127.0.0.1:8760/ |
| Phone (home machine) | https://desktop-eulmnmo.taila10275.ts.net:8760/ |

## What is on it

**Since 28 Dec 2026 (mockup 136, doc 83 §3)** this list is split: Markets (`/markets`, `home/desk.py`), the Strategies page of one market
(`/strategies?market=`), Alerts (`/alerts`), and Experiments and docs (`/research`, with the search). The strategy cards no longer ask the gold
chart. The list below is the page as it was built.

- **Status line:** feeds, MySQL, alerts and account sync, with the problem in plain words if one exists.
- **Markets:** a card per market in `alerts/store.py MARKETS` (price, move since 05:30 IST, last three hours) with links to
  its live chart, replay, strategies, trades and alerts. A new market appears by itself.
- **Quick links:** positions, trades, alerts and settings, all strategies, strategy library, My trading rules (`/rules`, the decision coach's rules, doc 82), the trading
  app (PC only, it is not on Tailscale).
- **Latest alerts:** across all markets; each opens its candle.
- **Strategies:** from the gold viewer's `/api/strategies`; backtest, paper and since-live.
- **Experiments:** found in every git worktree by folder name (`research_*`, `*_reviews`, `independent_review*`,
  under `docs/AiBot/TradeGenomeSentinel/`), newest first. Templates and `scripts/` are skipped. Nothing to edit when an
  experiment is added.
- **Docs:** the key list is `KEY_DOCS` in `home/catalog.py`; every other doc is under "All other docs".
- **Search:** filters all of the above.

Every link keeps the address the page was opened on, so the same page works on the PC and over Tailscale, at home
and at the office. Experiment pages and docs are served by the home page itself (`/x/<experiment>/...`, `/doc/...`), so
they need no port of their own, and each gets a Home button. The chart, Strategies and Library pages have a Home link.

Chart links can open a header drawer: `/?mode=live&drawer=pf|journal|alerts`.

## Live price

The cards move with every real CoinDCX trade: the page asks `/api/ticks` twice a second, and the home server reads each
viewer's trade relay (`/api/live/ticks`, 11_LIVE_VIEWER.md section 12) only while someone has the page open. Display only, as on
the chart. A quiet market does not move, so each card says how long ago its last trade was. If the stream is lost, the
card says so and shows the 1-minute feed's price.

## Running it

The supervisor starts `home` (8760) and `library` (8795), and `stop_sentinel.ps1` stops them. Phone access needs, once per
machine: `tailscale serve --bg --https=8760 http://127.0.0.1:8760` and the same for 8795.

The server binds 127.0.0.1 and reads only inside the listed folders, and only these file types: html, images, css, js,
json, md. Status is collected in the background every 10 s and the page refreshes every 15 s.

The library's reviews now save from the phone too: its write check compares the page's origin with the host it
was served from, instead of allowing 127.0.0.1 only.
