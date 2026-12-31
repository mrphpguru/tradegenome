# DS-1 · TradeGenome Design System (the rule for every screen)

The owner, 20 Nov 2026: "Industry practice, I like all the points. It must be followed by every project. As our
project grows we have to meet the industry standard: proper rules must be defined and followed."

**Status:** rule approved 20 Nov 2026. Build (§12): **DS0 done 20 Nov**; **DS1 approved 20 Nov**; **DS2 built 20 Nov, waiting for the owner's approval**. This doc ranks above every page-level design doc.
- **Doc 83** (app design: the look, the Spine, the genome) and **doc 90** (screens and layout) are now chapters of
  this system.
- Where they disagree with it, this doc wins.

**Mockups:** [113](AiBot/TradeGenomeSentinel/mockups/113_admin_shell_mockup.html) menu and frame of every logged-in page (built) · [91](AiBot/TradeGenomeSentinel/mockups/91_phone_chart_sheet_mockup.html) phone chart sheet (built) · [138](AiBot/TradeGenomeSentinel/mockups/138_loader/index.html) the first loader (replaced) · [139](AiBot/TradeGenomeSentinel/mockups/139_loader_new/index.html) the one loader (built: look 3). Owner's words: [mockup list](AiBot/TradeGenomeSentinel/mockups/README.md).

## 1 · Scope

Every user-facing screen in this repository, now and later:
- the Sentinel app: Today, Alerts, Markets, Rules, the charts, Strategies, Your decisions, the docs pages;
- the TradeGenome login app (Laravel / Livewire): the journal, account, calendar, Today cockpit, imports;
- any future project or front end added here, such as a sidecar UI or a new app.

No page may opt out. The **phone is not exempt** either: it follows the same rules. Its compact look is one size of
the same system.

## 2 · The ten standards

Every screen must meet all ten. "Must" means a change that breaks one does not ship.

| # | Standard | The rule |
|---|---|---|
| S1 | **Design tokens** | Every colour, font, type size, spacing step, radius, shadow and motion time comes from one token source (§3). A page never writes a raw colour or pixel size of its own. |
| S2 | **Space, not devices** | Layout responds to the space it has (container queries, fluid sizes), never to a named device. The page never scrolls sideways; the chart screen never scrolls at all. Doc 90 R1–R13. |
| S3 | **Components** | Every repeated piece (button, chip, input, switch, table, card, panel, toast, tabs, chart pane, setup card) is built once (§4) and reused, never copied into a page. |
| S4 | **Gallery** | Every component is shown on one living page, `/s/design`, in light and dark, at every size. A new or changed component is approved there first. |
| S5 | **One system for both front ends** | Sentinel (plain pages) and TradeGenome (Laravel + Tailwind) read the same tokens and look like one app. |
| S6 | **Accessibility (WCAG 2.2 AA)** | Contrast: 4.5:1 for text, 3:1 for large text and UI marks. Full keyboard use with a visible focus. Touch targets at least 44 px on touch screens. Text scales to 200% without breaking. Colour is never the only signal: up and down also carry ▲ ▼, states also carry a word or icon. |
| S7 | **Visual tests** | Each page is screenshotted automatically at 400, 768 and 1024 (a tablet upright and sideways, owner 31 Dec 2026), 1366, 2560 and 3840 px (the last at 200%), light and dark, and compared on every change. A test also fails on sideways scroll, overlap and clipped text. |
| S8 | **Performance budget** | §8. Measured, not assumed. |
| S9 | **Interaction rules** | The same gesture means the same thing everywhere (§9). |
| S10 | **Decisions recorded** | Every design decision is written here, or in the chapter it belongs to, with the owner's reason and date. It is never re-decided without a recorded reversal. |

## 3 · Tokens (S1, S5)

- **One source file:** `design/tokens.json`. Every value lives in it, under one set of names.
- **How to change a token:** edit `design/tokens.json`, run `python3 design/build_tokens.py`, then (Laravel) `npm run build`. The test fails while a generated file is stale.
- **Generated from it, never edited by hand:**
  - `tg.css`: CSS variables for the Sentinel pages and the chart canvas (the chart reads them through `TH`);
  - `resources/css/tokens.css`: a Tailwind `@theme` block, so the Laravel pages use the same values as Tailwind
    classes;
  - a test that fails when a generated file is out of date.

