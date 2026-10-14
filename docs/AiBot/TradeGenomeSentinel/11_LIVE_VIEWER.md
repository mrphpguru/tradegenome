# 11 · Live market view + replay from any candle

Updated 2026-10-13 (overnight completion: see `OVERNIGHT_COMPLETION_REPORT.md`). Scope: the lq-0.5 replay viewer.
**Read-only market observation. Nothing here is a signal.**

The viewer has a **Live** mode and **Replay from here**, as an extension of the existing replay. Gated days keep the
existing path (`/api/day`, the loaded lq-0.5 snapshot, the review workflow) unchanged. The browser's replay clock
(`S.asOf`), `stateAt` projection, markers, zone overlays and inspector are reused for live data; there is no second
replay engine.

## 1 · Start, open, stop

This machine: repository `D:\laragon\www\tradegenome`, Python venv `bots\.venv` (Python 3.14). The office machine
uses `E:\…`; the launcher below finds the repository from its own location, so it works on both.

| Action | How |
|---|---|
| **Start** | Double-click or run `bots\tradegenome_sentinel\viewer\run_viewer.cmd` (port 8765), or `run_viewer.cmd 8766` for another port. Keep the window open. Ready after ~40 s ("TradeGenome Sentinel replay viewer: http://127.0.0.1:…"). |
| **Open Live** | `http://127.0.0.1:<port>/?mode=live` — or open `http://127.0.0.1:<port>/` and press **LIVE** in the header. |
| **Stop** | Ctrl+C or close the window. If it was started hidden: `Get-NetTCPConnection -LocalPort <port> -State Listen \| % { Stop-Process -Id $_.OwningProcess }` (PowerShell) — this stops only the viewer on that port. |
| **Restart** | Stop, then start again. Nothing is lost: completed live minutes are in the cache (§2) and are reloaded. |

Equivalent one-line command (what the launcher runs):

```
bots\.venv\Scripts\python.exe -I -c "import sys; sys.path.insert(0, r'D:\laragon\www\tradegenome'); from bots.tradegenome_sentinel.viewer import server; server.main(['lq-0.5', '--port', '8765'])"
```

Options: `'--no-live'` (replay only), another definition such as `'lq-0.4'` (replay only — Live uses the lq-0.5 rules).
Only one viewer can use a port; if a port is busy, pick another number.

## 2 · Data path

| Step | What happens |
|---|---|
| Source | Public CoinDCX `GET market_data/candlesticks`, pair `B-XAU_USDT`, resolution `1` — the endpoint the archive already uses. No credentials, no other endpoint. Never mixed with any XAU/USD reference feed. |
| Why polling | The documented public candle interface is this REST endpoint; it returns the still-forming minute as its last row, so a **10 s poll** gives sub-minute freshness without a streaming client. |
| Incremental | Each poll asks only from (newest stored minute − 5 min overlap) to now + 1 min. The first poll backfills once from the end of the stored history, in pages of 10,000 minutes. |
| Validation | Every row goes through `store/candles.parse` (alignment, OHLC consistency, exact precision ≤ 6 dp — never rounded). |
| **Settle rule** | CoinDCX keeps updating a closed minute for ~10 s (late trades change volume, close, low — observed six times in 40 minutes on 2026-10-13). A closed minute is stored only once it closed **≥ 20 s** before the response. Younger minutes — the forming one and a just-closed one still settling — are **provisional**: drawn faded, never stored, never used for facts. |
| Dedup / order | Completed minutes are keyed by open time; repeated and out-of-order rows are absorbed. A settled re-fetch with different content is a **revision**: counted, kept in the cache, never applied. |
| Errors | Timeout, HTTP error, malformed body: exponential backoff (10 s → 120 s). HTTP 429: at least `Retry-After`. A failure never creates or alters a candle and never shows LIVE. |
| Storage | `storage\bot-sentinel\live\1m\<UTC day>.jsonl`, append-only, per machine, **gitignored**. On load, each minute's canonical candle is its first *settled* observation (older premature lines are superseded deterministically; nothing is rewritten). No new database or table. A hidden viewer's log goes to `storage\bot-sentinel\live\viewer-<port>.log`. |
| History merge | Gated cache minutes (raw, closure-window minutes included) > archived minutes in MySQL (`sentinel_raw_candles`) > live minutes. An earlier source is never overwritten; differing copies are counted (`source_conflicts`). |
| Timeframes | 3M / 5M / 15M / 1H / 4H are built from completed 1M minutes by the existing `session_series.build`: a bucket that has not closed, or has a missing open-market minute, is never a completed bar. Unfinished candles of each timeframe are drawn faded. |
| Facts | The unchanged lq-0.5 builders (liquidity, zones, `regime-0.2`) run over the merged history in a background thread after new minutes arrive (one build at a time, ~40–60 s). The status line shows "facts as of …". |

