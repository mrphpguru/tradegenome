---
name: chart-memory-w2
description: Viewer memory facts and the doc 96 W2 memory-neutral plan (10 Dec 2026)
metadata:
  type: project
---
Gated 1M history costs ~1.25 KB a minute in a viewer (BTC 440k minutes = 524 MB), mostly one Decimal per price and
volume field; only ~22 % of the values are distinct. Sharing equal values inside the JSON parse (parse_float pool keyed
on the exact text) saves 146–182 MB per CoinDCX market with identical values; sharing after the parse made it worse.
Plan in doc 96 §7: step 1 loader change for every viewer, step 2 worker owns the history and the page serves its JSON.

**Why:** W2 as first written needed 1,769 MB for BTC against 1,192 MB today (both processes held the history).
**How to apply:** read doc 96 §6–7 before any viewer memory or W2 work; don't rebuild the measurement. Step 1 BUILT 10 Dec (owner "Fix"): read_cache shares values, gold 465→273 MB etc.; Step 2 BUILT 10 Dec (owner "Step 2"): --role worker/page, md:live contract, Feed Guard on the build unit; no market switched yet — switch crude by doc 96 §7 and measure page + worker vs the old viewer.
28 Dec 2026 (doc 96 §7.4–7.5): the frozen history still ends 3 Nov (gold 10 Oct), so later days are costly live minutes. BUILT (owner "All
three fixes"): wasted copies removed, crude 976 → 639, natural gas 1,012 → 652, silver 1,116 → 754 MB in a cloud copy, answers identical.
NOT built: moving the history end; tried, it changes zones, setups and labels in the live view. Don't try it again without a way to
carry those over. Still grows ~5 MB a day per chart.
LIVE on the T40 since 28 Dec about 21:16 IST: the five charts 6,152 → 4,632 MB together, measured after about 10.5 h (doc 96 §7.5).