| Group | Tokens (names from doc 83, kept) |
|---|---|
| Surfaces | `bg s1 s2 s3 rule rule-2` |
| Ink | `ink ink-2 ink-3` |
| Meaning | `accent go hold stop` (+ `-bg` tints); market `up dn`, separate from `go / stop` so a theme can change one without the other |
| Chart | `grid sess candle-up candle-dn ema-*` and the level colours, each with a light twin |
| Type | fonts `ui num voice`; scale in rem: `xs 0.75 · sm 0.8125 · base 0.875 · md 1 · lg 1.25 · xl 1.5 · 2xl 2` |
| Space | 4 px steps in rem: `1 2 3 4 6 8 12 16` |
| Radius, shadow, motion | `r-sm 6 · r-md 8 · r-lg 12 · r-full`; two shadows; motion `fast 120 ms · base 200 ms`, all off under reduced motion |
| Text size setting | Small 0.9 · Normal 1 · Large 1.15 · Extra large 1.35 (multiplies the root size; remembered per device) |

Both themes use the same names. Dark is the default (doc 83). A theme is only a different set of token values,
never different CSS rules.

## 4 · Components (S3)

| Layer | Pieces |
|---|---|
| Base | button (primary, quiet, danger), icon button, chip / pill, badge, input, select, switch, segmented control, tabs, tooltip, toast |
| Content | table (hairline), stat (number + label + change), card, setup card (doc 86 timeline), empty state ("Not enough data yet (n=X, need Y)"), loading state, error state |
| Frame | app shell (rail on wide, bottom bar on compact), top bar, toolbar, side panel (pushes, never covers), sheet (compact), focus mode |
| Trading | chart pane (doc 90), price + change, position strip, coach chip, news chip, genome (five bases), bias meter, R value, level label, story panel |

- **Sentinel:** one `tg-components.css`, plus small JS modules where behaviour is needed.
- **Laravel:** a Blade component for each piece, under `resources/views/components/tg/`, using the same class names
  and tokens.
- **One loader (31 Dec 2026, mockup 139 look 3):** `home/static/tgloader.js`, for Sentinel (through `applinks.js`) and Laravel (`app.js`,
  `lab.js`) alike: market ticks become the logo, then a strand of DNA, over the whole screen on an opaque ground. **The same for every tap**
  (owner: "Every where on click loader must be same"): another page after 200 ms, an action inside the page after 300 ms, on a chart a day, a
  story or the strategies. Only what follows a tap counts, never a poll or typing in a field. A page never draws its own spinner; a long job
  with real progress keeps `<x-tg.wait>`; `data-no-loader` keeps an element out. Reduced motion shows the still logo.
- **Every component** documents its states: default, hover, focus, active, disabled, loading, empty, error.

## 5 · Layout (S2)

Doc 90 is the layout chapter. In short:
- **Panes:** each pane takes one of three looks from its own size: compact < 760 px, regular, wide ≥ 1600 px.
- **Layouts:** 1 / 2 / 3 / 4 / 6 / 8 panes. A layout is offered only if each pane keeps at least 480 × 300 px.
- **Fit:** no fixed heights; the candles keep 18 px; one text-size setting.
- **Panels:** the side panel and tools push the panes, never cover them.

## 6 · Words

- **Descriptive, never interpretive.** The vocabulary guards (CLAUDE.md) apply to every surface.
- **Numbers** use Geist Mono and Indian formats: ₹ with lakh grouping, IST times, "20 Nov".
- **Labels** are plain words, not codes.
- **Insufficient data** says so with n.

## 7 · Accessibility checks (S6)

- **Contrast:** an automated check over every token pair, in both themes.
- **Keyboard:** Tab reaches everything in order. Esc closes a panel, sheet or menu. The chart has shortcuts (§9).
- **Screen readers:** every icon button has a label, and the chart pane has a text summary (market, price, change,
  coach answer).
- **Reduced motion and high-contrast / forced-colours modes** are respected.

## 8 · Performance budget (S8)

