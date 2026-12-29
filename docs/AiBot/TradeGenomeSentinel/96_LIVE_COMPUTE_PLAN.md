# 96 · Live compute: a worker per market, then bar by bar

Owner decisions, 22 Nov 2026 (to-do 6e parts 2–6, 6b steps 3–4). **Plan only — no code until the owner says go.**

## 1 · Why

Every new minute each chart page rebuilds its whole history from scratch (`LiveSource.rebuild`, `live/source.py`):
liquidity + structure facts, the regime / bias layer, zones and setups, entry zones. Measured 20–21 Nov:

- gold ~12 s per rebuild (facts ~5, bias ~2, zones + entry zones ~5); 20–30 s of CPU per market per minute;
- the six charts together use ~2½ of the T40's 4 cores, the same work again and again;
- the rebuild runs inside the process that serves the page, so the chart stalls (p99 1–1¾ s);
- NIFTY + BANK NIFTY would add ~1 core: there is no room today.

## 2 · Decisions (owner, 22 Nov)

| # | Decision |
|---|---|
| D1 | **Order: worker first, then bar by bar, then push.** The worker removes the stalls fast with zero accuracy risk (the same code, moved); bar by bar is the slow careful part and is done inside the worker. |
| D2 | **Full check frequency:** every 15 min for an engine's first 2 weeks after it switches to bar by bar, then hourly. Always at a restart, at each session open, and whenever a past minute changes (CoinDCX revision or a refilled hole) — the incremental state rebuilds from the changed bar, it does not wait for the clock. |
| D3 | **On a mismatch:** use the full answer automatically and alarm on Telegram. The full rebuild is today's proven behaviour, so the worst case is "as today", never "wrong". Rules: the engine **stays** on the full answer until fixed and re-proven (never flips back by itself); **one** Telegram message per engine per day, listing the alerts sent since the last good check; the differing bar + fact saved and turned into a test; no money action depends on an unchecked result (close / SL from Telegram keep the PIN). |

## 3 · Steps (each proven before the next; the to-do records each)

### W · Worker + results store (6e parts 3 + 4)

- **W0 measure.** Size of a live snapshot per market (facts, bias rows, zones, entry zones, bars); how each page view
  reads it (`day`, `zones01_view`, `entryzones_view`, `mtf_view`, `bias_view`, `live_view`). Decide the shape that
  travels: plain JSON results, never Python objects (the zones layer is an object today; its views become results).
- **W1 compute worker.** `sentinel@compute-<market>`: follows the CoinDCX bus (Redis streams, built in C2 · P2),
  runs today's `rebuild` unchanged on each settled minute, writes the result to Redis (`md:live:<market>`: the
  snapshot + its minute + a version). Switch per market (like `feed_worker_markets.json`); empty = nothing changed.
- **W2 thin chart page.** A switched viewer reads the worker's result instead of building; it keeps no build
  thread. The alerts job reads the same result (one answer for page and alerts).
- **W2b setup record (owner 23 Nov, built first, before W1).** Every step of every live strategy setup (forming →
  ready → entry → trail → SL / target, and setups that end before ready) goes into one table, `strategy_setup_steps`
  (Laravel migration; contract `contracts/setup_step.schema.json`, whose strategy list Sentinel's `cards.STORY_KINDS`
  must equal). Sentinel's alert loop keeps writing each step to its file first (`alerts/<market>/fired.jsonl`, the
  outbox: an alert never waits on the database); `php artisan strategy:ingest-setup-steps` copies new steps every
  minute, once each, never changing a stored one; `--verify` proves the table equals the files (every step, exact
  content). From 23 Nov each step also records its name, ready and end (before, only the setup id). When W1 moves the
  rules into the worker, the worker writes these steps from its own result, so chart, alerts and record never differ.
- **Proof.** Shadow first (the worker writes `md:shadow:live:*` while the viewer still builds): every minute's
  result identical to the viewer's for a full day per market; then switch one market (BTC first, gold last, as P2),
  restart the viewer mid-session → no gap, no stall. Measure stalls before / after (`/api/live/build` timings).
- **Memory.** One worker + one thin page per market must stay at or under today's memory (no extra full-market
  process on the T40 — lesson 20 Nov); measured at W1 before the second market.

