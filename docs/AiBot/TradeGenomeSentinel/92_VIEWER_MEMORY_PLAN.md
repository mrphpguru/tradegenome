# 92 · The market viewers' memory and stalls (plan for the owner)

Docs/DESIGN_SYSTEM.md F48 (memory) and F53 (stalls), measured 20 Nov 2026. **Owner, 20 Nov: A, then C.** MySQL stays on the hard disk for now (moving it to the SSD is kept on the list for later).

**Owner, 20 Nov evening: micro workers, built for memory first (NIFTY and BANK NIFTY are planned), accuracy must not change.** See §5 for the measured breakdown and the order that follows from it.

## 1 · What was measured

| | |
|---|---|
| Memory | Six viewers, one per market: gold 3.0 GB, silver / BTC / ETH ~2.0 GB, natgas 1.9 GB, crude 1.7 GB, about **13 GB of the T40's 16 GB**. Idle pages and MySQL's data get pushed to swap. |
| Not a leak | Handing freed memory back to the system saves 4 %. Smaller candle objects (`slots`, done) save 1.5 %. |
| Where it goes | Crude, as an example: ~1 GB after its start-up build (the whole 1-minute history, every timeframe, every fact, regime and zone, as Python objects), plus ~0.7 GB once the live feed runs. |
| Stalls | The viewer that serves the page also rebuilds its live layers, in one Python process (one CPU at a time). Sampled every 2 s: 25–120 ms, a rare 1.4 s; once a chart load took 77 s. |

## 2 · Options

| Option | What changes | Memory saved | Stalls | Work | Risk |
|---|---|---|---|---|---|
| **A. Build in a worker process** | Each viewer's heavy builds (start-up facts, live rebuilds) run in a child process; the web part only reads their result | the build's working memory is freed after each build (est. 30–40 %) | **gone**: serving never waits for a build | medium (1–2 days) | low: same results, different process |
| **B. One shared candle store** | The six viewers read candles from one shared file (memory-mapped arrays) instead of each holding Python objects | est. 50–60 % on candles | — | larger (3–4 days) | medium: every layer reads candles differently |
| **C. Replay layers on request** | Facts, regimes and zones for a past day are built when that day is opened, not all at start-up; a small cache keeps recent days | est. 40–50 % | start-up much faster | medium (2 days) | low–medium: the first open of an old day takes a few seconds |
| **D. More memory** | 16 → 32 GB in the T40 | everything fits; MySQL can have its 1 GB cache (F51 option B) | — | none (hardware) | none |

## 3 · Recommendation

**A first, then C.**
- **A** removes the stalls and frees the build memory.
- **C** stops holding every past day in memory.

Together they should bring the six viewers from ~13 GB to roughly 6–7 GB, enough for MySQL's 1 GB cache.

D is the cheapest if a memory upgrade is easy to buy. It doesn't fix the stalls, so A is still worth doing. B is the deepest change; keep it for multi-chart if eight panes over six markets need it.

## 4 · Building A (owner chose A, then C)

**Step 0 (done 20 Nov).**
- **Rebuild timings exposed:** every viewer reports its last rebuilds at `/api/live/build`.
- **Shorter thread switching:** threads switch every 1 ms instead of 5 ms, so page requests are answered while a build runs.

Gold after the step, measured over a minute of samples:
- **Response time:** median 20 ms (about 50 before), 90 % under 63 ms. One 3.1 s spike, during the heavy first rebuild after a restart.
- **The first rebuild after a start:** 52 s for facts, 139 s for the multi-timeframe layer.
- **Later rebuilds, back to back, ~12 s each:** facts 4.7 s, multi-timeframe 1.9 s, zones 5.4 s. The zones are recomputed in full every time.

**Step 1, measured (20 Nov).**
- **Reusing the zones on unchanged input was tried and removed:** it never hit. The live build doesn't run back to back. It runs once per new completed minute (the feed counts only completed minutes), so every rebuild has new input.
- **Gold's real cost per new minute:** facts 5–13 s, multi-timeframe 2–11 s, zones 5–9 s (of which setups 2.5–4.5 s). That's ~20 s of one CPU core each minute (the 39 % seen).
- **Lesson:** cutting this needs the rules themselves evaluated incrementally, the way the multi-timeframe layer already is. That means each rule's resumable path verified against full recomputation; the frozen rules don't change.

