# Mockup 136: Markets with MCX, and the Strategies page of one market

BUILT 28 Dec 2026 ("Build it as shown", 17:54 IST): `home/static/markets.html`, `home/desk.py`, `home/prices.py`. The drawing he sees (private, it holds prices): https://claude.ai/artifact/4256wUqrvh9kmcFMiVCmau

Owner, 28 Dec 17:34 IST: "suppose I click nifty from market … and click on strategy under nifty / Then the page is correct / Check share your thoughts".
17:37 IST: "Yah we need to and i market page must include MCX too / As it is our new market".

`pages.js`, `pages.css` = the two pages in Sentinel's own shell and tokens. `build.py` puts them on the real `tg.css` and `tgshell.js`:
`python3 build.py <answer of /api/today> <answer of /api/strategies> <minutes file> <out.html>`; "20 on NIFTY" is made up.

**Markets:** one sentence (trades open, money), All / NSE / MCX / Crypto, one row a market: price, change, small line, strategies and open
money, then Strategies / Chart / Replay / Alerts. MCX has no chart button until the T40 has 32 GB. Latest alerts and the strategy
list leave the page (they have their own); quick links, experiments and docs become five rows under More.

**Strategies of one market:** title = the market switch. Three figures: open now, finished today, paper so far, all in rupees.
Running now: open first, then finished today, then waiting (8 and 5 at most, the rest behind a tap). A row says what it does now, its
paper record, its test, and one verdict in plain words; under 10 trades "Too early to judge". Tap = the strategy's own page; Story =
the trade. Tested, not running: folded. "All strategies" = one line a market.

**As planned before the build** (extend, no second list): rows from `coach/trades.py` as Today; records from the numbers the tracker job already
writes, never worked out in the request (`/api/strategies` took 3.6 s, the page 19 s on 28 Dec); the page moves to the home server, the
old address of each chart leads to it. MCX prices from `options/series.py` in the home server's background refresh (0.01 s a market).
The previous close comes from the SAME contract (across a roll `front_minutes` gives the old contract's), and NIFTY minutes are cut to market hours.