### B · Bar by bar, one engine at a time (6e part 2)

Order = biggest cost first: **B1 zones + setups (zsu)** → **B2 entry zones** → **B3 liquidity + structure facts** →
**B4 the bias layer's remaining full parts** (it is already mostly bar by bar).

Per engine:

1. Running state + `step(bar)`; rules that look back (a swing confirmed later, a zone used up or invalidated, a
   break that changes the trend) carry "waiting to confirm" items in the state, as Pine Script does.
2. **Proof on history:** stepping bar by bar through every saved day gives exactly the full rebuild's facts
   (`answers` checker, all markets, all days).
3. **Shadow live:** a few days with the full rebuild still in charge, the full check (D2) comparing every 15 min.
4. **Switch** that engine; D2 / D3 apply from then on.

A revised or refilled past minute rewinds the state to that bar (kept checkpoints) and steps forward again.

### P · Push to the browser (6e part 5)

The page receives each new result the moment the worker writes it (server-sent events from the viewer, fed by the
Redis result). The 5-second poll stays as a fallback for a dropped connection.

### C · Checks everywhere (6e part 6)

The D2 full check runs inside the worker at low priority; its result, the last mismatch and the engine's mode
(bar by bar / full after a mismatch) show on the build-watch status and the home page health line.

## 4 · Done means

- No chart stalls; the page never waits on a computation.
- CPU per market per minute well under 1 s on the bar-by-bar engines; NIFTY + BANK NIFTY fit on the T40.
- Every engine's live answer identical to the full rebuild, proven on history, in shadow, and continuously by D2.
- Alerts and charts read the same result; a viewer restart loses nothing.

## 5 · Not in this plan

Strategy rules themselves (no rule changes; accuracy must not change). The feed (done: C2 · P1–P3). New markets
(C4, after this).

## 6 · W0 measurements (22 Nov 2026, ~18:00 UTC, all six charts live)

| | gold 8766 | 8768 | 8772 | 8774 |
|---|---|---|---|---|
| rebuild per minute, median (last 10) | **32.0 s** | 23.3 s | 22.9 s | 20.6 s |
| rebuild max | 42.1 s | 33.9 s | 33.3 s | 30.9 s |
| first full page view (`/api/live/view`) | 3.36 MB | 3.38 MB | 3.33 MB | 3.58 MB |
| one day (`/api/live/day`) | 1.03 MB | 1.01 MB | 1.03 MB | 1.01 MB |

- Gold's rebuild split: facts + regime ~9.5 s, bias layer 1.5–6 s, zones 13.6–21 s (of which setups 3–9.5 s), entry
  zones 0.8–2.3 s. That is **~2.7× the 12 s of 20 Nov** (history grows every day; a full rebuild only gets slower) —
  zones (B1) are now the biggest single cost, which confirms the B order.
- A gold rebuild can take 42 s of a 60 s minute: a slower day or one more market and builds would overlap.
- Viewer memory: gold 1,673 MB, the others 1,031–1,189 MB.
- Results are a few MB per market: fine as one Redis value per market per minute; the page keeps its delta protocol
  (`have=`) so a browser still downloads only what changed.
- Shape for W1: the worker writes the finished JSON views (live view, day views, bias, zones / entry-zone views),
  not Python objects; the page server answers from them.

## 7 · W2 memory-neutral design (proposed 10 Dec 2026; step 1 BUILT 10 Dec, owner "Fix")

W2 as first written (page 658 MB + worker 1,111 MB = 1,769 MB for BTC, against 1,192 MB for one viewer) breaks the
memory rule because both processes hold the gated 1M history. Measured 10 Dec on the repo's cache files (cloud copy,
not the T40): the history costs ~1.25 KB a minute (BTC 440,302 minutes = 524 MB), mostly one `Decimal` per price and
volume field, while only ~22 % of the values are distinct. Parsing the cache with one shared object per distinct value
(`json.loads(parse_float=...)` with a pool keyed on the exact text, so `1.0` and `1.00` stay different) gives BTC
368 MB (−156), ETH −163, silver −182, crude −146, nat gas −156 MB; a sha256 over every minute's values is unchanged.
Sharing values AFTER the parse made memory worse (fragmentation): it must happen inside the parse.

