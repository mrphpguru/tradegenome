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
28 Dec 2026 (doc 96 §7.4): charts are heavy because the frozen history still ends 3 Nov (gold 10 Oct); each live minute costs ~5 KB
against ~0.9 KB and slows the build. Crude copy: 976 MB today, 573 MB with the end moved + four waste fixes. Restarts do not clear it.
The guard's swap > 4,000 MB rule fires with 5 GB available (false alarm). Nothing changed yet: the owner's yes is needed.
