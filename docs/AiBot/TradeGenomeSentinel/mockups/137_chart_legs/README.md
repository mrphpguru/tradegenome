# 137 · Multi-leg trades in the Sentinel chart

Clickable drawing on the real chart page: https://claude.ai/artifact/HzKJ2QVofKhZWTG1vokMN8 (private). **Approved 29 Dec 2026, 15:50 IST** (sent 14:27 IST); built by the dev1 account the same day, `docs/TODO.md` 116-1.

**Building it: read [BUILD.md](BUILD.md) first** (files, what must stay, traps, tests).

**His words, 29 Dec 14:18 IST:** "All good but not sure abt the chart view of trade type option, hybrid , trade which last week months".

- Same chart, same three views. Under the candles: a trade picker, a row for each leg, and "Your money". On a phone one row at a time.
- **Options only** (NIFTY straddle, paper trade of 28 Dec): a row for each leg; a leg entered again stays in its row.
- **Hybrid** (example, option prices calculated): the future is shaded on the candles, the put has a row.
- **Weeks and months** (RSI 52/32, tested trade): opens as a whole. Whole trade / Month / Week, or Whole trade / Week / Day for a trade of some days, choose the candle size (1D, 4H, 1H, 5M). Session bands give way to week and month marks at 4H and 1D. Totals by month and week. A replaced leg stays in one row ("replaced n times").
- Nothing after the replay moment is shown, also not in the totals.

**To keep when building:** `story.js` `hold()` pulls the chart back to step 1 for about 12 s, so a chosen span must end that hold. Day names on the 1H chart need a minimum distance (88 px). The Story's "back to the story" button must not cover the candles on a phone.

29 Dec 14:43 IST he wrote "It is not opening any thing". Found and fixed: the trade list closed by itself right after a tap (a redraw and the page's own clicks closed it), its top was cut on a low screen, and the chart library came from another site. The list now hangs on the page itself, only a real tap closes it, the library is in the page, and the page says so when prices are still loading. Keep these when building.

**Files:** `added137.js/.css` (rows, picker, spans, shading), `added.js` (coach words, month and week list), `multi.html` (multi view with leg and money panes), `standin.js` (answers in place of the server), `mk.py` (makes the example data). Prices are NOT in git: the whole folder is in the project files, `chart-legs-137/m137.tgz`.