- **Step 1 (BUILT 10 Dec):** shared values in `data/loader.read_cache`, every viewer. Proven on every cache with
  the real loader, old vs new: per-minute values, issues, exclusions and gaps identical; memory after load gold
  465 → 273, BTC 519 → 340, ETH 511 → 328, silver 479 → 287, crude 352 → 193, nat gas 329 → 165 MB (≈ −700 MB over
  the four running CoinDCX viewers incl. gold). Live at each viewer's next Feed Guard restart. Was: (~600 MB back on the T40 across the four running
  CoinDCX viewers). No rule or answer changes; proof = per-minute hash + `viewer/answers.py`. Gold and NIFTY load
  through other paths: measure separately.
- **Step 2:** the worker is the only process holding the history. It writes the page's ready answers (day view,
  live view, entry zones, bias, status) as JSON to `md:live:<market>`; the page serves those bytes, reads past days
  from the replay store as today, and forwards history-wide requests (older bars, fixed EMA, coach) to the worker on a
  local port from the app map. Alerts read the same result. BTC budget ≈ 955 + 100–200 MB ≤ 1,192; switch a market
  only after a shadow run measures page + worker at or below its single viewer.
- **Step 2 BUILT 10 Dec 2026 (owner "Step 2"), switch per market, nothing switched yet.** As built:
  · `sentinel@compute-<m>` for a market listed under `"worker"` in `live/compute_markets.json` runs the viewer's own
    code (`viewer/server.py --role worker`) on the market's `worker_port` (`config/markets.json`, viewer port + 100,
    127.0.0.1 only): the ONLY process with the gated history, the build, the replay store, the coach shadow and the
    alerts.json writes. After every build `LivePublisher` writes the doc 110 §2 contract (`contracts/live_result.schema.json`)
    to `md:live:<m>` and one entry to `md:live:<m>:built` (seq survives restarts).
  · `sentinel@viewer-<m>` becomes `--role page`: no history, no build (measured 31 MB in the cloud copy). It serves
    static files, stories, strategies, journal, account, deck itself and FORWARDS the history / build requests
    (`/api/meta`, `/api/day`, `/api/fema`, `/api/entryzones`, `/api/live/*`, `/api/coach`, `/api/alerts/levels`, alert
    POSTs) to the worker unchanged (status, type, gzip): every answer is the worker's own, byte for byte. Worker down →
    503 `STARTING`, like a viewer restarting. A page-only deploy restarts in seconds with no rebuild.
  · Feed Guard: memory / age / pid read the build unit (`compute_worker.build_unit`); a market restart restarts the
    worker then the page (`compute_worker.units`). `install.sh` enables the switched markets' compute jobs.
  · Deviation from the line above, said plainly: the page forwards build requests instead of serving `md:live`
    bytes, so a live-view request still waits on the worker while it builds (as today, never worse). 2b (page
    serves `/api/live/view` / `/api/live/bias` from `md:live`) DROPPED 10 Dec after reading `live_view`: both carry the
    forming candle and the feed status, which change between builds and live only in the worker, so a build-time copy
    would show a stale candle. The stall fix stays with B1–B4 (cheaper builds). The memory goal does not need 2b.
  · Switching a market (crude first; reversible by emptying the list): (1) add it to `"worker"`; (2) pull the live copy;
    (3) `sudo systemctl enable --now sentinel@compute-<m>`, wait for `curl 127.0.0.1:<worker_port>/api/live/status` LIVE;
    (4) `feedguard restart-viewers <m>`; (5) measure `ps -o rss` of both against the viewer's RSS before; keep only if
    page + worker ≤ viewer before. Undo: empty the list, `feedguard restart-viewers <m>`, `systemctl disable --now sentinel@compute-<m>`.
