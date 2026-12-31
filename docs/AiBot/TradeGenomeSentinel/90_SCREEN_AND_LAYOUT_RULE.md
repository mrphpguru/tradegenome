# 90 · Screen and layout rule

> The layout chapter of the design system, `docs/DESIGN_SYSTEM.md` (DS-1, approved by the owner on 20 Nov 2026).

The owner, 20 Nov 2026: "Why can't I have multiple charts on a desktop or laptop, like TradingView? I trade
multiple instruments, so we must have the option to split the screen … We must have a proper design rule, so the
same work is never redone. Suppose in future I buy a 65 inch, then we redesign again."

The owner is right. Mockup 90 v1–v3 designed for each screen ("laptop", "32 inch", "TV"). That is the mistake this
rule removes: **we design for space, never for a device.**

**Mockups:** [95](mockups/95_multichart_links_mockup.html) several charts, linked (built) · [90 v2](mockups/90_chart_desktop_mockup.html) desktop chart page (partly). Owner's words: [mockup list](mockups/README.md).

## 1 · The rule

| # | Rule |
|---|---|
| R1 | **No device in the design or the code.** There is no "laptop", "32 inch" or "TV" layout. A screen is only an amount of space. A 65 inch, an 85 inch or a second monitor needs no new work. |
| R2 | **The chart page is a grid of chart panes.** One pane is just the 1-pane layout. Each pane has its own market and timeframe. |
| R3 | **A pane decides its look from its own size, not the window's** (CSS container queries). Three looks only: **compact** (< 760 px wide: built from today's phone look, which the owner likes for its compactness), **regular**, **wide** (≥ 1600 px). A pane in a 4-chart grid on a 32 inch looks like a laptop chart; a single pane on a phone is the phone chart. |
| R4 | **The page never scrolls on the chart screen.** Panes fill the window (100dvh). No fixed pixel heights anywhere (today's `#chart { height: 420px }` is what makes the laptop scroll). |
| R5 | **Candles keep their size** (18 px a bar, the big-candles rule). More space shows more history or more charts, never fatter candles. |
| R6 | **Text size is one setting, not a design**: Small · Normal · Large · Extra large (Extra large for a TV across the room). Browser zoom is respected. Everything is in rem, so one setting scales the whole app. |
| R7 | **Layouts**: 1 · 2 side by side · 2 stacked · 3 · 4 (2×2) · 6 (3×2) · 8 (4×2). The picker shows only the layouts whose panes stay at least **480 × 300 px** on this screen, so a phone offers 1 or 2 stacked, a laptop up to 4, a big screen 6 or 8. No per-screen list to maintain. |
| R8 | **Links between panes**, as on TradingView: sync crosshair and time (replay moves every pane), link a market group (change GOLD in one pane, the linked panes follow), sync timeframe. Off by default except the crosshair. |
| R9 | **One toolbar for the active pane.** Click a pane to make it active (outlined); the timeframe, layers, drawing tools and side panel act on it. Each pane carries only its name, price, coach chip and position in its corner. |
| R10 | **Saved layouts by name**, e.g. "Morning · four metals" (4 markets, 15M) or "Gold MTF" (gold 3M · 15M · 1H · 1D), remembered on this device and openable from any device. |
| R11 | **The "Wall" is a saved layout, not a design**: 4 panes, text Extra large, tools hidden. |
| R12 | **Side panel and drawing tools push the panes, never cover them**, and close themselves when they would push a pane under 480 px. |
| R13 | **The gate for every new screen or change:** screenshots at 400 px, 768 × 1024 and 1024 × 768 (a tablet, both ways: owner 31 Dec 2026), 1366 px, 2560 px and 3840 px at 200% must all pass (no page scroll, no overlap, no clipped text) before it ships. A test does this. |
| R14 | **One stylesheet for the whole app.** Colours, type sizes (rem), spacing, the text-size setting, the pane looks and every shared piece (chips, buttons, panels) live in one file, `tg.css`. The chart page, the Strategies page, the home pages and the TradeGenome login pages all use it. A page may add only its own layout, never its own colours or sizes. |

## 2 · What this changes underneath

Today each market is its own page on its own viewer (gold 8766, silver 8772, natgas 8768, crude 8774), so one page
can only ever show one market. Under this rule:
- **The page:** one chart page that holds panes.
- **A pane:** a component that reads its market from that market's viewer API, through the app's routes (app map,
  no hard-coded ports).
- **The engines** and the per-market viewers stay as they are; they become data sources.
- **Today's single-market page** becomes the 1-pane layout, so every link (Telegram, stories, alerts) keeps
  working.

## 3 · Build order (after approval)

| Phase | What | Result |
|---|---|---|
| L0 | One stylesheet (R14): move the chart page's and the Strategies page's colours and sizes into `tg.css`, with one set of names | one change of a colour or size changes every page |
| L1 | Fluid page: R4, R5, R6, R13 on today's chart page | the laptop scroll and overlap gone; works on any size |
| L2 | The pane component + layouts 1 / 2 / 4 (R2, R3, R7, R9) | several markets on one screen |
| L3 | Links + saved layouts (R8, R10, R11) | TradingView-style working sets; Wall |
| L4 | 6 / 8 layouts, side panel per pane (R12) | big screens fully used |

**The phone follows this rule like every other screen.** It is not exempt: it is the compact look of a single pane (R3), keeps the compactness the owner likes, and changes whenever the rule needs it to (owner, 20 Nov: "I like the compactness, but it must follow our design rule").
