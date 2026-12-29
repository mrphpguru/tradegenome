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
- **A trade of several legs** (doc 116-1, drawing 137): on the NIFTY chart `static/legs.js` draws a row for each leg and Your money under
  the candles from the story's `position` (RSI 52/32: `alerts/rsi5232.py`; builder rules: `irpaper|v<version>|<signal ms>`, `viewer/legs_rows.py`
  reads the Story `sentinel@stories` made, `alerts/stories.py`, doc 116-2: at the open, on every leg change, each 5 min, each minute while
  someone looks, at the close and once more an hour later; kept 30 days in Redis). 202 = it is being made, the page asks again. The builder's page and the public lab do not load legs.js.
- **Served at** `GET /api/story?id=trend200|f1|short|<break ms>` (viewer, gold), from minutes at most 20 s old.
- **Drawn by** `viewer/static/story.js` on its own canvas over the candles (`#storyfg`). The chart computes nothing
  about the market.

## 5 · Every strategy (19 Nov, second pass)

Every strategy card's "Show on chart" opens its story (`STORY_KINDS` in alerts/__main__.py). Each engine tells its own
trade in the same shape, and the view, panel and replay are shared.

| Strategy | Engine | What it draws |
|---|---|---|
| EMA200 trendline F1 | `trend200.story` | §2 |
| EMA5 | `ema5.story_of` | gap candles **G** with their size above / below EMA5, the return candle (its % past the EMA), the confirm candle, "Ready if ≤" and "Cancel ≥" levels, the SL from the setup's own high / low + buffer, the 1R target |
| EMA5 near miss | `ema5.story_of` (`ema5_near|…`) | the same, gaps **g** under the filter in grey, "⚪ Not a setup" in the panel, the gap check ✗, the trade followed as if taken (recorded only) |
| EMA buy 15M | `emabuy.story_of` | EMA5's story on 15M / EMA34, plus its own trade: the ATR skip check, 1R (no target: the SL goes to the entry), the 3-candle 15M trail as the SL path |
| RSI 52/32 NIFTY options | `rsi5232.story` (NIFTY, doc 104 §3) | the signal and exit 1H candles outlined, each option's strike as a segment from its opening to its closing candle; the panel tells every day held in plain words (NIFTY, distance to the sold strike, both options' NSE closing prices, money so far), the bet, the result with / without the insurance, each option = the backtest file, money-by-day and RSI charts |
| FVG after CHoCH | `Engine.story_of` (natgas, crude) | the swing broken (HL / LH) with the CHoCH level, the 15M CHoCH candle, the swing the SL sits beyond, the 3M FVG box, the limit in its middle, the 1R target; place / fill / result / cancel / no trade / skipped steps |

**Sources.** The minutes are the loop's own: EMA5 uses 3 days of the recorder, EMA buy 7 days, FVG its 21 days, and
the trendline 21 days with the database. Each is read at most every 20 s.

**Opening point.** A story opens at its engine's focus (`focus_ms`) or its first drawn point. Labels always stay inside
the chart, and the price axis keeps the entry, SL and target on screen.

## 6 · Notes and entry points (20 Nov)

- **Your notes**, in the panel: "what you saw, what you learned".
  - `POST /api/story/note` saves a note in the decisions record on the card's trade (`decisions/core.story_row`: the
    step that asked Left / Took, else the newest step), with source "story". A Telegram reply saves the same way.
  - Notes show in the panel (Telegram replies included), in Your decisions and in the reviews.
  - A near miss takes notes on its card (`KEYS["ema5_near"] = "card"`). It is listed as "Note only, not counted",
    so the record's numbers do not change.
- **Opening a story in the app.** The story id is the strategy plus the trade's own key, e.g. `ema5|short|<return ms>`,
  `trend200|f1|short|<break ms>` or `ngfvg|<CHoCH ms>`.
  - **Alerts → History:** "📖 Story on the chart" on each strategy row (`board.group_cards` story_url).
  - **Strategies page:** "story ↗" on each trade within the engine's window (EMA5 3 days, EMA buy 7, FVG and the
    trendline 21); older trades keep "chart ↗".
  - **Your decisions:** the time link opens the story, within the same windows.
  - **Telegram:** every message of a strategy card opens the story (the card, each step reply and the pop-up).
