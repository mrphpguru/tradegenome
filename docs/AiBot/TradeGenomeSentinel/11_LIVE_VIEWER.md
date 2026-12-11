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
| `LIVE · OFF-SESSION` (`LIVE_OFF_SESSION`) | As `LIVE`, but now is a closed window (weekend, daily break, a listed closed day). CoinDCX B-XAU_USDT prints through these windows; those minutes are stored and update the forming candle, but never complete a session bar, so completed candles, facts and regime/structure labels stop at the last session bar (amendment 2026-10-18, LIVE off-session clarity). | Green pill with an amber edge; an amber session pill "Spot session closed (…) · last session bar … · off-session CoinDCX <price> @ <time> (provisional)"; a dashed amber session-break line on the chart between the last completed session candle and the off-session forming candle. |
| `MARKET CLOSED` | Polls work, no fresh minute, and now is a closed window (weekend, daily break 21:00–22:00 UTC in EDT / 22:00–23:00 UTC in EST, a listed closed day). | Grey pill; clock pill red with "feed MARKET CLOSED". |
| `DISCONNECTED` | No successful poll for > 90 s (or none yet), or the viewer server itself does not answer. | Red pill; clock pill red; the last error text in the status line. |
| `LIVE OFF` | Live disabled (`--no-live`, or a definition other than lq-0.5). | Grey pill. |

The status line also shows the last completed candle, the forming candle, the last successful update and "facts as
of". Times are IST.

