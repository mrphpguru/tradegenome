# 102 · Chart story rule: every mark on a candle, every level with a start and an end (standing rule)

Status: **rule agreed by the owner 1 Dec 2026 (forming phase + anti-flood added the same day); mockup `mockups/102_chart_story_mockup.html` approved 1 Dec. Built 1 Dec: stage 1 FVG story + Story view; stage 2 Trading chip + phone peek + Analysis Stories tab; stage 3 EMA5 (+ near misses), EMA buy 15M, EMA200 F1 (alerts/story_phases.py). Open: forming counted in the funnel. 6 Dec 2026: RSI 52/32 NIFTY options joins (doc 104 §3) — phases SETUP → ENTERED →
ENDED (an always-in-the-market rule has no forming or pending order), one step per day held; the panel shows the options
parts (bet, result, legs, charts, words) an engine may send. Same day: a long story opens on its KEY DAYS (each step
`key` + `why`, `quiet` = what the skipped days did; numbered 1, 2, 3 … in that view), with "Every day" and "Hour by hour"
(`hours`) views beside it — any strategy may send `key_days` / `hours`.**
It applies to every strategy we have and every one we add, and to every alert that points at the chart. It extends
doc 89 (the Story view) and follows DS-1 (`docs/DESIGN_SYSTEM.md`) and doc 86 (alert cards).

Owner, 1 Dec 2026: "I do not want a horizontal line. Every mark must point to a particular candle: SL candle, target
candle, entry candle, pending signal candle, many more. The chart story must be clear like a story — where it starts
and where it ends, why this candle, why it started and when it was nullified. Every why, when, where must be answered."
Agreed: levels are **segments from the candle that created them to the candle where they ended**, and **every alert
link opens the Story view**.

**Mockups:** [131](mockups/131_multi_leg_story/index.html) story of a multi-leg trade, legs and money on one clock (partly: NSE and MCX option legs built, how it works in [SB-5 §4](../../strategy-builder/SB-5_BUILDER_TODAY.md)) · [108](mockups/108_three_views_mockup.html) analysis, Story, Trading switch (partly) · [102](mockups/102_chart_story_mockup.html) chart story, numbered marks (built). Owner's words: [mockup list](mockups/README.md).

## 0 · Five phases, one story (owner 1 Dec: "every strategy starts with forming")

**FORMING → SETUP → PENDING → ENTERED → ENDED** (target, SL, void, cancelled, or no trade). Every strategy's story
starts at FORMING: the candles where the rule's first conditions appear, with what we wait for and what would kill it
(FVG: the lower high, the swing low, price testing the level; EMA5: gap candles; EMA buy: the pullback to EMA34;
F1: the second swing on the line). A forming story that never becomes a setup is still recorded.

**Simple for everyone, never flooded** (owner: "worried about flooding … make the story simple for all"):
1. **One glance:** a phase bar and one plain sentence, "NOW · 07:30 — Watching closely. Price is at 82.80 …".
2. **Only actions ring:** the phone rings only when the trader must act — place the order (PENDING), cancel /
   close it (VOID, CANCEL, exit) — and for the result. FORMING and SETUP steps are **silent**: they wait on the chart
   and on the one edited card (doc 86).
3. **Simple view by default:** the chart labels only the current phase's marks; earlier marks shrink to small dots
   (still tappable). "Full" shows every label.
4. **Plain words first, the term second:** "the direction turned up (CHoCH)", "a gap (FVG)".
5. **The funnel teaches:** each strategy's page counts forming → setup → filled → won by month.

## 0b · Where it lives (owner 1 Dec: "analysis, trading or new view?" → agreed)

