# 89 · Trade story: the Story view

Owner, 19 Nov 2026: "This trade I want to see in detail, how it started and how it is progressing … a proper trendline,
the candle that broke it, a proper SL line so it is clear whether it is a structure high or fixed … the trade is a story,
and our chart must make anyone understand, play around and learn from it."

## 1 · What it is

A third view on the chart page, beside Trading and Analysis. It shows one strategy trade and nothing else, in Live (an
open trade updates every 30 s) or in Replay (only what had happened by the replay time is drawn).
- **Opens from:** a strategy card's "Show on chart" on Telegram (`?story=<card id>`).
- **Leaves:** "← … view" returns to the view you came from.

## 2 · What it draws (EMA200 trendline F1, first)

| Element | How it reads |
|---|---|
| Flat line | A yellow segment through the two 15M swings that made it, ●1 ●2 numbered dots, from point 1 to the break. Its name sits on the line's open side. |
| Wick through | A small grey dot, "wick, no close": the line held. |
| Break candle | Outlined in pink: "Break · close 3725.55". |
| EMA200 | A violet line. When it is far from price, a note says where: "EMA200 3778 ↑ above the chart". |
| Entry | A white line from the entry minute: "Entry 3725.56". |
| First SL | Starts at the candle it comes from (a red dot on that 1M high), then the level: "SL 3745.10 · structure high". |
| SL path | A red dashed step line. Each step is labelled (SL 3724.56 at +1R, 3706.02 at +2R, the trail moves). |
| 1R 2R 3R | Faint green levels, where the plan moves the SL. |
| Now / exit | Now in R on an open trade; the exit with its R on a closed one. |

- **Tips:** hover or tap any element for one line on what it is and why.
- **Layers:** line & break, EMA200, entry & SL, R levels and steps each switch on and off.
- **Labels:** never overlap one another or the line's dots.

## 3 · The panel

- **The story:** each step is a button that lands on its candle, zoomed and marked. It uses the finest timeframe
  whose loaded candles reach that time. In Replay, steps still to come are dimmed.
- **What the rule saw:** the rule's checks, ✓ / ✗, with their numbers (flat within 0.25 ATR, every close below
  EMA200, the break close, the strong break, the SL size).
- **Facts:**
  - best and worst R;
  - time in the trade;
  - the break's distance from EMA200;
  - the risk in pts and ATR.
- **Buttons:** ▶ Replay from the setup (the break's day, from a little before the line's first point, the whole
  trade's width so candles appear at their normal size) · ● Live · Whole trade.

## 4 · Where the drawing comes from

The engine tells its own trade: `alerts/trend200.py` `story(P, x)`, from the same rows that sent the alerts, plus the
SL's own candle and each trail move's swing.
- **Shape**, shared by every strategy: lines, touches, candles, series, levels, path, steps, checks, facts, now.
- **Served at** `GET /api/story?id=trend200|f1|short|<break ms>` (viewer, gold), from minutes at most 20 s old.
- **Drawn by** `viewer/static/story.js` on its own canvas over the candles (`#storyfg`). The chart computes nothing
  about the market.

## 5 · Next

1. EMA5 (gap candles, return, confirm), EMA5 near misses, EMA buy 15M, FVG after CHoCH: each engine's own `story()`,
   with the same view, panel and replay.
2. A note box on the story, saved on the trade's card and in Your decisions.
3. Entry points in the app: Alerts History, the Strategies page, Your decisions.
