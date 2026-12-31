# 140 · Three screens, one question each (phone)

Clickable drawing, phone first: https://claude.ai/artifact/GabCVgabQ8B5PWBo3ozKSU (private). **WAITS for the owner: do not build.** His RSI trade is read from his pictures of 31 Dec (candles and RSI line approximate); the straddle is the real one of 28 Dec. Prices (`data.js`) are never in git; the makers `mk.py` / `mkp.py` and the numbers are in the project folder `trade-view-140-draw/`.

**His words, 31 Dec 2026**
- 15:16 IST (two pictures of the live Trading view): "1st circle what is those line not clear. And 2 nd circle Space not properly utilized. Like what is your money if not displaying any thing why there. When we can select strategy from then why 2 box and all. In 2nd pic nothing is clear, The 2nd Circle what it try to say no one can understand. You have to think in deep so that anyone can understand what is going one and easy to understand story".
- 15:42 IST (first version, which mixed Story into Trading): "Is this a trading screen or story screen or analysis screen. Now everything is confused between the purpose of these 3 screen".
- 15:49 IST (the header): "Do not like header. I like 3 row header as right now we have no more row we can modify using all modern tech like drop down, megs menu , side drawer etc but header must be 3 row max".

**The header is three rows at most, on every screen.** Row 1: market and price (opens the menu of all markets), live or a past day, alerts, one button for the side drawer. Row 2: timeframe (one small menu) and Analysis / Story / Trading. Row 3: the subject of the screen: strategy and money, or the trend in Analysis. Every other control of today's header (trades, positions, several charts, drawing, chart settings, candle times, legend, feed, theme) stands in the side drawer; nothing is removed. The sentences stand under the candles.

| Screen | Its one question | Shows | Never shows |
|---|---|---|---|
| Analysis | What is the market doing? | One sentence on the trend, candles, day levels named in a list with their distance | A trade, his money |
| Trading | Do I have to do anything now? | One strategy button, money now, the answer in words, what ends it, both options now, next check | What happened earlier: no steps, no "trade began" line |
| Story | What happened, and why? | Where the trade began, the move since then, numbered steps, play again | A button to act |

- **Trading with no trade open** says what the strategy waits for and shows how near it is.
- **The strategy button** lists open and closed trades; the boxes per trade (116-3), "All" and the leg tabs go. A closed trade opens in Story.
- **A strike** is drawn only when it is on the chart. **Names of levels** stand in the list, never on the candles; prices stand on the price axis.

**To keep when building:** version 0.2 stands in the list too; money day by day in the Story needs real prices; 360 x 700 is the real height; nothing covers the candles; no advice words; reuse `legs.js`, `story.js` and `app.js`.