| View | Gets | Why |
|---|---|---|
| **Story** (doc 89's third view) | the whole journey of one setup, mockup 102 | every alert link opens here |
| **Trading** | one **chip** per live setup: phase + next action, e.g. "🟡 CRUDE FVG BUY · PENDING · limit 82.86"; tap → Story | the trading chart stays clean (no story marks): Trigger beat |
| **Analysis** | the **funnel** per strategy and month (forming → setup → order → filled → won) and the **stories to learn from**; tap → Story replay | Self beat: learning |

No new view: Story is it. (Decision Spine: Trading chip = Trigger, Story = Trust, Analysis list = Self.)

## 1 · The four questions (a mark that answers none of them is not drawn)

| Question | Marks |
|---|---|
| **Why does this setup exist?** | the candles the rule read: swings, the break / CHoCH close, the FVG, the EMA touch … |
| **What do I do now?** | PENDING (order placed here), ENTERED (filled here) |
| **What kills it?** | the candle the SL comes from; VOID / CANCEL (the candle that ended a pending order) |
| **What happened?** | target / SL / exit candle, with the result in R |

## 2 · The rules

1. **Every mark sits on one candle** (or a short run of candles, e.g. the 3 FVG candles), numbered in the order the
   story happened: ① ② ③ …
2. **No endless lines.** A level is a segment from its **source candle** (the swing low for a structure SL, the
   setup candle for a limit and its target) to its **end candle** (fill, void, cancel, exit). Its price stays on the
   axis label. A level still alive runs to the latest candle.
3. **State is visible:** a pending order is dashed and labelled PENDING; a filled one is solid and labelled ENTERED;
   a finished story greys everything after its end candle.
4. **Tap a mark → why · when · where · what next**, one short card: *why* this candle (the rule's words and
   numbers), *when* (IST), *where* (price), *what next* (what the rule waits for).
5. **The story list** under the chart repeats the marks in order; each item lands on its candle (doc 89 §3). The
   last item says how the story ended: VOID, CANCELLED, TARGET, SL, still open.
6. **A near miss is told** when it explains the ending (e.g. "closest to the limit 82.89, 3 ticks short").
7. **Phone:** at most 6 numbered marks are labelled on the chart at once; the rest show as small dots and live in
   the list. Labels never overlap candles' bodies or one another.
8. **Every alert link opens the Story view** of its setup (`?story=<card id>`), in Live or Replay.

## 3 · The contract every strategy provides (engine `story()`)

`phase` (forming | setup | pending | entered | ended), `now` (one plain sentence per step), `ring` (true only for
an action or the result). `marks[]`: `n`, `phase`, `kind` (forming, swing, break, fvg, setup, pending, fill, void, cancel, sl_source, target_touch, exit, near),
`from_ms` / `to_ms` (the candle or run of candles), `price`, `label`, `why`, `next`.
`levels[]`: `kind`, `price`, `from_ms` (source candle), `to_ms` (end candle or null while alive), `state`
(pending | live | ended), `label`. `end`: `{kind, ms, text}`.
A new strategy goes live only when its `story()` passes the test that every mark has a candle, every level a source
candle, and every ended story an end candle (like doc 86's card test).

### 3a · Every step keeps its number (owner 6 Dec 2026: "I clicked a story, where is point 1 2 3?")
Simple used to shrink the marks of the phases before the current one to 4 px dots without a number, so a finished
story showed only its last phase's numbers. Now every step's numbered mark stays on its candle on every timeframe;
Simple only dims the other phases' marks (70 %). A step without a price ("What next") has no mark.

### 3b · A story for every trade, any age (owner 6 Dec 2026)
The live engines read a short window (EMA5 3 days, EMA buy 7, F1 and FVG 21), so older paper trades and backtest trades
had no story. `/api/story?id=<engine>|entry|<entry ms>` (viewer/server.py `_story_entry`) reads the database minutes from
the engine's window before the entry to 4 days after it, finds the setup entering at that minute with the strategy
version's own `past()` (the same code as backtest and paper), and tells it with the engine's own `story_of` — the same
story as a live one. The Strategies page opens it in Replay on the trade's day. Checked: every backtest trade of every
engine and market resolves (1,606 of 1,606). A new engine must answer this id too (add it to `ENTRY_DAYS`).

## 4 · Build order (after the mockup is approved)

1. FVG after CHoCH (the case that started this), 2. EMA5, 3. EMA buy 15M, 4. EMA200 trendline F1, 5. any new
strategy by the contract. Alert links switch to the Story view with step 1.

## 5 · Play a story, and the journeys every deploy passes (owner 7 Dec 2026)
Owner: "I clicked story then Play — see where is playing what. End to end work is not happening." What was wrong: Play
restarted only the replay day loaded (the trade's last day) in 3-minute steps; the chart stayed on older days; nothing
said which step was playing; on a phone Prev / Next sat inside the closed sheet.

**Play in a story (app.js play, story.js range / follow / ended):**
- With a story open in Replay, Play plays THAT trade: from step 1's candle (a few candles before) when the clock is
  outside the trade, else from where the clock is; one story candle a tick (1H story: an hour; 3M story: 3 minutes;
  speed ×1 / ×4 / ×16 = 0.8 s / 0.35 s / 0.12 s a candle); on an exchange market it closes each day's last candle, then
  goes on into the next trading day by itself; the chart keeps the clock's candle in view (scrolls with it).
- The chart says where it is: "▶ Playing · step 3 of 6 · Held · Wed 07 Oct · 3:30 PM" (under the P&L / Result line).
  The step list fades steps not reached, marks the current one and scrolls to it. The position box follows the clock.
- Play stops at the story's end (its last step's candle, or the position's close when later: the backtest's 3:30 PM
  close) and shows the last step ("What next" for RSI 52/32).
- On a phone (≤ 760 px) ‹ Prev · n of N · Next › · ↩ List float at the top of the chart.

**Journeys (automated: `bots/tradegenome_sentinel/tests/e2e/story_journeys.cjs`, phone = Pixel 5 touch, laptop 1366):**
- J1 RSI 52/32 0.1 (phone + laptop): strategy page with `list=bt&month=2026-10` → the bar "Showing Oct 2026 · 3 trades"
  → a trade's story ↗ → story opens with "n of N" → Play → the clock's candle always on screen, the current step moves,
  stops at the end with "What next" → Next opens the next trade of the list → ↩ List returns to the same filtered list
  with that row flashed.
- J2 RSI 52/32 0.2 (phone): a Sep 2026 trade plays over its 9 days to the end.
- J3 a 2021 trade (phone): candles read on request; plays to the end.
- J4 gold EMA5 backtest trade (phone + laptop): story from the database minutes; plays to the end.
- J5 gold EMA5 paper trade (phone): opens its live story.
Every journey also fails on any page error. Run before and after every viewer deploy (deploy-procedure 9b).

**A live story follows the engine (7 Dec 2026):** a story opened while its setup is still forming or pending refreshes
every 10 s until it ends (then every 30 s once entered; nothing once ended), so the chart and the Telegram card never
disagree (owner: Telegram said "ready, enter" while the chart still said "ready if ≤ …").

## 6 · Three views in the header; a story opens in Replay (owner 10 Dec 2026, mockup 108 §1–2 + decision C)
- The header always shows 🔬 Analysis · 📖 Story · 🎯 Trading (`#viewsw` in index.html, app.js `initTradeView`). The
  chosen view shows its word; on a phone / compact header the others show only their icon. 📖 reopens the last story
  (`S.lastStory`); with none yet, Analysis → Stories lists this market's stories to pick from.
- Every story link (`?story=`, also a Telegram link with `mode=live`) opens in REPLAY at the trade's first step with
  Play one tap away (`Story.openReplay`, `replay(false)`). A step link (`?step_at=` / `?step=`) lands on that step.
- While a story is open: no live bias strip, level footer (deck), other markets' cards, today strip or the Alert here /
  Size / Log bar under the chart (index.html `body.story …`). The story panel's ● Live follows the open trade live.
- ● Live (or Play) pressed while the story's Replay day is still loading wins: the late day is dropped (`loadDay(…, wanted)`), and
  until the chart's paper card has answered, an open paper position's box says "Loading the live prices…" instead of
  replay numbers (story.js `posHtml`). Journey J9 checks the box = the card by waiting for the same read (≤ 25 s).
- **Owner 10 Dec 2026 17:00 IST: NO extra learning marks.** The chart keeps only the strategy's numbered steps as today (entry, exit, …), always clear; each trade is told as a simple story a layman understands. Learning marks are dropped (not planned).
  (15:24 IST he had said he likes the numbered marks as they are; the 17:00 IST correction makes that the whole rule.)

## 7 · Why it hit the TP or the SL, under the last step (owner 10 Dec 2026)
Owner: "In the chart I do not want more marks. I want forming to TP / SL. I am looking for why TP or SL happened … I like
the step listing." So no new chart marks: under the story's ENDED step, once the replay clock reaches it, a short box
"Why it hit the SL" / "Why it reached its exit with a profit" / "Why it closed flat" with up to four plain lines, every
one with its numbers and never guessed (`viewer/story_why.py`, served as `why_end` by `/api/story`, drawn by story.js
`whyEnd`, style `.stwhyend` in story.css):
1. **The path** (the viewer's 1M minutes between entry and exit, only those minutes): how far it went your way first and
   when, how far against, how long it took ("It went +0.49R your way first (best 05:29), then turned and hit the SL…").
2. **News** (alerts/newsbr.events: Fed / CPI / jobs) inside the trade or in the hour before the entry.
3. **Bigger trend at the setup** (the setup's stored conditions, doc 106): 1D and 4H with / against / sideways.
4. **The strategy's record** (tracker `by_condition`): the one condition of this trade whose trades went the same way as
   this result in the backtest (≥ 20) AND on paper (≥ 5), largest backtest average first.
A part without data is left out; any error leaves the story without the box (the story itself always opens). Tests:
`tests/test_sentinel_story_why.py`. Checked on real gold stories 14 Dec (trend200 SL, emabuy flat, asiafvg win).

5. **After a stop** (30 Dec 2026, builder trades; `after_line`): whether price reached the TP in the next 24 hours, and how wide a stop would have held.

## 8 · Nothing covers the candles (owner 30 Dec 2026)
Owner: "The story strip is prob in all where in tradegenome and sentinel chart too." When the story is off screen, the way back is a small
"‹ Story" / "Story ›" button in the empty corner where the price axis meets the time axis (`story.js sign()`), never on the candles. The lines at the
chart's top left (P&L, "Now · step 3 of 5") have their own rows: `Story.headroom()` tells the price axis to keep the candles under them.
