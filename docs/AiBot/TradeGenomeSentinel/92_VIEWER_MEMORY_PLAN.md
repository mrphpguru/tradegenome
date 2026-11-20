# 92 · The market viewers' memory and stalls (plan for the owner)

Docs/DESIGN_SYSTEM.md F48 (memory) and F53 (stalls), measured 20 Nov 2026. **Owner, 20 Nov: A, then C.** MySQL stays on the hard disk for now (moving it to the SSD is kept on the list for later).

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