- **Crude switched and ROLLED BACK, 11 Dec 2026 07:18–07:40 IST (owner "crude switch yes"; memory gate failed).**
  Before: one crude viewer 1,179 MB (running ~10 h), 6.6 s CPU/min, worst live view 1.0 s. Worker up 07:18 (LIVE
  and first build in ~1.5 min), page restarted 07:20 (33 MB, live in 35 s). Chart, Story, replay day, alerts levels,
  Telegram cards (alerts job) and `md:live:cl` (seq 13+) all worked through the page. The Feed Guard needed its own restart
  (07:31) to watch the worker instead of the page. After 18 min: worker 1,104 MB + 7.7 s CPU/min, page 219 MB + 0.1 s,
  together **1,323 MB > 1,179 MB**: gate failed, rolled back by the steps above (list emptied 7e84fb9f, crude viewer
  rebuilt 07:37, `compute-cl` disabled 07:39, health ok). Findings: (1) the worker alone is about the old viewer's
  size, so the split saves nothing until the page is truly thin; (2) the page grew 33 → 219 MB in 15 min while serving
  (Strategies answers read from the stats job, the market sheet cache, forwarded 0.5 MB live views): measure what the
  page holds before trying again; (3) the `restart-viewers` CLI waits out its deadline when a viewer is back within one
  10 s poll (it never sees "restarting"), the restart itself is fine.
- **Crude retry with the thin-page fix (1422cb12), 11 Dec 2026 09:11–09:45 IST (owner "Crude switch yes"): gate
  FAILED again, rolled back.** Before: crude viewer 1,137 MB (up 1.5 h), 7.0 s CPU/min, worst live view 0.9 s. After 30 min
  of normal use: page 222 MB (0.2 s CPU/min), worker 1,176 MB (9.2 s CPU/min) = **1,398 MB**; worst live view 1.9 s.
  `/api/debug/memory` (tracemalloc): page max RSS 278 MB but only **7.1 MB traced Python memory** (top: tracker.py:1347
  3.8 MB, ema5.py:148 1.7 MB). So the page's ~200 MB is not Python objects: it is C-heap / arena memory kept after
  short peaks (reading the stats answers and minutes), never given back to the OS. The worker alone is already ≥ the
  old viewer. Rolled back: list emptied (1dd5c91e), tracemalloc drop-in removed, viewer rebuilt, `compute-cl` disabled
  09:45, LIVE. Note: `restart-viewers cl` while switched restarts BOTH worker and page (`compute_worker.units`).
  Ideas before a third try: run the page with `MALLOC_ARENA_MAX=2` + `malloc_trim(0)` after big answers, and shrink
  the worker (B1–B4) so worker alone < viewer.
- Rejected: fork + copy-on-write (refcounts copy the pages), page as a pure proxy (requests still wait on the build),
  numeric arrays for bars (every engine reads `Bar`; B1–B4 shrink the build anyway).

### 7.1 · Live result contract

Moved to doc 110 §2 (10 Dec 2026, owner "Plan yes"): one contract for the thin page and the shared strategy runner.

### 7.2 · Why the thin page grew 33 → 219 MB (11 Dec 2026) and the fix

The page serves the Strategies page, and `tracker._from_job` kept, for every strategy × market answer it read, the
pickled rows it was built from (`_raws`, every trade and live record) next to the answer — only report periods need
them. Fixed: the page keeps only the answer; a period request reads the rows again from the same job file
(`tracker._raw_from_job`). Not measurable in the cloud copy (its stats files total 405 KB; the T40's hold the live
records), so the retry measures it: start the page with `TG_TRACEMALLOC=1` (systemd drop-in `Environment=`) and read
`/api/debug/memory` (top lines holding memory) at 0 and 15 min. Gate unchanged: page + worker ≤ the single viewer.
Also: `feedguard restart-viewers` no longer waits out its deadline when a restart came back between two looks.

### 7.3 · After the second rollback (11 Dec 2026): the split cannot beat one viewer; publish from the viewer instead

Second crude try (09:45 IST): page 222 + worker 1,176 = 1,398 MB vs 1,137 MB single viewer. Tracemalloc on the page
traced 7.1 MB at a 278 MB peak, so the page's size is C-heap kept by glibc's per-thread arenas after big responses
(each request is a thread), not Python objects. Offline reproduction (fake worker sending 2.4 MB views, 480 forwarded
requests, 16 at a time): page 28 → 45 MB; with `MALLOC_ARENA_MAX=2` 28 → 34 MB.

