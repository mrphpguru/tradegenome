# Mockup 135: Today when many strategies run

BUILT 28 Dec 2026 (owner 16:43 IST: "Ok Build it"): `home/static/today.html`, `coach/trades.py older()`, `home/today.py`. The drawing he sees (private, it holds prices): https://claude.ai/artifact/Y6199ascwbFNDWk3Ar2Ehy

Owner, 28 Dec 16:37 IST: "Have you thoughts if strategy list grow how you handel all here … We might have many startegey inany instrument … Planning is not perfect".

| File | What |
|---|---|
| `today_many.js`, `today_many.css` | the new middle of Today, in Sentinel's own shell, tokens and rows |
| `build.py` | puts them on the real `tg.css` and `tgshell.js`: `python3 build.py <answer of /api/today.json> <out.html>`; the 40-strategy set is made up |

Rules of the page (nothing on it grows with the number of strategies):

1. Coach sentence and the five beats stay first (frozen order). Many trades: a count, then only the ones that need a look.
2. **Open now:** at most 5. First: cannot run, near its loss limit. The rest behind one tap. Total of the open trades.
3. **Can start next:** the next 3 with their times.
4. **Markets:** one row each: counts of open / finished today / waiting / cannot run and the day's total. Tap on the
   market = its chart as today; tap on the counts = its strategies, at most 6, then the Strategies page for that market.
   Above 6 markets, the quiet ones fold into one line.
5. **What happened:** one entry for each event, a trade's steps folded.
6. All / NSE / MCX / Crypto filters 2 to 5, never the coach.

How it was built: extend `home/today.py` and `coach/trades.py`, no second list. The older engines (EMA5, FVG, Asia box …)
must come as trades too, from `strategies/registry.json` + the alert state; today they are only the market's one line.
Their R result needs rupees at the paper size, or the totals leave them out. "From its loss limit" and "close to its stop" show from 80 % of the way (`NEAR`); words on the page only, no alert.