| Measure | Budget |
|---|---|
| First view on the T40 over Tailscale (laptop) | < 1.5 s to a usable page |
| Chart redraw (pan / zoom / a new tick) | < 16 ms a frame, 1 pane; < 33 ms with 8 panes |
| JS + CSS a page loads (compressed, excluding fonts) | < 300 KB |
| Live updates | one stream per market, shared by every pane showing it |

These are measured in the visual-test run and printed with the screenshots.

## 9 · Interaction rules (S9)

| Gesture | Means everywhere |
|---|---|
| Click / tap | open or select |
| Hover (pointer) / long-press (touch) | the one-line explanation (tooltip) |
| Double-click a chart | focus mode |
| Esc | close the top layer |
| Keys on a chart | `1`–`9` timeframes · `F` focus · `R` replay · `L` live · `[` `]` previous / next pane · `/` market search |
| Deleting | a second tap to confirm, inside the page (no browser dialogs) |
| Saving | a toast where the change happened |

## 10 · Definition of done for any UI change

1. Uses only tokens and existing components; any new component is added to the gallery and approved there.
2. The visual tests pass at the six widths of S7 (phone, tablet both ways, laptop, big monitor, TV), in light and dark; no sideways scroll, overlap or clipped text. THUMB RULE (owner 16 Dec 2026): a person also checks the live page in light AND dark, phone AND laptop, before reporting done.
3. The contrast and keyboard checks pass.
4. The performance budget is met.
5. The decision and its reason are recorded here or in the chapter.
6. A mockup was approved by the owner first, for any new screen or visible change. The mockup page itself follows these rules: it fits a phone at 360 px with no cut and no sideways scroll (owner 20 Nov: mockup 91 was cut at both sides on the phone).

## 11 · Where we stand (20 Nov 2026)