**Safety checks, shown in the status line when they fire:**
- **Consistency** (first build): live facts confirmed up to the gated data end are compared with the loaded lq-0.5
  snapshot. Verified **0 differing facts** up to 2026-10-10 11:44 UTC. (A first version differed on 468 4H facts
  because closure-window minutes were left out of the merge; fixed and covered by a test.)
- **Revisions** (every build): any fact or event already shown that would change is recorded and displayed, never
  applied silently.
- Live facts are labelled *ungated live data*; they are not a research dataset and are never written to MySQL.

## 3 · Feed states (header pill)

| State | Meaning | What you see |
|---|---|---|
| `LIVE` | Last successful poll ≤ 30 s ago **and** the newest completed minute closed ≤ 3 min ago. | Green pill; clock pill "Live · last close …". |
| `STALE` | Polls work (or failed < 90 s ago) but the newest completed minute is older than 3 min, or the last success is 30–90 s old, while the market calendar says open. | Amber pill; clock pill turns red: "Live view · feed STALE · last close …". |
| `MARKET CLOSED` | Polls work, no fresh minute, and now is a closed window (weekend, daily break 21:00–22:00 UTC in EDT / 22:00–23:00 UTC in EST, a listed closed day). | Grey pill; clock pill red with "feed MARKET CLOSED". |
| `DISCONNECTED` | No successful poll for > 90 s (or none yet), or the viewer server itself does not answer. | Red pill; clock pill red; the last error text in the status line. |
| `LIVE OFF` | Live disabled (`--no-live`, or a definition other than lq-0.5). | Grey pill. |

The status line also shows the last completed candle, the forming candle, the last successful update and "facts as
of". Times are IST.

## 4 · Using it

- **Live:** press **LIVE** (header) or **Return to Live**. The chart follows the latest completed candles, refreshing
  every 5 s; unfinished candles are faded grey. Replay controls and **Save review** are disabled in Live.
- **Replay from here:** click any completed candle on the chart (Live or Replay). Its timeframe, open and close
  appear under the chart → press **Replay from here**. The clock moves to that candle's close; only candles closed by
  then and facts confirmed by then are drawn. An unfinished candle is refused with a message. If the candle is not in
  the replay data (e.g. newer than the latest live facts build) the page says so and does not pick another candle.
- **Stepping:** **◀ candle / candle ▶** move one candle of the selected timeframe and continue into the previous /
  next UTC day; past the end of the data the clock stays and a message explains. **◀ 3M / 3M ▶**, the slider and
  **Play / Pause** work as before; **1× / 4× / 16×** sets the play speed.
- **Which data a day uses:** days up to the gated dataset's last day (**2026-10-10**) come from the gated snapshot
  (`/api/day`) and can be reviewed; later days come from the live source (`/api/live/day`), are marked *live data,
  ungated*, and **cannot** save a review (the page blocks it and the server refuses it).

## 5 · Future-information leakage

- Server: completed bars only up to the newest settled minute; unfinished candles are separate and flagged; a live
  day contains no bar after the facts build's as-of time and no fact or event after the day's end.
- Browser: candles with `ct > asOf` and unfinished candles are never part of a replay; facts are projected with the
  unchanged `stateAt` (pending before confirmation, events only once they happen).
- Builders: truncation invariance (existing tests) + the runtime revision and consistency checks above.

## 6 · Tests

- `tests/test_sentinel_live.py` (26): feed (incremental + overlap, duplicates, out-of-order, forming, settle rule,
  timeout/backoff/recovery, 429, empty/malformed bodies, MARKET_CLOSED vs STALE, revisions, exact volume, precision
  rejection, paging, append-only cache, settled-first loading), source (no premature HTF completion, missing minutes,
  daily break, provisional candles across buckets, live facts = direct lq-0.5 build, no silent revision, replay day
  bounds, replay while disconnected, resume at the latest close, source precedence, closure minutes kept), review
  guard, gated-last-day rule, `replay.js` clock in Node.
- Browser acceptance (headless Chrome, real mouse events): 22 checks on the live viewer and 4 with the feed forced
  unreachable — listed in `OVERNIGHT_COMPLETION_REPORT.md`.

## 7 · Limits and recovery

| Situation | What to do |
|---|---|
| Status stays `DISCONNECTED` | Check the internet connection; the viewer retries by itself (backoff ≤ 120 s). Replay of gated days and of cached live days keeps working. |
| "facts as of" lags | Normal by ~1 build (~1 min). If it never advances, see `facts error` in `/api/live/status`; restart the viewer. |
| Port already in use | Another viewer is running there (`Get-NetTCPConnection -LocalPort <port>`); use another port. |
| A ⚠ revision / consistency warning appears | Do not trust the affected live facts; note the time and fact ids from `/api/live/status`. Gated replay is unaffected. |
| New archive days were ingested | Restart the viewer to merge them. |

- Each machine keeps its own live cache; the office archive remains the source of truth for history.
- Days after 2026-10-10 are ungated (no data-quality gate has run on them); they are for observation only.
