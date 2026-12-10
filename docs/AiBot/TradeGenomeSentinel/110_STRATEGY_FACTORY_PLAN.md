# 110 · Strategy factory: many strategies, still fast (plan)

Status: PLAN, owner "Plan yes" 10 Dec 2026 22:46 IST. Step 1 starts now; each later step is built and deployed under the
standing rule (tests pass → push, merge, deploy), except where §6 says ask first.

## 1 · Why

The owner will add strategies often (1 a day or 4 a week) from YouTube, blogs, forums and social media: code it,
backtest it, show the result on YouTube live, run it on paper, and let people follow and comment on a public page.
Proven ones move to One-click or Auto (doc 101 stages). That must cost almost nothing per strategy.

Measured on the T40, 10 Dec 2026:
- Running strategies is cheap: all 8 strategies × 12 market pairs run in one alerts job, 114 MB, ~2 s CPU a minute.
- Charts are per market, not per strategy: 1.2–2.1 GB each, mostly history.
- The expensive part was the Strategies numbers: `tracker` recomputed every strategy's full history inside the gold
  viewer (half of gold's CPU while the home polled every 60 s). With 100 strategies that never keeps up.
- Backtests are heavy but one-off. Public visitors on the T40 would slow trading.

## 2 · Live result contract (moved from doc 96 §7.1; owner of history = the compute worker, doc 96 §7 step 2)


One history owner per market: `sentinel@compute-<market>`. Consumers (thin chart page, alerts, the shared strategy
runner planned as doc 110) read only this; none loads a gated cache. Contract file to write: `contracts/live_result.schema.json`.

- `md:live:<market>:built` (stream, one entry per finished build): `{seq, asof_ms, built_at, closed: {"1M": bar_close_ms, "5M": …, "15M": …, "1H": …, "1D": …}}` — consumers XREAD BLOCK and act on candle close only.
- `md:live:<market>` (newest build, JSON): `{v, seq, market, definition, asof_ms, built_at, feed_source: {tf: primary | failover:<vendor>}, session_state (open | break | holiday | closed),
  bars: {tf: last 600 completed candles {t, ct, o, h, l, c, v}, exact decimal text, never the forming one},
  facts, regime, mtf, bias (doc 106 labels), zones01, entryzones, missing_open_minutes}`.
- Shared indicators (EMA, RSI, ATR) are computed once by the runner from these bars (maths owner `state/indicators.py`); a strategy needing more than 600 bars asks the history port at start-up. No sub-minute timeframes.
- Older or full history: the worker answers on a local port from the app map; never a second load. Ticks stay on the feed bus (auto tier only).

The worker → md:live contract and the thin chart page are owned by doc 96 step 2; the runner below is a consumer.

## 3 · The shared strategy runner

- ONE process (`sentinel@strategies`) for every paper strategy on every market. It reads `md:live:<market>`, wakes on
  the built stream, and evaluates each strategy only on its own timeframe's candle close. It holds a small rolling
  window rebuilt from md:live on restart, never a gated cache. Indicators are computed once per market × timeframe and
  shared by all strategies (`state/indicators.py`).
- A strategy is a small add-on: a library entry (doc 48) + one engine module with `step(bars, ind, state) → events`,
  `story()` (doc 102) and the card contract (doc 86). No process, no chart, no restart of charts to add one.
- Each strategy has a time budget per close; the speed watch (memory `speed-watch`) names any strategy over budget.
- Until a market's worker exists, today's alerts job keeps running that market's existing strategies (gold last).

## 4 · Numbers only when a trade closes (step 1, starts now)

The Strategies page and home read a stored summary per strategy × market (paper, backtest, by session/condition),
rewritten by a separate job only when a trade opens or closes, or a backtest finishes. No viewer, page or home
request ever recomputes history. Old: `tracker` cache 600 s inside the gold viewer.

BUILT 10 Dec 2026: job `sentinel@strategy-stats` (`strategies/stats_job.py`, nice 10, in install.sh RECORD). Each
minute it fingerprints every strategy × market (registry + baseline files, live settings, the engine's trades in the
alert state, journal trades of the last 3 days, decisions / auto records, IST day) and runs `tracker.detail()` only for a
changed fingerprint, writing `storage/bot-sentinel/stats/<id>__<market>.pickle` (gitignored). Viewers read it
(`tracker.SOURCE = "job"`); a missing answer is "pending" (503 on the detail page), never computed in the viewer.
Engines outside the alert state (ngfvg, rsi5232) refresh at most hourly. Test: `test_viewer_reads_the_stats_job_answer_and_never_computes`.

LIVE 10 Dec 2026: job started 22:59 IST (first run: all 12 strategy × market in ~28 s at nice 10), viewers rolled by
the Feed Guard 23:00–23:04 IST, no traceback, health ok. Before → after (5–10 min each):

| | Before (22:49–22:59) | After (23:08–23:13) |
|---|---|---|
| Gold viewer memory | 1.94–2.02 GB (+~600 MB per tracker refresh) | 1.38 GB |
| Gold viewer CPU | 12.3 s/min | 12.1 s/min (the tracker ran every 10 min, now never) |
| `/api/strategies` | 0.09–0.36 s | 0.01 s |
| All viewers | 7.3 GB | 5.9 GB; free memory 5.1 → 6.3 GB |
| strategy-stats job | — | 195 MB, idle between changes (62 s CPU in its first 15 min) |

The job recomputed everything twice more during the viewer roll (23:02, 23:03 IST: its inputs changed as the viewers
started), then nothing for 10 min with no trade change.

## 5 · Tiers, backtest queue, public page, clean-up

- Tiers: paper (candle close, cheap, every strategy) → One-click (Telegram card + PIN) → Auto (per-tick watch, trail,
  exits). Only One-click/Auto subscribe to ticks. Promotion is the owner's yes (doc 101).
- Backtest queue: new-strategy backtests run one at a time at low priority (`nice`, `ionice`), off the live path,
  on the canonical series only (no vendor mixing). Overnight or while markets are quiet.
- Public page: every few minutes the T40 publishes ready-made results (paper trades, win rate, equity curve,
  backtest vs paper, story links, comments) to a separate public site. Visitors never reach the T40.
- Clean-up (doc 81 lifecycle): after N paper trades with no edge versus random, a strategy is archived by itself:
  its page and record stay, it stops using the runner. N per strategy in its library entry.

## 6 · Steps, in order

1. Strategies numbers on trade close (§4), out of every viewer. Measure gold viewer CPU before/after.
2. Worker + md:live + thin page per market (doc 96 step 2; that thread), memory gate as doc 96. BUILT 10 Dec (doc 96 §7: `--role worker|page`, `LivePublisher`, contract file `contracts/live_result.schema.json`); no market switched yet — crude first, owner's deploy.
3. Strategy runner on md:live (§3); move existing paper strategies one market at a time, results identical in shadow.
4. Strategy add-on template + backtest queue; "give me a link → add-on + backtest → paper" routine.
5. Public results site (separate host; ask the owner first: hosting, domain, what is public).
6. Automatic archive after N trades (ask the owner for N and the edge test first).
Hardware: 16 → 32 GB RAM helps, not required.

## 7 · The speed rule (owner, 10 Dec 2026: every agent must follow it)

Memory `speed-rule`: no heavy work in a viewer, page or request; one history owner per market; one shared runner;
numbers change only when a trade changes; heavy jobs queued at low priority; public traffic never on the T40;
measure before and after every change that touches live code.
