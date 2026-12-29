# 137 · Build notes for 116-1 (hand-over, 29 Dec 2026, 16:00 IST)

**Built** 2026-12-29 16:19 IST by the builder thread (owner 16:05 IST gave it to that thread, not the T40 one). What was made and what is not
checked yet: `docs/TODO.md` 116-1. The notes below are kept as written before the build. His words: "Drawing 137 is approved. Start doc 116, item 116-1 only. Work in your own git
worktree from the latest main … Don't edit ir_eval.py … Before a deploy, read RECENT_WORK §1, make sure no other deploy is running, and ask me first."
Written by the thread that drew it. **No product code was begun**: there is no branch to take over. Line numbers are main `870dd20a`.
"Seen" = read in the code today. "Advice" = my view, not tried.

## 1 · The one open question: where a builder trade's leg prices come from
- Seen: RSI 52/32 already gives the chart all it needs: `story.position` from `/api/story` (`viewer/server.py _story_rsi5232`, `alerts/rsi5232.py story`).
- Seen: a builder trade does not. `viewer/server.py _story_irpaper` answers 404 with a link to the builder. The paper record
  (`strategy-paper/v<id>__<market>.json`) and `legs/feed` hold legs, entries and exits, not the price path.
- Seen: the path exists in one place: the `play` block of the builder's story (`publiclab/builder.py story` → `strategies/legs_play.py build`;
  made by `sentinel@builder`, kept in Redis under `builder.story_key`). Per leg: `px`, `stop`, `parts`, `again`, `wait`, `base`; for the trade: `limits`, `steps`, `net`, `charges`.
- Advice: the viewer only READS that finished answer and turns `play` into the row shape below in one small pure function. Never run the story
  or `ir_eval` in a viewer (speed rule). When the answer is missing or old, ask `sentinel@builder` for it and say "Loading the legs…". Who makes the
  Story in the end is 116-2, not approved: do not move it now. If `play` lacks something, it comes from `legs_play.py`; an `ir_eval.py` change is only written in `docs/TODO.md`.
- Row shape the drawing uses (RSI's `position`): `{und, lot, start_ms, end_ms, net_inr, charges, limits: {profit, loss}, legs: [{name, role: sold|bought|hedge, cp: call|put|future,
  qty, open_ms, open_px, close_ms, close_px, prices: [[ms, px]], stop: [[ms, px]], again, why}]}`.

## 2 · Files 116-1 touches
| File (under `bots/tradegenome_sentinel/`) | What |
|---|---|
| new `viewer/static/legs.js` + its styles | rows, picker, span buttons, future's shading, strikes on the candles. Source: `added137.js`, `added137.css` here |
| `viewer/static/index.html` | loads it; the rows sit between `#chartwrap` and the replay bar |
| `viewer/static/story.js` | the POSITION box (about line 755 on): coach sentence for a hybrid, month and week totals (`added.js`, `MULTI`); end of the 12 s hold (line 120 on) |
| `viewer/static/app.js` | day names (`drawExchSessions`, `drawSessions`), week and month marks at 4H and 1D |
| `viewer/server.py` | the read-only answer of §1 |
| `home/static/multi.html` | only the "Multi view" button's link. Leg and money panes there are 116-8, NOT now |

The drawing overrides functions from outside (`drawSessions = …`); in the product, change them in their own file. A new file needs a "Looked first:" line in `docs/TODO.md`.

## 3 · What must stay ("without loosing any things")
Analysis, Story, Trading views · Live and Replay with the play bar · every timeframe and + TF · drawing tools · indicators, sessions, zones, levels ·
Positions, Trades, Alerts, Panel · numbered steps, "Now · step", P&L now · notes · Place, SL, Close on crypto · big candles by default · the multi-chart page.
Gold, silver, crude and natural gas charts have no leg rows: they must look exactly as today. Analysis shows no rows. RSI 52/32's paper card and its Story keep one set of numbers.
MCX has no live chart (parked by him): natural gas v5 has no chart to show rows on. NIFTY only, for now.

## 4 · Traps already met in the drawing
1. `story.js hold()` pulls the chart back to step 1 for 12 s: a chosen span or the owner's own zoom must end it.
2. The trade list closed by itself: each redraw rebuilt the rows, and the page's own `.click()` calls counted as taps outside. Keep the list on `body`, keep it open over a redraw, close only on a trusted click.
3. A list inside the rows box is cut on a low screen: `position: fixed`, a maximum height, its own scrolling.
4. The phone sheet must open at its lowest position, else it covers the candles.
5. When a leg's text wraps, the time axis slides over the rows: fit the chart again after the rows have their height.
6. Day names overlap at 1H on a phone: at least 88 px between two. At 4H and 1D session bands only hide the candles: mark weeks and months.
7. In replay nothing later than the clock may show, also not in the week and month totals.
8. A future has no row of its own: its price is the candles. A leg entered again or replaced stays in one row; each entry is its own line, never joined over the gap.
9. Before charges and after charges are different numbers: say which one, everywhere the same.
10. The crosshair gives a logical index: take the time from the bar (`S.drawn[i].t`), not from the event.
11. Colours only from the tokens (`PAL.k`, `--tg-*`), light and dark.

## 5 · How to test
- Unit: the new pure function (play → rows) on three saved shapes: a straddle with a leg entered again, a hybrid, a leg replaced twice. Rupees must equal the builder's Story to the paisa. Touched modules only.
- Real trades to open: NIFTY straddle v69 of 28 Dec (−₹2,143 after charges), RSI 52/32 open paper trade, RSI 52/32 backtest trade 173 (9 Oct to 4 Dec, +₹9,777, insurance replaced twice). A hybrid has no real trade yet: use a test rule, never his saved ones.
- Browser, with real taps: open the list, pick each trade, each span, each leg tab, Trading, Analysis (rows gone), replay forwards and back, crosshair. Widths 360, 390, 1366 and one wide; light and dark. No page errors.
- The same screens on gold: identical before and after.
- Measure the viewer's memory and answer time before and after (speed rule).
- Chart restarts are the owner's own button ("Sentinel charts" card). Static files alone need no restart; `server.py` does.

## 6 · The drawing itself
Open: https://claude.ai/artifact/HzKJ2QVofKhZWTG1vokMN8. Whole folder with the stored prices (never in git): project files, `chart-legs-137/m137.tgz`.
In it: `out/` = the page, `run.sh` + `shot.cjs` = screenshots, `tap.cjs` and `j.cjs` = tap tests (Playwright; paths assume `/home/user/m137`).