The deeper point: the worker IS the viewer (same code, same history, same build, same replay days), so worker ≈ viewer
and page + worker > viewer whatever the page weighs. The split only saves memory once the build itself shrinks
(B1–B4) or the history leaves Python objects. What the strategy runner needs (doc 110 §2) is `md:live`, not the split.
So, built and switchable, nothing listed:
- `"publish"` in `live/compute_markets.json`: that market's single viewer publishes `md:live:<m>` + `:built` itself
  (same `LivePublisher`, chained after any shadow digest). One process, one history owner, zero extra memory beyond
  the JSON per build (measure: build timings + RSS before / after).
- `"worker"` (the split) stays in the code for after B1–B4 / a RAM upgrade.
- Owner decision pending: publish from the viewers (recommended) vs keep trying the split; and `MALLOC_ARENA_MAX=2`
  for the Sentinel units (offline: −11 MB on the page test; in the viewers it may return more, measure on one market).

### 7.4 · Why the charts are back at 1.1–1.6 GB (28 Dec 2026, measured; the fixes are in §7.5)

Asked after the Feed Guard spent its 6 automatic restarts. T40 at 17:31 IST: crude 1,128, natural gas 1,254, NIFTY 1,222, silver 1,323,
gold 1,277 MB (gold only 36 min after a restart), 5.6 GB available, 4.0 GB swap. Reproduced in a cloud copy with the real crude
history and a made-up recording to 28 Dec (older crude minutes shifted 56 days), `LiveSource.rebuild` minute by minute:

| crude chart after 6 builds | memory | one build |
|---|---|---|
| recording 2 days past the frozen history's end | 582 MB | ~3 s |
| **today: 55 days past it** | **976 MB** | **~8 s** |
| history's end moved to 26 Dec (same minutes in total) | 712 MB | ~4 s |
| small waste removed, end not moved | 794 MB | ~8 s |
| both | 573 MB | ~4 s |

1. **Main cause: the frozen ("gated") history still ends on 3 Nov (gold: 10 Oct)**, so every minute since counts as live. A live minute
   costs ~5 KB against ~0.9 KB for a frozen one and is worked through again on each build: about +7 MB per chart per day, and builds
   get slower. A restart cannot clear it.
2. **Waste:** every build makes a new `Bar` for every live minute (`candle_bar`), the merged minutes are held twice (`merged_m1` in the
   build, `merged_m1_cached` for the page), index lists are built that nobody reads, and ~100 MB of freed memory is not handed back
   (`malloc_trim`). Removing all four gave the same answers hash on crude (live views, scroll-back, live days, EMAs).
3. **Hours of running:** 976 → 1,045 MB over 40 builds, slowing down; most of the start-up rise is over in ~10 builds.
4. **Fixed EMA lines are kept until restart:** a 1M EMA adds ~80 MB in market hours, ~150 MB with "Include Sat & Sun", ~290 MB with
   every candle (`State._fema_wk` is never dropped). Whether the owner's charts use those modes was not checked.

**The guard's limit is wrong for this machine** (`feedguard/speed.py`): swap above 4,000 MB alone counts as low memory, even with 5 GB
available. Used swap is not pressure: pages stay there after the shortage is over. Replayed with today's figures: 6 restarts in 24 h
and 1,435 log lines + message edits, because the text carries the minute and the megabytes, so it always "changed".

**Proposed:** (a) guard: judge by available memory plus real swapping (`/proc/vmstat` pswpin), log only when the state or a step
changes; (b) the four waste fixes, plus dropping EMA rows nobody asked for lately; (c) the chart's own history end moves forward
(weekly, off hours) in a file of its own: the research cache, its dataset id and the sealed periods stay untouched. Open point in
(c): saved past days show zones only for the development period, so days since 3 Nov must keep their live zones; prove with
`viewer/answers.py` for each market before switching. NIFTY (history ends at the last midnight when it started) was not reproduced.

### 7.5 · Built 28 Dec 2026 (owner 17:57 IST, card: "All three fixes")

**Guard (a), built.** Low memory = under 1,500 MB available, or under 3,000 MB available while the machine really reads memory back from
swap (≥ 1 MB/s, `/proc/vmstat` pswpin), for 5 minutes. Used swap alone never counts. An open incident writes a log line when its state
or steps change, or every half hour; its Telegram message is still edited each minute.