| Standard | State |
|---|---|
| S1 tokens | **DS0 done:** `design/tokens.json` is the source; `tg.css` (Sentinel) and `resources/css/tokens.css` (Laravel, `bg-tg-s1`, `text-tg-up`, `font-tg-num`, `rounded-tg-lg` …) are generated from it. Pages still to move onto it (DS3): the chart page (146 colours of its own), Strategies, the Laravel pages (own palette, Figtree) |
| S2 layout | fixed widths and heights; the laptop chart page scrolls |
| S3 components | each page builds its own |
| S4 gallery | **DS1:** `/s/design` (`home/static/design.html`, linked from Markets → Docs): tokens with live contrast, base, content and trading parts, the chart pane by its own size; theme, text size and width switches. The parts live in `tg.css` (components block, `tg-` names, rem sizes) |
| S5 one system | look aligned by hand (`tg-journal.css` overrides) |
| S6 accessibility | **DS5 done 20 Nov: every colour pair passes WCAG AA in both themes** (owner's choices, §13); the checks found 0 contrast faults on any page. Earlier: focus outline; contrast checked by a test (`design/contrast.py`). Fails today (fixed in DS5, a look change for the gallery): `ink-3` in both themes (3.1–4.1:1, it is the muted text); in light, `go` `stop` `hold` (3.3–4.6:1) and the candle colours `up` (2.1:1) and `dn` (3.4:1). No new failure may be added |
| S7 visual tests | **DS2:** `python3 design/check.py` (run on the T40 tree): 9 pages × 4 widths × 2 themes; sideways scroll, a chart screen that scrolls, clipped / off-screen / overlapping text, contrast (by colour pair), page errors; screenshots and `report.json` in `storage/design-check/latest/`, shown on the gallery's **Checks** section. Known faults sit in `design/check-baseline.json` and may only go down; anything new exits 1. Run before every UI commit (§10) |
| S8 performance | **DS2:** each check run records ready time and JS + CSS size per page (measured on the T40) against the §8 budget |
| S9 interaction | per page |
| S10 decisions | docs and memory, scattered |

## 12 · Build order

| Step | What | Done when |
|---|---|---|
| DS0 ✓ | `design/tokens.json` + `design/build_tokens.py` → `tg.css` and Tailwind `resources/css/tokens.css`; tests (`test_design_tokens.py`): files up to date, same names in both themes, contrast never worse | done 20 Nov; no page looks different. Also: the Laravel CSS build scans only code (`source(none)` + `@source` resources, app, Blade caches); it had been reading the whole repo with the bot data, 13 min a build, now 5 s |
| DS1 ✓ | The gallery `/s/design` with the base components | the owner approves the look there |
| DS2 (built) | Visual-test harness (4 widths × 2 themes, overflow / overlap / contrast checks, timings) | runs on every page, reports to a page |
| DS3 | Move pages onto tokens and components: chart page (doc 90 L0–L1), Strategies, home pages, then the Laravel pages | no raw colours left; tests green |
| DS4 (L2 built 20 Nov) | Multi-chart panes (doc 90 L2–L4) | layouts 1–8 ✓ (`/s/multi`, each pane the chart page in pane mode, market + timeframe per pane, offered only if each pane keeps 480 × 300); next: links (crosshair / time, market groups), named saved layouts (the Wall), the per-second P&L tag on its own layer (F50) |
| DS5 | Accessibility pass (labels, keyboard, ▲▼ beside colour, text-size setting) | the checks pass on every page |

Each step is approved by the owner before the next.

## 13 · Decisions

| Date | Decision | Owner's reason |
|---|---|---|
| 20 Nov 2026 | Design across every size, never for one screen; one top bar and one chart bar everywhere; the drawing tools behind ✎ on every screen; nothing shown twice (Active only / Full day lives under ⚙) | "Do not think about the laptop, think design across the size" · "Drawing bar must be hidden, click opens it, like phone" |
| 20 Nov 2026 | MySQL on the T40: write the log each commit, flush it once a second (option A): a power cut can lose up to ~1 s of commits | "Yes A" |
| 20 Nov 2026 | DS5 colours: the recommendation (1–6 B, 7 A): muted grey, light green / red / amber, light up candles at ~5:1; dark text on the light accent (token `on-accent`) | "Ur recommendation" |
| 20 Nov 2026 | Mockup 91 approved. The sheet never moves by itself: a ready setup or an SL / target hit lights the peek line instead (owner unsure; recommended because a moving layout can shift Close / Move SL under a finger, and Telegram + pop-ups already ring). Can become a setting | "Yes · 2 I am not sure" |
| 20 Nov 2026 | No screen is an exception to the rules, the phone included (F8): the phone chart page gets a pull-up sheet instead of scrolling | "Phone is not exception" |
| 20 Nov 2026 | The gallery (DS1) approved as built; the colours stay plain: one accent, green / amber / red only where they carry meaning | "Trade is storytelling and a journey, so simplicity is the best way to explain." Colour is kept for meaning, never decoration |
| 13 Dec 2026 | Admin shell (mockup 113, approved "Build as shown"): one frame for every logged-in page (Today, Calendar, Broker import moved onto it; layouts/app + layouts/admin deleted); menu in 7 headings + folded ones; nothing fake in the frame (no always-on LIVE pill, bell dot, dead search or `#` links; "Go to a page" Ctrl K searches the menu); the public server's menu holds only the Truth Lab pages; shared buttons, inputs, labels, status badge and page header in the house style | "Admin page clean up header footer side panel etc" |

## 14 · Findings tracker

Every finding of the checks (DS2) and of the owner's review has a row here until it is fixed. The check's baseline
(`design/check-baseline.json`) holds the exact faults; this table holds what they mean and who fixes them.

| # | Finding | Where | Status | Fixed by / next |
|---|---|---|---|---|
| F1 | Chart page scrolls (laptop 1032 px in 768, every width above a phone) | chart page | ✓ fixed 20 Nov | DS3 L1: one window tall, the chart takes the height left, side panel scrolls inside |
| F2 | Drawing tools run past the chart onto the levels below | chart page | ✓ fixed 20 Nov | L1: the tools scroll inside the chart |
| F3 | Timeframe row wraps to two lines | chart page | ✓ fixed 20 Nov | L1: one row, swipes sideways |
| F4 | 761–1200 px: side panel pushed below the chart | chart page | ✓ fixed 20 Nov | L1: beside the chart behind ▤ Panel (remembered per device) |
| F5 | Long doc titles and file names past the screen edge on a phone (All docs open) | Markets | ✓ fixed 20 Nov | they wrap |
| F6 | CSS / JS sent uncompressed (login page 455 KB against 300) | nginx, every Laravel page | ✓ fixed 20 Nov | gzip for CSS, JS, JSON, SVG (`deploy/nginx/tradegenome-gzip.conf`): the 169 KB stylesheet now travels as 25 KB |
| F7 | The checker counted text in closed fold-outs and inside scrolling / "…" strips (≈400 false overlaps) | design/check.mjs | ✓ fixed 20 Nov | only painted, visible text is measured |
| F8 | Phone chart page scrolls: the deck and the whole side panel sit below the chart (~2,000 px) | chart page, phone | ✓ fixed 20 Nov | `viewer/static/sheet.js` (mockup 91): Peek · Half · Full, pushes the chart (110 px kept), remembered per device, never moves by itself; the replay player in the peek line | owner: "phone is not an exception": a pull-up sheet (Peek · Half · Full) that pushes the chart, never covers it (`mockups/91_phone_chart_sheet_mockup.html`) |
| F9 | The chart got only ~390 px of a 768 px laptop: a two-row header | chart page, every size | ✓ fixed 20 Nov | one top bar on every screen: the phone's command bar (GOLD ▾, ● LIVE chip with feed / price / clock) everywhere; logo and Home in the rail; the day picker in Replay only. The chart bar is the same on every screen: Active only / Full day under ⚙, the clock in the chip, the drawing tools behind ✎ (owner 20 Nov). Header 85 → 48 px; chart 386 → 475 px at 1366 × 768, 1147 px at 2560 × 1440 |
| F10 | Muted grey text below 4.5:1 (dark 4.1, light 3.2) | every page | ✓ fixed 20 Nov | owner chose B: dark `#868e9e` (5.2), light `#616670` (5.2) |
| F11 | Light theme green / amber / red text and candles below the standard (up candles 2.1:1) | every page | ✓ fixed 20 Nov | owner chose B: go `#0f744b`, stop `#c02d2d`, hold `#8a5c14`, up candles `#199045`; the light chart hues used as text (teal, orange, sky, yellow) brought to ~5:1 the same way |
| F12 | White text on the dark-theme accent button 2.5:1 | buttons, badges | ✓ fixed 20 Nov | owner chose A: token `on-accent` (dark text on the light accent in the dark theme, white in the light) for every button, badge, label and fill; no white literal left |
| F13 | The chart page carries 85 colours of its own (14 named + c1–c71) | chart page | ✓ fixed 20 Nov | every one folded onto a token by its role; `tokens.json` gained `scrim` and the chart hues (teal, orange, purple, sky, pink, violet); the generator writes the chart page's token block. Dark looks the same; light follows the approved palette |
| F14 | Strategies page has its own colours (an older navy palette, no light theme, Inter) | Strategies | ✓ fixed 20 Nov | on the tokens (30 raw colours folded), the app's dark / light switch, Geist; the generator writes its token block |
| F15 | Rules, Your decisions, Alerts each defined their own headings, tables, tabs, notes, inputs, switches and cards | home pages | ✓ fixed 20 Nov | `tg-prose` (plain headings, paragraphs, notes, tables, inputs take the gallery parts' own declarations), `tg-switch`, `tg-stats`, `tg-tabs`, `tg-btn`, a shared `tg-sheet`; each page keeps only its layout. Before / after compared: same look, spacing evened out; no sideways scroll on a phone |
| F16 | Laravel pages: own palette (Tailwind's), 400 typed-in lines for the dark theme | journal, account, Today, calendar, executions | ✓ fixed 20 Nov | `public/css/tg-journal.css` generated from `tokens.json`: every neutral step on a token, every hue a token mixed toward the background / ink, one block for both themes; dark panels keep their dark design. Geist was already in. Dark looks the same; light now the app's warm palette instead of Tailwind's blue-grey |
| F17 | Today ready in 1.5 s once (TV width, light) | Today | watch | one run; re-measure in each check |
| F18 | Pages behind a login were not checked | Laravel | ✓ fixed 20 Nov | the checker signs in once (the seed check user, or DESIGN_CHECK_EMAIL / _PASSWORD) and checks 9 more pages: dashboard, Today, calendar, account, executions, strategies, markets, market data, OI terminal |
| F19 | In light theme the selected rail icon showed a dark box on the chart page | app rail | ✓ fixed 20 Nov | `tgshell.js` rail takes the tokens |
| F20 | An empty story panel showed as a box at the top of the side panel | chart page | ✓ fixed 20 Nov | `[hidden]` always wins, as in tg.css |
| F21 | 14 viewer tests failed: script paths relative since the one-app change (19 Nov); a harness missed `bigCandles` | tests | ✓ fixed 20 Nov | tests updated; 376 pass |
| F22 | The checker could not see inside a closed fold-out or a pop-up (it missed F47) | design/check.mjs | ✓ fixed 20 Nov | each page checked again with its in-place fold-outs open; each pop-over, pop-up, sheet and drawer opened alone (through the page's own openers) for its edges and sideways scroll; screenshot when one fails. Chart page: all 8 open clean at every size |
| F23 | Strategies page wider than a phone (the known rule-card overflow since 17 Nov) | Strategies | ✓ fixed 20 Nov | the grid column and wide tables scroll inside their card; all 13 strategy pages fit 400 px |
| F24 | Strategies market cells linked to `/strategies` at the site root (left from the one-app change) | Strategies | ✓ fixed 20 Nov | relative links, inside the app |
| F26 | The app's bottom bar (`applinks.js`) carried raw colours | every page | ✓ fixed 20 Nov | the page's tokens; system colours (Canvas, CanvasText) where a page has none |
| F27 | The chart page's scripts drew with ~150 raw colours: a dark-theme teal showed on the light background | chart page | ✓ fixed 20 Nov | `viewer/static/palette.js`: the drawing code asks by role (`PAL.k`, `PAL.a`, `PAL.live` for tables built once), theme-aware; tokens `chart-yellow`, `grid` added; a guard test keeps raw colours out (white on a coloured label is the one literal) |
| F28 | Sign-in looked dead on the phone: the button went back to "Sign in" while the dashboard loaded; a second tap cancelled it (the log shows three accepted sign-ins, each dashboard abandoned) | login | ✓ fixed 20 Nov | "Signing in…" stays until the next page opens; a wrong password brings the button back |
| F29 | The page icon was a 2 MB, 1536 × 1024 logo, loaded on every Laravel page | favicon | ✓ fixed 20 Nov | the symbol alone, 180 × 180, 56 KB |
| F30 | Replay at 3M steps: a 15M / 1H / 4H candle stayed empty, then appeared whole | chart replay | ✓ fixed 20 Nov | the forming candle shows at every speed |
| F31 | Replaying today ran past now (18:18 at 13:38): markings moved, no candles | chart replay | ✓ fixed 20 Nov | the clock stops at the latest recorded minute, with a note to switch to Live |
| F32 | The chosen timeframe could hide under the ✎ button when the row swipes | chart page | ✓ fixed 20 Nov | the row scrolls it into view |
| F33 | The phone replay player wrapped to two rows and squeezed the slider | chart page, phone | ✓ fixed 20 Nov | one compact row at every sheet height |
| F34 | The first dashboard after sign-in took ~4 s (0.9 s warm); Today 2.3 s | Laravel | ✓ fixed 20 Nov | not the queries: the T40's memory (F48) pushed the idle site out. Sentinel home keeps it warm (a light request every 2 min, address from the app map). After a 12-min quiet spell: sign-in → dashboard 4.4 → 1.6 s, dashboard ready 3.5 → 0.83 s, Today 2.3 → 0.48 s |
| F35 | One bar where it fits; the side panel on / off on every screen | chart page, every size | ✓ fixed 20 Nov | the chart's controls join the top bar; measured, never by device: one row with words → one row compact (icons, words in tooltips) → two rows. ▤ Panel on every screen above a phone, remembered, open by default where there is room. 1366 × 768 Live: one row, chart 513 px (386 this morning); Replay: two rows; phone: two rows as before |
| F36 | Mockup 90 v2 not built yet: the coach chip in the top bar | chart page | open | from mockup 90 v2 |
| F37 | Mockup 90 v2: the news chip (next high-impact release and the time to it) | chart page | open | |
| F38 | Mockup 90 v2: the OHLC legend inside the chart | chart page | open | |
| F39 | Mockup 90 v2: the candle countdown on the price label | chart page | open | |
| F40 | Mockup 90 v2: your trade in the top bar (side, size, entry, R, SL) | chart page | open | |
| F41 | Mockup 90 v2: the market list with price, change, genome and state (GOLD ▾) | chart page | open | today GOLD ▾ opens the markets sheet without the genome |
| F42 | Mockup 90 v2: layer chips (Levels · Zones · Strategies · Sessions) | chart page | open | |
| F43 | Mockup 90 v2: the watermark (GOLD · 15M) | chart page | open | |
| F44 | Mockup 90 v2: focus mode (only the chart) | chart page | open | |
| F45 | The doc page (docs, mockups) had its own navy palette, no light theme, Inter | doc page | ✓ fixed 20 Nov | on the tokens, theme-aware, Geist |
| F46 | The page-not-found screen had raw colours, no light theme | home | ✓ fixed 20 Nov | on the tokens, theme-aware |
| F47 | The Position size pop-up was wider than itself: the Stop box and the ₹ / USDT switch cut at the right edge (owner 20 Nov) | chart page, every size | ✓ fixed 20 Nov | its two columns share the pop-up's width; the other pop-ups checked: none past their edge |
| F48 | The T40 is short of memory: the six market viewers hold 1.7–3 GB each (~13 GB of 16) | T40 | open · measured 20 Nov | not a leak (handing memory back saves 4%); smaller candle objects save 1.5% (done). A crude viewer is ~1 GB after its build + ~0.7 GB live: the whole history and every derived layer as Python objects. Real fix = a design change (one shared candle store for all markets, or compact arrays, or replay layers built per day on request): plan for the owner |
| F49 | The market terminal pages (OI terminal, OI replay, price terminal, patterns, research, validation) kept their own palette; the OI terminal was 1,498 px wide on every screen | Laravel market pages | ✓ fixed 20 Nov | their layout loads the shared head (tokens, Geist, theme); the dark page is a dark panel in both themes (dark tokens, the scale read 50 ↔ 950, as drawn); a white chip in a dark panel stays light; the instrument row swipes inside the bar; the title row wraps on a phone. Check: 0 faults but speed |
| F50 | The chart page at 2560 px looked slow: the checker's screenshot timed out | chart page, big screens | ✓ measured 20 Nov | the draw is fine (31 ms a redraw at 2560); the 27 s screenshot is the headless browser painting large canvases without a GPU (not what a user sees; the check's screenshot timeout raised to 60 s). Real waste found: with an open position three full-screen layers (sessions, zones, drawings) redraw every second for the P&L tag; give the tag its own small layer in item 7 (multi-chart multiplies it) |
| F51 | Slow pages behind the login: market data 12.6 s server time, Markets 5.7 s, Account 2.4 s, Today 1.9 s (budget 1.5 s) | Laravel | ✓ fixed 20 Nov | (1) the scheduler tile took 32 lock writes (now none) and could never flag a stalled job (fixed); (2) MySQL writes: owner chose A, `innodb_flush_log_at_trx_commit=2`, `sync_binlog=0` (`deploy/mysql/zz-tradegenome.cnf`), writes ~250 → ~25 ms; (3) index `option_chain_captures (underlying, id)` and the newest capture per underlying read directly (ticker on every page); (4) candle-store counts cached 10 min. Now: dashboard 0.12 s, Today 0.24 s, Account 0.8 s, Markets 0.21 s, market data 0.34 s (one refresh every 10 min ~3 s). Still open for the owner: MySQL on the SSD (option C), the 1 GB cache with F48 (option B) |
| F52 | Text in a neutral 300 shade (calendar dots, the Markets ×, Today's dashes) was 1.4:1: 300 is a border colour | Laravel | ✓ fixed 20 Nov | text in a neutral 200 / 300 shade reads as muted text |
| F53 | A market viewer sometimes stalls: one chart load took 77 s; sampling shows 25–120 ms with a rare 1.4 s spike | viewers | open | the viewer rebuilds its live layers in the same Python process that serves the page (one CPU at a time): goes with F48's plan (build in a separate process) |
| F25 | Strategies page showed the phone's bottom bar at every width, and the logo as a stray mark | Strategies | ✓ fixed 20 Nov | in the app frame (`TG.rail`): rail on wide screens, bottom bar on a phone |