Feed freshness and market session are reported separately (amendment 2026-10-18). `/api/live/status` adds
`session_open`, `feed_fresh` and `last_session_bar_close` (ISO UTC; the close of the newest stored open-market minute).
`/api/live/view` adds a `session` block in epoch seconds: `open`, `window` (the closed-window kind or null),
`feed_fresh`, `last_session_bar_close`, `latest_price`, `latest_price_at` (the minute's open) and
`latest_price_provisional` (true while it is the forming minute). The session-filtered completed bars and everything
built on them are unchanged: off-session minutes never enter them.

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

## 8 · Session overlay (`sess-0.1`, 2026-10-14)

Chart context only. Sessions, kill zones and the Asian range are **not facts**, not observer inputs and not signals;
lq-0.2 … lq-0.5, their builders, snapshots and reviews are unchanged (session levels stay outside the definitions,
`01_DEFINITIONS.md` §"Session highs/lows"). Code: `viewer/static/sessions.js` (definitions + time functions, shared by
Live and Replay) and the overlay in `app.js`; tests: `tests/test_sentinel_viewer_sessions.py`.

**Controls** — header of the chart panel, **◷ Sessions**: a master switch (off = nothing drawn, no status chip) and
five toggles — session backgrounds, session & day boundary lines, kill zones, Asian high/low, session labels. All on by
default; remembered per browser (`localStorage`, convenience only). Toggling only redraws two overlay canvases: the
replay clock, timeframe, markers and fact table are not touched.

**Definitions** (local wall time per IANA zone, ISO weekdays Mon–Fri of the local date; analytical windows, not CoinDCX
trading hours):

| Window | Kind | Local time | Zone |
|---|---|---|---|
| Asian / Tokyo | session | 09:00–18:00 | `Asia/Tokyo` |
| London | session | 08:00–17:00 | `Europe/London` |
| New York | session | 08:00–17:00 | `America/New_York` |
| London Kill Zone | kill zone | 07:00–10:00 | `Europe/London` |
| New York Kill Zone | kill zone | 07:00–10:00 | `America/New_York` |

- Kill zones are a methodology convention, not a claim of higher volatility or probability. No Asian kill zone.
- Sessions may overlap; the London–New York overlap (intersection) is listed and marked by a purple strip.
- **IST display / DST:** each boundary is converted from its own zone with the runtime's tz data (Intl), never a fixed
  IST offset. Example IST times — winter: London 13:30–22:30, NY 18:30–03:30; summer: London 12:30–21:30, NY
  17:30–02:30; US-on-DST/UK-not weeks (e.g. 2026-03-09 → 03-27, 2026-10-26 → 10-30): London 13:30–22:30, NY
  17:30–02:30, so the overlap is 5 h instead of 4 h. Tokyo has no DST (always 05:30–14:30 IST).
- **Analysis day:** D runs from 05:30 IST on D to 05:30 IST on D+1 (`Sessions.ANALYSIS_DAY`). Because IST has no DST,
  this is exactly the UTC day the viewer already uses (`/api/day`, day stepping), so nothing about day loading
  changed. It is **not** the market's trading day (`data/sessions.py`: 18:00 → 17:00 New York), which is unchanged. A
  vertical line marks each 05:30 IST.
- **Asian high/low:** from completed 15M candles inside the Asian session (15M buckets align with the session's whole
  hours). While the session runs it is dashed and labelled *forming* (the high/low so far, from candles closed by the
  clock). It is *complete* — and knowable — only at the session end (14:30 IST); then it is solid and extends, dotted,
  until the next Asian session starts (Friday's range → Monday's), clipped to the clock.

**Causality.** Replay uses the replay time, Live the wall clock (session status is a function of time, independent of
the feed state pill). A window is drawn only once it has started and only up to the clock; its end line only once the
end has passed. Every overlay value is a function of the clock alone, so stepping backwards removes it again.
Boundaries are placed by time inside a candle, so they fall on the same instant on every timeframe (inside a market
closure they sit on the edge after the last candle). Forming candles never enter the Asian range.

## 9 · Candidate overlay (P5, 2026-10-14)

Replay only. The P4 opportunity ledger (`storage/bot-sentinel/research/p4_*/`) over the same snapshot, read-only, on
the replay clock: a candidate and each of its records appear only once their ledger time is at or before the replay
time. Panel *Opportunity candidates · P4 ledger* (filters, ◂ event / event ▸, review days, list) and *Candidate
inspector* (records, levels, engine risk view, evidence, verdict). Code: `viewer/candidates.py`,
`viewer/static/candidates.js`; record: `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` §18; tests:
`tests/test_sentinel_viewer_candidates.py`. Fact markers, the session overlay and Live are unchanged.

## 10 · Facts near price and source-candle navigation (`fnp-0.1`, 2026-10-15)

Display only, in both modes: nothing feeds the fact builders, the engine or any ranking. Code:
`viewer/static/nearby.js` (pure, Node-tested), wired into `app.js` (`render`, `detail`, `locate`); tests:
`tests/test_sentinel_viewer_nearby.py`. Owner decisions D1–D6 (2026-10-15).

- **Reference price (D1):** the close of the latest *completed 1M* candle at or before the clock, identical in Live and
  Replay and on every timeframe tab (previously the selected tab's last close, so the 4H tab could be 4 h stale).
  Forming / settling candles are never the reference. No completed 1M candle in the loaded data → no distances, said so.
- **Distance:** signed = fact − reference (▲ above, ▼ below), and |Δ|. Zones (D2) to the nearest edge; 0 and *inside*
  when the reference is within the zone. A price difference only — not a likelihood that a level is reached.
- **List (D3):** one merged list (no longer 12 levels + 6 zones) of the same eligible facts as before, sorted by |Δ|,
  ties by most recent confirmation, then timeframe, kind and fact id (deterministic, exact decimal comparison); capped
  at 20; filters above/below, timeframe, state, and levels / pools / PDH-PDL / zones (remembered per browser). The
  chart draws the listed facts plus the selected one. Re-sorted on every clock change and every Live poll.
- **Source candle:** clicking a fact selects it and locates its source — the candle *opening* at `formed_at` on the
  fact's timeframe (PDH/PDL: the 1M minute of the extreme) — and its confirming candle, the one *closing* at
  `confirmed_at`. Matching is by exact time only; a candle is never chosen by price. Locate (D4) switches to that
  timeframe, scrolls to it, paints it blue and marks it SOURCE; the fact's line stays bold. The inspector shows the
  OHLC of both, a ✓/✗ price check where the definition fixes it (level/PD: high or low = price; OB: range = zone), pool
  member pivots (a pool's `formed_at` is its *earliest* member's pivot), facts sharing the source or confirming candle
  (only those already confirmed at the clock), and, for FVGs, the first candle *inferred* (not recorded) with a gap-edge
  check.
- **Missing source:** outside the loaded history (1M 4 h, 1H 7 d, 4H 30 d before the day; Live one day more) or absent
  from the loaded candles → reported with the reason and the start of the loaded history; nothing is highlighted.
- **PDH/PDL (D5):** when the 1M minute is not loaded, the 1H candle that verifiably contains it (`t ≤ minute`,
  `minute + 1 min ≤ ct`, closed by the clock) is highlighted and labelled *CONTAINS 1M SOURCE*, never as the source.
- **Events (D6):** each event row has a candle cell. `taken` is *exact* (its recorded `minute_utc`). Sweep / run /
  sweep failed / unresolved (15M), touch / ce / fill (1M) and invalid (fact timeframe) are *inferred* from the
  definition — the candle closing at the event time — and labelled so. Expired, mitigated, pooled and gap have no
  candle.
- **Causality:** nothing is resolved before the fact's confirmation; events, shared facts and candles appear only once
  known at the clock; stepping back removes the highlight and inspector details again.
- **Restart needed:** a viewer started before this change does not serve `/nearby.js`; the page then shows "restart the
  viewer" in the facts panel instead of breaking.

## 11 · P6 Trade Review (SIM-OW-1, `p6-review-0.1`, 2026-10-15)

A panel for the owner's chart spot-check of the five SIM-OW-1 trades (`17_P6_SIM_OW_1_REVIEW_SHEET.md`) of the
immutable P6 run `p6_682c7a465b785170`. It is viewer-only: no simulation rule, result, ledger, verdict or snapshot is
changed.

**Code:**
- `viewer/p6review.py`: the read-only reader and the review records;
- `viewer/static/p6review.js`: pure, Node-tested causality, search and navigation;
- `viewer/server.py`: `GET /api/p6/trades`, `POST /api/p6/review`, `/p6review.js`;
- `index.html` / `app.js`: the panel and a render hook;
- tests: `tests/test_sentinel_viewer_p6review.py`.

**What is served:**
- **The five trades:** the `base` variant in the module book (`book:sweep_reclaim` / `book:breakout_retest`). Each
  trade id is its P4 candidate id.
- **Refusals.** The server refuses to serve when:
  - any of `plan.json`, `sim.jsonl` or `metrics.json` differs from the run's `manifest.json` hash;
  - the folder name is not `p6_<plan_hash>`;
  - a record is missing, duplicated or not a closed trade;
  - any time lies outside development, so no validation or holdout date is ever served;
  - the mapping to the P4 ledger named by the run (`p4_fbb36b5102a1`, sha256 checked) differs: candidate id, module,
    direction, `ledger_seq`, SETUP instant or levels.

**Using it (Replay):**
- **Find a trade:** *P6 Trade Review* panel → type part of an id in the search box (e.g. `2ba8`), or click a row.
- **Open it:** clicking opens the trade's UTC day on **1M**, with the replay clock at the **close of the entry
  candle**, the entry in view, and an hour of context.
- **Move around:**
  - **Jump to exit** advances the clock to the close of the exit candle; this is the only way the exit is revealed
    before the clock gets there by stepping.
  - **Jump to entry** returns to the entry.
  - **◂ Previous trade / Next trade ▸** step through the (filtered) list.
- **Optional P4 levels:** *show P4 setup levels* also selects the P4 candidate in run `p4_fbb36b5102a1` and draws its
  P4 lines ("sr / bo entry ref, stop, target" as at the SETUP). The first switch to that run loads its ledger, which
  takes a few seconds.
- **Record the check:** pick Pass / Discrepancy / Unable to verify, write the evidence, then **Save review record**.

**On the chart, everything is labelled P6** and kept apart from the P4 setup's own levels:
- the `P6 stop level` and `P6 target` (dashed), from the SETUP instant `C`;
- `P6 fill (entry)` and a `P6 IN` marker on the entry candle, from that candle's close;
- `P6 exit · <reason>` and a `P6 OUT` marker on the exit candle, from that candle's close.

The P4 "entry ref" (the confirming close) is not the P6 fill and is drawn only with the P4 option.

**Causality.** List cells, inspector fields, lines and markers are masked ("after replay time") until the replay clock
reaches them:
- stop and target: at `C`;
- the fill: at the entry candle's close;
- exit time, price, reason, bars held, gross and net R: at the exit candle's close.

Only the trade id, book, direction and SETUP time are always shown, because they are what you navigate by. Every
panel states "Owner verification pending".

**Review records** (append-only):
- Location: `storage/bot-sentinel/p6-reviews/p6_682c7a465b785170/<candidate>_<UTC stamp>.json`. This is outside the
  P5 verdict folder (`reviews/`) and outside the run.
- Each save is a new file, published with `os.link`, so it never overwrites.
- The latest record is the trade's current result, and the full history is shown. An unreadable file is listed as
  ignored, never used.
- A record carries the run, plan hash, `sim.jsonl` sha256, book, candidate, P6 record number, result, notes, saved
  time and the expected entry / exit / stop / target.
- Saving does **not** mark SIM-OW-1 complete or P6 accepted. The owner records that decision separately.

**Restart needed:** a viewer started before this change does not serve `/p6review.js` or `/api/p6/*`. The panel then
says "restart the viewer" instead of breaking.

## 12 · Live price from CoinDCX's trade stream (2026-11-03)

The polled feed (§2) moves the chart in steps of 10 s or more. So the viewer also listens to CoinDCX's public futures
stream (`wss://stream.coindcx.com`, channel `<pair>@trades-futures`, event `new-trade`, no key; `live/ticks.py`), and the
page reads it from `/api/live/ticks` twice a second. The page cannot connect itself: CoinDCX answers HTTP 400 to a websocket
with another site's Origin (checked 2026-11-03). So the price passes through the machine running the viewer. The stream
starts at the first page that asks. It needs `websocket-client` (`requirements.txt`); without it the page stays on the feed.

| | Polled feed (§2) | Live price (`livetick.js`) |
|---|---|---|
| Used for | Stored candles, facts, strategies, alerts, trackers, closed candles | Only the drawn forming candle, the price line and open P&L on the page |
| Written anywhere | Yes | Never. Trades are held in memory (the last 2,000) and `S.day` is not changed |

A new candle starts on the page from the first trade in it, and a closed candle is always redrawn from the server's
settled data, so a closed candle can differ slightly from what the forming one last showed.

**Header pill:** `PRICE LIVE` (stream on, forming candle green or red), `PRICE DELAYED` (stream reconnecting or the viewer not
answering: the chart is back on the 10 s feed by itself; a quiet market with no trades stays `PRICE LIVE`), `PRICE 10 S` (switched off). **Tap the pill to switch**: off goes
back to the 10 s feed alone with the old grey forming candle. Each browser remembers its choice. `?ticks=0` turns it off
with no pill; the Stage A trackers open the page that way.

Other markets in the header's total keep the server's price; only this page's market is revalued.

### 12.1 · NIFTY's live price from the Fyers data socket (11 Dec 2026, owner "Nifty live yes")

NSE has no public trade stream, so NIFTY's chart had only the polled 1-minute bars (a candle appeared after its minute
ended, 1–2 min late). Now:
- **`sidecar-fyers/ticks.py`** (unit `tradegenome-fyers-ticks`, the Fyers sidecar's venv because fyers-apiv3 pins old
  libraries): one Fyers websocket for every market with `"live_ticks": {"provider": "fyers", "symbol": …}` in
  `config/markets.json` (NIFTY: `NSE:NIFTY50-INDEX`). Every SymbolUpdate goes to Redis `md:ticks:<pair>` as
  `{T: exchange ms, p: price, src: fyers}` (MAXLEN ~5000). Token: the Fyers sidecar's token file, re-read at every
  reconnect. Silence of 90 s in NSE hours → reconnect; backoff up to 60 s.
- **The viewer** (`live/ticks.py BusTicks`, chosen in `viewer/state.py ticks()` by `markets.Market.live_ticks`) answers
  `/api/live/ticks` in the CoinDCX shape plus `"source"`, so `app.js` needs no special path. No tick for 30 s →
  `connected: false` → the page shows the minute candles (grey), as for gold.
- **Display only.** Candles, facts, strategies and alerts stay on the checked minutes (doc 18, no vendor mixing).
- LIVE 11 Dec 2026 11:28 IST (unit enabled; nifty viewer restarted 11:30). The T40 runs Redis 6.0: BusTicks reads with XREAD (no exclusive XRANGE).
- Measured 11 Dec 11:24–11:27 IST: ~7–8 ticks a second, exchange time to bus < 1 s, bus price = Fyers REST quote
  within 0.2 points (timing).
- The 1–2 min delay of NIFTY's *finished* candles is the broker's historical-minute API publishing a minute late; the
  live forming candle now covers that gap. Building finished minutes from ticks would mix vendors; not done.

## Power cuts and restarts (2026-11-02)

What happened: a hard power-off at about 03:33 IST on 2 Nov left NUL bytes at the end of gold's recording, and the
viewer crash-looped on them. MySQL started 11 min after Laragon, and the archive moved the feed's start past the
outage, which left a 118-minute hole in the recording that the strategy engines read.

| Failure | What happens now | Where |
|---|---|---|
| NUL bytes or half a line in a recording | Skipped and logged; a good row after NUL bytes is kept. Lines are not rewritten, so the damage stays visible as `damaged_lines` in `/api/live/status` | `live/feed.py read_rows`, used by `LiveCache.load` and `alerts/ema5.py recent_minutes` |
| A row appended after a torn line | Starts on its own line; each append is flushed to disk | `LiveCache.append` |
| Hole in the recording | At viewer start, minutes missing in the last 10 days (`REFILL_DAYS`) are fetched once from CoinDCX with their real fetch time, before anything is built; count in `refilled_minutes` | `LiveFeed.refill_holes` |
| Minute with no trades | Stays missing; never invented, asked for again at the next start | same |
| MySQL not up | The supervisor holds gold's viewer until port 3306 answers; after 3 min a health alert says to press Start All | `ops/start_sentinel.ps1` (`DbUp`, `Check-Db`) |
| Alert or account state file | Written to a temporary file, flushed, renamed; a damaged file reads as empty, and `alerts` will not re-push old setups | `alerts/store.py`, `account/__main__.py` |
| Torn line in tracker records or `fired.jsonl` | That line is skipped, the rest is kept | `research/stagea_forward.mjs`, `alerts/store.py fired` |

Deliberately still strict: archive day files and `manifest.jsonl` are the original record, so damage there fails loudly.
A hole refill cannot change research data: recordings are "ungated live data", and MySQL takes its candles from the archive.