**Next steps.**
1. **The worker process (below) comes first:** it fixes the stalls whatever the build costs.
2. **Incremental zones and facts** (resumable paths with verification, like the multi-timeframe layer) after it, measured, rule by rule.
3. **A long-running worker process per viewer that owns the live build:**
   - it keeps its caches and the live minutes;
   - the web part sends only new minutes;
   - it asks the worker only for what a page shows (the window of bars, the day's facts), never the whole snapshot.

   Then serving never waits on a build, and a build's working memory lives and dies in the worker.
4. **Measure memory and stalls again,** then C (replay layers on request).

## 5 · Memory first: the measured breakdown and the order (20–21 Nov)

**Crude, measured object by object** (one viewer's state, ~1 GB of Python objects; the 1.6 GB seen in production adds the allocator's spare room and the live minutes since start):

| Part | MB | |
|---|---|---|
| Raw 1-minute candles | 231 | shared by replay and live |
| Replay candles per timeframe | 91 | |
| Replay facts and regime | 14 | |
| **Replay bias layer (regime-0.3 / struct)** | **328** | the biggest single part |
| Replay zones | 8 | |
| Live timeframes cache | 165 | the live build's resumable input |
| Live newest result | 81 | |
| Live bias store | 36 | |
| Live other | ~15 | |

**What it means.** Two-thirds is **replay**: past days that never change, all held in memory by every viewer. A live worker on its own saves little (the build's spare working memory measured ~4 %) and would need its own copy of the candles.

**The order, each step proven by the recorded answers:**
1. **A1 · the recorded answers** (`viewer/answers.py`): every request a page makes (replay days, live view in each candle mode, scroll-back, bias, live days, entry zones, fixed EMAs) at a frozen instant, compared answer by answer. Only bookkeeping (build times, check counters) is left out.
2. **Saved past days** (`viewer/replay_store.py`): a short-lived worker runs the viewer's own replay code once and saves each day; the viewer reads one day at a time. A saved set is used only while its data (the gated cache's sha256; gold also the snapshot) and its code (the sha256 of every module the build ran) are unchanged. One worker at a time on the machine, at low priority; it exits and its memory goes back to the system. Switch back: `TG_REPLAY_MEMORY=1`. After an update that touches replay code, past days say "being prepared" for a few minutes; the live chart is not affected.
3. **Live worker**: the live build and its caches in a long-running worker; the viewer process becomes thin and never waits on a build.
4. **Shared price values**: identical prices held once (exact values, nothing rounded).

Expected: crude ~1.6 GB → ~0.6–0.7 GB per market.

The T40 had no room to record beside the six viewers (the first try pushed it into swap): BTC and ETH were paused by the owner for the recordings (21 Nov).

**Step 2, proven and rolled out one market at a time (21 Nov).**
- **The check:** `answers saved-vs-viewer --market X` compares every saved day with the running viewer that still holds it in memory, over HTTP, so no second copy of the market is loaded. It needs the same gated cache file and the same replay code.
- **Crude:** 185 of 185 days identical (bars, facts, bias layer, zones, day list, facts sha256). Worker: 7.8 min, 47 MB on disk. Viewer 1,606 → 1,014 MB right after the switch.
- **Natgas 173/173, silver 247/247, ETH 261/261, BTC 261/261:** identical; switched on together.
- **Gold 226/226:** identical (built in the live checkout, which holds the MySQL access the snapshot needs); switched on last.
- **Memory right after the switch (MB):** crude 1,606 → 987, natgas 1,574 → 1,055, silver 2,025 → 1,196, ETH 1,897 → 1,036, BTC 1,965 → 1,048, gold 3,058 → 1,224. **The six viewers: 12.1 GB → 6.5 GB**; the T40 has 7.6 GB available (was ~2.7). Live consistency (live facts against the saved facts) 0 differing on every market. Saved sets on disk: 362 MB for all six.
- **The switch:** saved mode is on only for markets listed in `viewer/saved_markets.json`, each added after its check passes. It is a data file on purpose: a saved set records the sha256 of every module its build ran (`viewer/server.py` among them), so editing a module, even for an unrelated route, makes every market rebuild its set (a few minutes each, one at a time, past days say "being prepared" meanwhile). Follow-up: move the replay day logic out of `server.py` so that route edits no longer cause rebuilds.
- **A full recording** (past days plus the first live build) did not fit beside the six viewers: it pushed the T40 into swap on the hard disk. The replay-only check above needs no extra memory. The live answers are recorded for step 3.

## 6 · Step 3 (21 Nov): the stalls, measured again, and the collector first

**After step 2** (no swap any more), one minute of `/api/live/view` every second on gold, BTC and silver at once: median 34–36 ms, p90 73–86 ms, **p99 1.35–1.7 s, max 2 s**. Each market's live build still costs 20–30 s of CPU per minute.

**A likely cause, cheaper than a worker:** Python's cyclic garbage collector. A full collection scans every tracked object while holding the interpreter lock: crude's gated minutes alone are 1.9 million objects and one scan of them takes ~190 ms; a viewer holds several times that.

**Step 3a (deployed 21 Nov):**
- **`viewer/gc_watch.py`** times every collection (`/api/live/build` → `gc`: per generation count and slowest, the last slow ones, the freezes).
- **`gc.freeze()`** after start-up (gated minutes, facts, saved past days) and again after the first live build: those objects leave the collector's scans. Nothing is computed differently; frozen objects are still freed by reference counting.
- **The viewer's state moves to `viewer/state.py`.** The saved-set worker imports it, not the HTTP routes, so editing `viewer/server.py` no longer makes every market rebuild its past days. This deploy is the last one that does (sets checked file by file against the verified ones).

**Step 3a measured (21 Nov, 04:30–04:55 UTC).**
- **Past days:** after the move to `viewer/state.py` every market rebuilt its saved set once; all 1,353 days compared value for value with the verified sets: identical.
- **Collector:** before the freeze, full collections took 0.5–1.1 s. After it (3.2–4.5 million objects frozen per viewer) full collections still run about once a minute at 0.15–0.6 s, because each live build makes millions of new objects.
- **Stalls unchanged:** median 35–45 ms, p90 77–87 ms, p99 0.95–1.75 s, max ~2 s. The collector is one part; the rest is the live build itself (20–30 s of CPU per minute per market) in the same process.
- **Memory after a settled half hour (MB):** gold ~1,850, silver 1,276, crude 1,050, natgas 1,078, BTC 1,223, ETH 1,149: **7.6 GB for the six (12.1 GB before)**.
- **CPU is now the limit for more markets:** six markets × 20–30 s per minute is ~2.5 of the T40's 4 cores; NIFTY and BANK NIFTY would add ~0.8 core.

**Step 3b, the choice (owner):** a live worker ends the stalls but saves neither memory nor CPU (3–4 days, higher risk). Incremental live rules (facts, zones, entry zones work out only the new minute, checked against a full build every N minutes, the way the bias layer already works) cut the CPU that more markets need and shorten the stalls too.
