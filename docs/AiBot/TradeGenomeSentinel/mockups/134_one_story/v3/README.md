# Mockup 134 v3: the coach covers every trade, inside the real Sentinel pages

The drawing the owner sees: https://claude.ai/artifact/S8JooavWpfpDBh3nUABgBi (private; it holds prices, so the data is
not in git). It is Sentinel's own `home/static/today.html` and `viewer/static/` with these additions:

| File | What |
|---|---|
| `added.js`, `added.css` | everything that is new, in Sentinel's own classes and tokens |
| `build.py` | copies the real pages and puts the additions in; shows the exact places in `today.html`, `story.js`, `app.js` |
| `standin.js` | answers `/api/*` from stored prices, only for the drawing |

What changes, by page:

1. **Today** (`home/today.py compose()`): sentence, spine and market rows also read the open strategy trades. Trigger =
   the next thing that can end a trade. A row tells each trade and its rupees; leg events join "What happened".
2. **Chart, Trading** (`/api/coach`): the RSI 52/32 trade gets a coach card like any other setup. The market sheet
   shows the open trade under each market name.
3. **Chart, Story** (`story.js posHtml`): one POSITION box for a trade of many legs: the coach's sentence, the total,
   each leg in money up to the clock, all legs together, day by day with each week's total. "Trade over" only when every
   leg is closed. The 📖 button opens the open trade's own story.

Found while drawing: `story.js holdOnTrade()` pulls the chart back to step 1 for 12 s; a story opened at a later moment
has to end that hold.