**Wasted copies (b), built.** One `Bar` per live minute (`LiveSource._bar_of`); the build and the page share the merged minutes; numbers shared in
`LiveCache.load`; an entry uses its bar's own time and a close is the next entry's open (`SessionSeries`); lookup lists built only when
asked; `BarRows` reads the build's candles instead of holding a list; freed memory given back after each build (`gc_watch.trim`); EMA
lines nobody asked for in 30 minutes are dropped (`State._drop_idle_fema`). Cloud copy, made-up recording to 28 Dec, after 6 builds:

| chart | before | after | answers old = new |
|---|---|---|---|
| crude | 976 MB | 639 MB | identical |
| natural gas | 1,012 MB | 652 MB | identical |
| silver | 1,116 MB | 754 MB | identical |

"Identical" = one hash over `viewer/answers.py collect` (live view in 3 candle modes, scroll-back, bias, live days, past-day sample, EMAs).
Gold and NIFTY need the database and were not compared here.
**Live on the T40 since 28 Dec about 21:16 IST;** 28 Dec 18:37 → 29 Dec 07:53 (after about 10.5 h): crude 1,324 → 884, natural gas 1,284 → 886,
silver 1,223 → 927, gold 1,356 → 1,138, NIFTY 965 → 797 MB (together 6,152 → 4,632, a quarter less); no low-memory incident. Growth per day falls from ~7 to ~5 MB a chart (crude).

**History end moved forward (c), NOT built: it does not give the same answers.** Tried on crude with the end at 26 Dec: 478 MB
and about half the work a minute, but the live view changed: zones known 25 s earlier, some zone setups with another bias, stop or risk
(15M / 1H labels "insufficient" near the new start), 4H volatility "unknown" → "normal" in places. The old days, their labels and the
older zones are exactly what costs the memory, so keeping them keeps the cost. The real way on is B1–B4 (bar by bar) or more RAM.

### 7.6 · The leg rows (116-1) and the NIFTY viewer's memory, 29 Dec 2026

T40 after the chart restart of 29 Dec evening: NIFTY 1,136 MB (up 5 min), gold 980 MB (up 3 min, it shows no leg rows). The old NIFTY
process stood at 624–666 MB after ~21 h. Measured in a cloud copy (`2b3e728a`, his stored Story of v69, Redis replaced by a stand-in):
viewer code alone 30 MB → 31 MB after the first leg answer (`ir_eval` and `builder` are loaded with it) → 31 MB after 300 answers → 33 MB
after 400 more on 8 threads; 0.3 ms an answer, 6 KB each; `viewer/legs_rows.py` keeps nothing. **So the leg rows add about 3 MB, not 450.**
Likely, not proven: both figures are RSS, which leaves out what the machine has moved to swap, so an old process looks smaller than a new
one; a fresh start also holds its start-up peak. NIFTY was 965 → 797 MB on 28–29 Dec by the same measure. To settle it: VmRSS + VmSwap of
every viewer, read once at least an hour after the restart. Compare viewers by RSS + swap at the same age, never by RSS alone.

Second look, T40 20:42 IST (1.5 h after the restart, swap 0 for all five; RSS / peak MB): crude 768 / 993, natural gas 832 / 1,040,
NIFTY 1,118 / 1,183, silver 880 / 1,115, gold 1,106 / 1,364. NIFTY is flat, not growing. The old process ran `64b18472` (restart of
28 Dec 21:15). Between that and `2b3e728a` nothing that loads or builds NIFTY's history changed (`viewer/state.py`, `live/`, `data/`,
`store/`, `instrument/`: no diff; it still loads from 1 Jan 2025, `viewer_from`). The Python changes a viewer runs are the leg rows (~3 MB)
and `context/bias_record.sync`, which writes older label runs to MySQL and keeps nothing. **So no code cause was found; the real rise is
unknown, because the old process's swap was never read.** Next time: RSS + swap BEFORE the restart too.
Possible saving, not built: NIFTY's minutes come from MySQL with one `Decimal` per field, so the shared values of step 1 (§7) never
reached it. With 194,625 made-up minutes of NIFTY's size, the loaded history took 185 MB, and 74 MB with shared values (about -110 MB).
The sharing has to happen as the rows are read; needs the owner's yes and answers compared on the T40.
