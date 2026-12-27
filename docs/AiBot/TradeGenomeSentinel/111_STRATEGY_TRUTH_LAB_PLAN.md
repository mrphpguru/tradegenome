# 111 · Strategy Truth Lab: public, honest tests of popular strategies (product plan)

Status: PLAN, owner "Write it" 11 Dec 2026 14:47 IST ("I love your suggestion… I do not want to go any legal issue so
no recommendation"). Engine: doc 110 (strategy factory). Mockup: `mockups/111_truth_lab_strategy_page_mockup.html`
(owner approval needed before any build, DESIGN_SYSTEM §10).

**Mockups:** [111](mockups/111_truth_lab_strategy_page_mockup.html) truth Lab strategy page (built). Owner's words: [mockup list](mockups/README.md).

## 1 · The promise

"Strategies people share on YouTube and social media, tested honestly on real data and then followed in public.
We show what happened, so you can learn without paying for it with your own money."

The site is **education and published test results only.** It never tells anyone to buy or sell (§6).

## 2 · What a visitor sees

| Page | What it shows |
|---|---|
| **Strategy page** (one per strategy) | the claim as published (source link, the rules in the creator's words) · our written rules, fixed before testing · verdict badge · backtest · live paper record · every trade as a Replay story |
| **Verdict badge** | one of: **Held up** · **Did not hold up** · **Only in …** (one market / session). Facts, never advice |
| **Backtest block** | trades, net R after fees and slippage, win rate, worst losing streak, max drawdown, equity curve, "random entries at the same risk did as well in X% of runs", the same rules on a second market |
| **Cost of learning** | "following these rules for the tested period, after fees, would have changed ₹1,00,000 to ₹X" (a past fact, labelled as such) |
| **Risk box** | typical stop size, fees as a share of the stop, longest losing streak, how often the stop was hit |
| **Live paper** | runs every day in public from the day it starts; today's setup forming on the live chart (delayed, §6); results cannot be edited |
| **Replay** | any trade, step by step on the real chart (the existing Story view, doc 102): sweep, entry, stop, exit, in plain words |
| **Version history** | each rule change is a new version shown beside the old one; nothing is hidden |
| **Leaderboard** | every tested strategy ranked by its record after fees; filters by market, timeframe, verdict; the "did not hold up" list stays visible |
| **Request + vote** | visitors submit a public video/post link and vote; the most-voted are tested next |
| **Predict first** | before a result is revealed, visitors guess "will it hold up?"; after the reveal they see how the crowd did |

## 3 · Why people come back: the engagement loop (owner 11 Dec 2026: "missing user engagement")

Every feature below follows one loop: **a hook** (something new to see) → **an action** (the visitor does something,
not only reads) → **a reward** (they learn how they did) → **a reason to return** (the next result, their streak,
their request moving up). Everything is education: no money, no prizes tied to trading, no tips (§6).

**3.1 · Play: the visitor acts, not only reads**
- **"Would you take it?" (replay challenge).** A real past trade from a tested strategy is replayed candle by candle
  and paused at the setup. The visitor picks Take / Skip and places an SL. Then the replay runs to the end and shows
  what happened, with their score. Built from the Story view frames (doc 102), so it costs the T40 nothing.
- **Predict first.** Before a test result is revealed, the visitor guesses: holds up / does not, and win % in a range.
  After the reveal they see their guess against the crowd and the truth.
- **Strategy playground.** On a tested strategy, the visitor moves a few pre-set dials (SL size, target 1:2 / 1:3,
  session on/off) and sees that variation's test, including the random control. Only pre-computed grids are served,
  so nothing is computed per visit (doc 110 speed rule). This teaches that tuning can fool you.
- **Strategy face-off (monthly).** Strategies on paper meet in pairs for a month. Visitors pick a winner; the month's
  paper record decides it. Points only.
- **Live session watch.** During a strategy's session a delayed chart shows the box, the sweep and "waiting for the
  shift…" in plain words, with a countdown and a reminder button. Appointment viewing that pairs with YouTube live.
- Mockup 111 shows the first wave on one strategy page: guess first, the replay challenge ("Spot the entry"),
  the playground ("Try it yourself", learning vs unseen months), follow, discussion, queue, live watch.

**3.2 · Belong: a free account (email or phone OTP), no payments**
- **Follow a strategy or a market.** The visitor gets a weekly summary and "new test published" or "strategy archived"
  notes by email, WhatsApp channel or Telegram channel. Never an entry or exit while a trade is open (§6).
- **Personal record.** Their predictions, challenge scores and accuracy over time. "You spotted 7 of 10 fakes."
- **Streaks and levels.** Daily challenge streak; levels from Beginner to Strategy Detective. Badges for things like
  "first 10 replays", "predicted 5 in a row", "suggested a strategy that got tested".
- **Request + vote with credit.** The requester's name (if they want) is on the test page: "tested because 214 of you
  asked, first requested by …". Each request shows its place in the queue, so people come back to check it.
- **Community notes.** Per strategy and per trade: "I tried this too", what they noticed. Upvotes, moderated (§6:
  posts with tips or paid-group promotion are removed).

**3.3 · Learn: every strategy teaches its building blocks**
- Each concept used (liquidity sweep, FVG, MSS, EMA, RSI, breakout) gets a short explainer with its own chart replay
  and a 3-question quiz. Strategies link to their concepts, so a visitor learns by browsing.
- **"Why it failed" / "why it held"**: one plain paragraph per test: fees, coin-flip result, which session lost.
  This is the money-saving part that people share.

**3.4 · Share: every result travels**
- Share cards per verdict, per challenge score ("I beat the crowd on this one") and per streak, for X, Instagram and
  WhatsApp, each linking back to the page.
- **Weekly "Truth Report"** video plus 30-second clips; a live session where the community votes the next test.
- Embeddable result card that other creators can put on their page with a link back (opt-in creators only, §6).

**3.5 · Measure (owner's dashboard)**
Return visitors a week, challenges played, predictions, requests, follows, shares, and time on replay. Each feature is
kept or dropped by these numbers.

## 3.6 · "Did we test it right?": rules open to correction (owner 11 Dec 2026)

We may misread or miss a point of a creator's rule. So the rules are public **before** and **after** the test, and
anyone, including the creator, can correct them. This also protects us: a test is only ever "the rule as written
here", never a claim about the person.

1. **Rule sheet first.** Every strategy page shows the exact coded rules as numbered plain steps (box, sweep, entry,
   SL, target, time window, filters, fees). Each step links to the moment in the source video or post ("at 4:12").
2. **Public rule review before the test (48 h).** The rule sheet is published as "rules under review". Viewers and the
   creator can flag a step ("step 4: the SL goes above the wick, not the body", with the video time). The test runs on
   the reviewed sheet, so most mistakes are fixed before any result exists. The review itself makes a good short video.
3. **Correction after the test.** Any step can still be flagged. A flag gives the step, what the source says and the
   video time. The page shows "1 correction under review".
4. **Accepted correction = a new version beside the old one,** never an edit (SC-1 R5): "v1 as we first read it:
   −11R · v2 corrected by @viewer / by the creator: …". Both stay visible, with a short changelog. The person who
   spotted it is credited if they want, and earns a "Rule Fixer" badge (§3.2).
5. **Creator-confirmed.** A creator can claim their strategy page (verified by a link from their own channel or
   profile). They can then confirm the rule sheet ("creator-confirmed" badge) or submit their own exact rules, which
   are tested as "the creator's version" beside ours. Opt-in only; we never claim confirmation we don't have.
6. **"Still fails if…" table.** Every test shows the nearby versions people usually suggest: other SL sizes, other
   targets, the session filter, the other timeframe. A reader can see at once whether "you did it wrong" would change
   the answer. These come from the pre-computed grid (§3.1 playground), so they cost nothing per visit.
7. **No moving goalposts.** Every corrected version is also tested on months not used before, and the page shows
   how many versions were tried.
8. **Disputed, not hidden.** While a correction is open, the page shows "under review". If the creator and we still
   disagree, both versions stay with their results, side by side; the reader decides. We never take a result down
   because it is unwelcome (§6: only the creator's quote and link can be removed on request).

## 4 · How it fits what exists (search first, extend)

| Need | Exists | To build |
|---|---|---|
| Backtest with fees, random control, second market, sealed data | research pattern + lessons (memory `strategy-research-lessons`), doc 81 lifecycle | a backtest queue (doc 110 §5) |
| Paper record per strategy | Sentinel alerts + strategy-stats job (doc 110 §4) | shared runner (doc 110 §3) for many strategies |
| Replay / story | Story view doc 102, Replay | a public read-only build of it |
| Numbers per strategy | strategies registry + tracker | a published snapshot per strategy (JSON) |
| Public site | Laravel = product shell (ONE_PRODUCT_PLAN) | public, read-only pages on a separate host, fed by snapshots |

**Rule (doc 110 §7):** visitors never reach the T40. The T40 publishes snapshots (strategy pages, trades, story
frames, delayed live candles) every few minutes; the public host serves them. 10 or 10,000 visitors cost the T40
nothing.

## 5 · Build order

1. **Public site + strategy page + leaderboard**, from the strategies already tested (EMA5, EMA buy, trendline F1,
   FVG, Asia box, news bracket, RSI 52/32, and the failed studies: hammer, EMA20 reclaim, Trend Rider, SMC OB,
   Asia sweep FVG). The first story: the Asia sweep FVG test (−11.5R on gold, −17.4R silver).
2. **Replay in public** (read-only Story view from snapshots).
3. **Engagement, first wave:** request + vote, predict first, the "Would you take it?" replay challenge, share cards.
   **Also first wave:** rule sheet + 48 h public rule review + correction flags with versions (§3.6).
   **Second wave:** free account (follow, streaks, levels, personal record), community notes, concept explainers +
   quizzes, strategy playground, monthly face-off (§3).
4. **Share images + weekly report routine**: link → rules written → backtest (~1 day) → video → paper.
5. Longer data: a long outside 1-minute series per market, kept as its own source (no vendor mixing), so tests can
   say "years", not months (memory: gold 1M on the T40 starts Jan 2026).

## 6 · Education only: the lines we do not cross (owner, 11 Dec 2026)

- **No recommendations.** No "buy", "sell", "take this trade", targets for others, or "this will make money".
  Verdict words are past facts about a test ("held up / did not hold up in this test").
- **No live signals to the public.** DECIDED 11 Dec 2026 (owner): public paper trades appear **one day later**; for
  **Indian markets (NSE NIFTY, MCX)** only price data **at least 30 days old** is used in anything public (pages,
  replays, challenges, videos, share images). SEBI's circular of 8 May 2026 (in force from 1 Jul 2026) sets a uniform
  30-day lag for educational use of Indian market price data and replaced the January 2025 rule of 3 months (circular
  HO/47/17/12(11)2025-MRD-POD3/I/11107/2026, https://www.sebi.gov.in/legal/circulars/may-2026/norms-for-sharing-and-usage-of-price-data-for-educational-purposes_101293.html).
  No Indian security is named with fresher prices in a way that hints at future direction. CoinDCX perpetuals
  (gold, silver, crude, natgas) are not SEBI-regulated Indian securities: one day later applies there. A lawyer
  confirms this reading before launch (it is our reading of press and legal summaries, not legal advice).
  **Tag (owner 11 Dec 2026: "we will tag that"):** every public page, chart, replay, challenge, video frame and share
  image with Indian market data carries a visible label, e.g. "NSE data · shown 30+ days late (SEBI education rule) ·
  education only"; CoinDCX items carry "paper trade · shown 1 day late". The publisher writes the label from the market's
  venue, so it can never be forgotten, and a test fails if an Indian-market item has data newer than the lag.
  **Lag fixed at 30 days (owner 11 Dec 2026).** The words "SEBI education rule" in the tag link to the circular:
  SEBI's own page (above) as the main link, the NSE copy https://nsearchives.nseindia.com/content/circulars/COMP74156.pdf as
  a backup (one entry in the app config; the test checks the link is there).
- **No paid alerts, no automation or money management for other people**, and no copy-trading. Automation for others
  is out of scope unless the owner decides otherwise later with proper professional advice.
- **Every page:** "Educational record of past tests. Not investment advice. Past results do not predict future
  results. Fees and slippage as stated." Visible, not hidden in small print.
- **Creators:** link to the public source, quote the rules factually, no ranking or judging of people, no insults,
  no use of their logos/thumbnails without permission. We test rules, not people.
- **Language:** descriptive only (same spirit as the forbidden-vocabulary guards): no "guaranteed", "sure-shot",
  "best", "high accuracy".
- **Comments:** moderated; posts that give tips or promote paid groups are removed.
- **A forbidden-words test** on every public page and share image ("should", "recommend", "buy now", "sell now",
  "guaranteed", "sure-shot", "best", "safe"), like the analytics vocabulary guards: the build fails on a hit.
- **Takedown policy:** if a creator asks, we remove the quote and the link; our own test and its results stay.
- **The owner's real trades and money are never public.** Only paper and backtest records are published.

## 7 · Open questions for the owner (later)

1. ~~Public host~~ DECIDED 11 Dec 2026 (owner): **the existing Hetzner server first, then a small India-based server.** The T40 only publishes static snapshots to it. Before use, check the Hetzner server's disk and memory (TODO 0g: disk 95 %, OOM); the public site is static files + a small form store, so it needs little. Moving later = copy the files + change DNS.
2. ~~Paper trades before a verdict~~ DECIDED 11 Dec 2026 (owner: "No minimum criteria of papertrade"): **no minimum.**
   The verdict comes from the backtest; the paper record shows beside it from its first trade, always with its count
   ("paper: n = 4 so far", R9). There is no "Too early" badge.
3. ~~Public delay~~ DECIDED 11 Dec 2026 (owner): one day later; Indian markets ≥ 30 days old per SEBI (owner chose 30 days, the current rule): §6.
4. ~~Site name~~ DECIDED 11 Dec 2026 (owner): **tradegenome.in** (lab at lab.tradegenome.in or /lab).

Decided 11 Dec 2026 (owner): host **Hetzner now**, moving later to a small **India-based server**. So the public host is one entry in the app map (memory `feedback-no-hardcoded-hosts`); moving = new host entry + DNS, the T40 publisher unchanged.

Decided 11 Dec 2026 (owner): **public delay.** CoinDCX / global markets (gold, silver, crude, natgas): paper trades and
replays appear **one day after the trade closes**. **Indian markets (NSE: NIFTY and any Indian stock, future or
option; MCX): only data at least 30 days old** on public pages, replays, challenges, share cards and videos — SEBI
circular of 8 May 2026 (in force 1 Jul 2026), which replaced the Jan 2025 3-month rule (owner may keep 3 months as margin).
So for Indian markets there is no live session watch, no recent replay and no live YouTube chart; verdicts and paper
records show trades older than the Indian lag only. The publisher enforces both delays by market (a test fails if a
newer Indian price reaches a public snapshot).
Decided 11 Dec 2026 (owner, "we will tag that"): the lag is **30 days**, and every public item carries the delay tag in §6
(with the date of its newest bar).

DECIDED 12 Dec 2026 (owner, 21:35 IST): **domain thetradegenome.com, brand "TradeGenome"** (the name on the site, logo,
covers and posts; "the" only in the web address). tradegenome.in optional, forwarding to it.

Asked 12 Dec 2026 (owner, 19:18 IST): the owner is buying **thetradegenome.com** (GoDaddy) and asked about GoDaddy web
hosting (cPanel shared plans). Claude's advice: buy the domain only; not shared hosting (the lab is Laravel + Livewire
with its own database tables and a file push from the T40; shared plans limit PHP versions, background work and CPU,
and the low price is a 3-year prepay). Host stays as decided (§7.1: Hetzner first, then a small India VPS), with DNS
pointed there only after the owner's "publish". Open: does .com replace tradegenome.in?

Asked 12 Dec 2026 (owner, 18:20 IST), waiting for the owner's answer:
- **Badge words.** The owner suggested "✅ Works · ❌ Doesn't work · 👀 Watching on paper". Claude proposed past-fact
  words with the same emojis: "✅ Held up in our test · ❌ Did not hold up · 👀 Watching on paper" (new rules, no full
  test yet). "Works" reads as a promise (§6).
- **₹1 lakh "what if" per trade and per strategy** (extends "Cost of learning", §2). Claude proposed: ₹1,00,000 with
  1% risk a trade, after fees and slippage, labelled "past test, not a forecast", and the visitor picks the risk %
  from ready choices. This is the only money on the public site.
- **Comments on each trade** (§3.2 community notes, moderated) and a **weekly email / Telegram post "3 tested,
  1 survived"** (§3.2 weekly summary, §3.4 Truth Report).

Decided 11 Dec 2026 (owner, 15:47 IST): **mockup 111 approved; build wave 1** (§5 steps 1–3 first wave). "Design rule
must follow by tradegenome. Coding structure also must follow so follow the doc": DS-1, SC-1, CODING_STANDARDS apply.
Split: Sentinel publisher + `contracts/public_lab.schema.json` (T40 session); Laravel public section (this thread).

## 8 · Built: wave 1, Sentinel side (11 Dec 2026, owner "Yes approved … Build wave 1 … follow the doc")

Owner, 11 Dec 2026: **no minimum number of paper trades** before a strategy is shown (no "Too early" gate); the
numbers are shown as they are, with their count.

- **Contract** `contracts/public_lab.schema.json` (v1): `index.json`, `strategy/<id>__<market>.json`,
  `replay/<id>__<market>__<entry ms>.json`. The Laravel public section reads only these files.
- **Config** `config/public_lab.json`: lag per venue (NSE / MCX 30 days, CoinDCX 1 day), tag labels, the SEBI circular
  link (+ NSE copy), the disclaimer, the forbidden words, replay limits. Changing it is an owner decision.
- **Publisher** `bots/tradegenome_sentinel/publiclab/` (`publish.py`, `guard.py`, `python -m … publiclab build|run`;
  job `public-lab` in `sentinel_job.py`, not enabled yet). It reads the registry, the strategy-stats answers
  (doc 110 §4), the stored 1-minute bars and the viewer's `/api/story`, never changes them. It writes:
  - closed paper trades older than the venue's lag;
  - test numbers in R and points (no USD, no quantities, no real trades);
  - the rule sheet;
  - up to 30 replays per strategy x market (1-minute bars that contain the setup and the entry; the engine's story
    stripped of notes and positions; `pause_ms` = the entry, for the challenge).

  A strategy with a forbidden word anywhere is not written ("refused"). Options strategies (rsi5232) stay off in
  wave 1.
- **Trial on the T40's data 11 Dec (read-only, to a scratch folder):** 11 strategy x market files, 143 replays,
  3.4 MB, 0 refused; every replay contains its entry. Tests: `tests/test_sentinel_publiclab.py` (lag 1 day / 30 days,
  no owner money, words, contract fields, options off).
- **Next:**
  - a push of `storage/bot-sentinel/public` to the public host (one app-map entry);
  - enabling the `public-lab` job: owner yes, with the host.

### 8.1 · Contract v2 (11 Dec 2026, for mockup 111 v2)

`contracts/public_lab.schema.json` v2 only adds fields; a reader accepts v 1 and 2. Per strategy x market:
- **`verdict`** `{code, words, basis}`: past facts only. Codes: held_up (net after fees > 0 and ahead of ≥ 95 % of
  random runs), did_not_hold_up (net ≤ 0 or < 80 %), mixed, only_in (held up here but lost on another tested
  market), gained_in_test / lost_in_test (no random comparison recorded). A `verdict` in the registry's
  `markets.<m>.public` block wins.
- **`random_beaten_pct` + `random_note`**: only from the research record, never estimated. Today set for
  ema200-trendline gold 99.8, asia-sweep-fvg gold 99.7, ema5 silver 70; null elsewhere until a research session adds
  it.
- **`other_markets`**: the same rule on its other tested markets.
- **`equity_curve`**: cumulative R per backtest trade, ≤ 300 points, cut at the venue lag.
- **`versions`**: the registry history, current flagged.
- **`rules[].at`**: the moment in the source video.
- **`still_fails_if` / `try_it`**: from `strategy_library/entries/<id>/public/<market>_grid.json` when the research
  wrote one. None exists yet; the page hides these blocks while null.
- **`session` + `next_session_ms`**: from the registry's public block. Today: asia-sweep-fvg (20:00–24:00 New York)
  and asia-box-breakout (06:00–16:00 London).

Trial on the T40's data: 11 files, 0 refused; numbers equal the registry evidence (e.g. ema5 silver −17.41R, trendline
+48.82R).

### 8.2 · Contract v3 (11 Dec 2026, owner: "give list of backtest", replay "like Sentinel")

- `strategy.backtest_trades[]`: every backtest trade before the venue lag (entry, SL, target, exit, result, R, points),
  each with `replay` when one was written.
- Replays for the newest `max_backtest_replays` (60) backtest trades plus up to 30 paper trades per strategy x market.
  `replay.tf_ms` and `replay.version` were added.
- A replay is built once and reused while the strategy version is the same (a closed trade never changes). Only new
  trades ask the viewer for a story (speed rule). The first full build on the T40 asks for ~730 stories (~7 min); later
  builds ask only for the new ones.
- The replay file carries the engine's own story (`/api/story`, the same JSON the Sentinel Story view draws) + 1-minute
  bars. The public page draws it with Sentinel's own Story renderer (owner: "replay must be like sentinel"), not a
  second drawing.

### 8.4 · Contract v4: the trade card (12 Dec 2026, owner "when story end people want to see the complete details")

Each replay carries `summary` (field names agreed with the page side):
- side, result, r, net_pts, fees_pts (null: not separated in the records);
- entry {ms, price}; stop {price, words}; target {price, words} | null. The words are the story's own level tip,
  e.g. "1.5 ATR inside the box".
- exit {ms, price, reason stop | target | time | trail | other, words}. The reason comes from the record's exit_kind,
  else from the story's last step words, else from the exit price.
- held_ms; best_r / worst_r: furthest in favour / against, from the 1M candles between entry and exit.
- session (the tracker's own label), weekday (IST), bias (doc 106: with / against the higher-timeframe trend, or
  mixed).
- rank {n, of} by R among the backtest trades; strategy {trades, avg_r, win_pct}.

Trade rows also carry session + exit_kind. Replay format 5 rebuilds every replay once. A reader accepts v 1–4
(`config/public_lab.php`). Trial on the T40's data (asia-box + trendline): exits stop 67 · target 27 · time 20 ·
trail 20; 0 refused.

### 8.5 · Built: the trade card, page side (12 Dec 2026)

When Play passes the exit, a "Trade details" sheet opens (phone: bottom sheet; laptop: side drawer, `tradecard`
overlay on `/lab/{market}/{id}/trade/{ms}`). The 📋 Details button opens it again, but only once the replay has passed
the exit and any "Would you take it?" answer is in. It shows: result badge + R (+ points after fees when published),
side, time held; entry / stop + words / target / exit + reason; furthest in favour / against; session, weekday, trend
label; "Nth best of M trades", the test's average trade and win %; the rule's numbered steps and checks; the visitor's
own Take/Skip answer with the crowd; then Replay · Next/Previous trade · Would you take it? · Share · All trades. Past
facts only, points and R, no money, no advice. Reads `replay.summary` (v4) and falls back to the trade row + story
for older files; rank and the test average also come from the page (`TradeStory::render` → `data-card`). Code:
`resources/js/lab-story.js` (`card`), `trade-story.blade.php`, `lab.css` (`.lab-kv*`).

**Changed 12 Dec 2026 (owner: "it comes immediately after the story end; Trade details button not within mobile
area"):** the sheet no longer opens by itself. At the end a result strip sits on the chart's lower edge
(`#lab-end`: WIN/LOSS + R, why it ended, time held, **Trade details ›**), so the last candles stay visible; the sheet
opens only on that tap or 📋 Details. The toolbar wraps (no sideways scroll), so Details is always on a phone screen.
The strip hides when Play starts again. Checked 360 px, Pixel 5, 1366, light and dark (a31f1cde).

Toolbar (owner 12 Dec 17:32 IST, "put it in one line, make time part scrollable", "at the end make details
highlighted and point to it"): one line at every width; the strategy's own timeframe is first and selected, the other
timeframes scroll sideways; Play, speed and 📋 Details stay fixed on the right. At the end Details turns accent,
pulses four times and a "The full trade is here" pointer sits under it; the result strip on the chart opens the card
too. Play or opening the card clears the highlight.

### 8.6a · Page side for contract v5 (12 Dec 2026, owner 18:25 IST: "go with your recommendation … entry exit risk target
etc must be in details")

- **Rule sheet in full:** `rules[].part` (idea, market_time, setup, entry, stop, target, management, exit, risk, filters,
  costs) is shown as headed sections in that order (`LabStrategyPage::RULE_PARTS`, `ruleSections()`); entry / stop /
  target / exit carry an accent edge. Each part has its own ⚑ Flag; flags store the step number (column is 10 chars).
  An old flat list still shows as numbered steps.
- **Badges** (owner chose the past-fact wording): held_up ✅ Held up in our test · did_not_hold_up ❌ Did not hold up ·
  watching 👀 Watching on paper · only_in 🔸 / mixed 〰 / gained 📈 / lost ❌ + the publisher's words
  (`LabStrategyPage::badge()`), on the strategy page and the leaderboard.
- **₹1 lakh what-if** (owner chose: ₹1,00,000, 1 % of the balance a trade, after fees): tile + drawer after the guess,
  choices 0.5 / 1 / 2 % from `what_if.choices`, deepest fall, "Past test, not a forecast. Hypothetical: no real money
  was traded."; paper line from `paper.what_if`; the trade card shows `what_if_1` (balance before, this trade, after).
  Indian grouping (₹1,24,000). The page only shows the publisher's numbers (speed rule).

### 8.6 · Contract v5: full rule sheets, the ₹1 lakh what-if, "Watching on paper" (12 Dec 2026)

Owner 12 Dec 2026 (18:25 IST): "go with your recommendation … information must be clearly written … entry exit risk
target etc must be in details". Publisher side (page side: coordinator, f98f2f3b):
- **Rule sheet** = `bots/tradegenome_sentinel/publiclab/rules/<id>.json`, one per public strategy, plain full sentences
  written from the engine and its spec (a description, no rule change). Parts: idea, market_time, setup, entry, stop,
  target, management, exit, risk, filters, costs; **idea, setup, entry, stop, target, exit, risk and costs are
  required**. The sheet names the strategy version it describes: a new version without a new sheet, or a missing part,
  = the strategy is refused (not published). Per-market numbers (EMA5 on silver / crude) come from the sheet's
  `values` (`{gap}` etc.). Published as `rules[] = {part, title, text, at}`. Changing a sheet = a commit, read by the
  next publish.
- **₹1,00,000 what-if** (`what_if` on the backtest and on `paper`): compounding, each trade risks 0.5 / 1 / 2 % of the
  balance at that time, from each trade's R after fees and slippage; end, max drawdown %, worst month; label "past
  test, not a forecast". Each trade row and `replay.summary` carry `what_if_1 = {before, after, change}` at 1 % (the key
  is not `pnl`: guard.py refuses that name). The only rupees on the site; hypothetical, never the owner's money.
- **Verdict `watching`**: no closed backtest trades yet but the paper record runs → "Watching on paper".
- Format-5 replays get `what_if_1` added in place (no story call); format 6.

### 8.7a · Page side for contract v6: the rules in pictures (12 Dec 2026, owner 18:47 IST "image speak louder")

- Trade page `?shot=1&at=<ms>&theme=light|dark`: the chart alone (no header, toolbar, panel, strip, signpost), clock at
  `at` with the story drawn up to it, last ~48 candles in view; `body[data-shot-ready="1"]` once drawn. Without
  `shot`, `?at=` opens a normal trade page at that moment ("▶ Play this trade from here").
- Pictures are served only through `/lab/img/{market}/{id}/{file}.webp` (`LabPictureController`), and only files the
  strategy's `gallery[]` lists (`FileLabSnapshotRepository::picture`), cached a day.
- Rules drawer: each part shows its pictures above its text; tile "🖼 The rules in pictures" opens all of them; a tap
  opens the picture large (theme-matched light/dark file) with its caption and "▶ Play this trade from here".
### 8.7 · Contract v6: rule pictures (12 Dec 2026, owner "put some real image as gallery … image speak louder")

`nice -n 19 python -m bots.tradegenome_sentinel.publiclab gallery` (off the live path, once per strategy version;
then a build). Per strategy x market, from its public backtest replays: the biggest win and the stop-out nearest −1 R.
Pictures: setup (the setup-ready step), entry (+3 candles), management (first stop move, trailing rules), target or
exit (+3 candles after the exit) from the win, stop from the loss. Each = the lab's own trade page in shot mode
(`/lab/<m>/<id>/trade/<entry ms>?shot=1&at=<ms>&theme=light|dark`, page side by the coordinator), captured by
`publiclab/shots.cjs` (Playwright, 800x450 at 2x (1600x900 px; readable on a phone), WebP 0.8 via Chromium's canvas encoder), saved to
`public/gallery/<id>__<market>/<n>-{light,dark}.webp` + `gallery.json` (version, items). The publisher copies the items
into the strategy file `gallery[] = {part, caption, entry_ms, at_ms, result, light, dark, w, h}` only while the
manifest's version is current and every file exists. Captions come from the engine's story words + the date and pass
the words guard. A failed capture writes no manifest. Same lag as every public item (the replays already obey it).

### 8.8 · Comments on a strategy and on each trade (12 Dec 2026, owner "each trade has comments", then "next point")

- Tables `lab_comments` + `lab_comment_marks` (migration `2026_12_12_190000_create_lab_comments_tables`), anonymous like
  the other lab tables (visitor hash only). `entry_ms` null = a comment on the strategy's rules.
- Livewire `PublicLab\Comments` (one component, used twice): the strategy page tile "💬 Comments (n on the rules · m on
  single trades)" and the trade page's 💬 button (with a count) and the trade card's 💬 Comments button.
- Checked on the way in (`PostComment`): no links, handles, phone numbers, group invites (VisitorText), no paid-group
  pitch ("join my group", "dm me", "VIP group", "free signals"…) and none of the site's forbidden words except the
  everyday "should / best / safe". Writes are limited per visitor and per address (LimitsVisitorWrites).
- Shown at once; 👍 Helpful (once per visitor, sorts the list); ⚑ Report: three reports hide it until the owner
  looks. Owner review page `/admin/system/lab-comments` (left menu "Lab comments"): show, hide or remove.

### 8.8 · Contract v7: covers, the picture story, the weekly post (12 Dec 2026, owner "implement all")

Publisher side (`publiclab/covers.py`, page side by the coordinator):
- **Cover** per strategy x market: its entry picture (else setup), with name · market, the badge (✅ Held up in our
  test / ❌ Did not hold up / 👀 Watching on paper / the verdict words), "N trades · net ±X R after fees" and the
  `cover_footer` line (config; the domain goes there once bought and published). `cover/<id>__<m>.jpg` 1200x630 for
  link previews (JPEG), `cover/<id>__<m>-thumb.webp` 480x252 for the leaderboard; strategy `cover`, index `cover.thumb`.
  Remade only when the printed text or picture changes (`publiclab covers`, nice 19).
- **Picture story**: gallery items gain `rule_text` (that part's sheet sentence) and `pair` (win exit/target, loss stop).
- **Weekly post** (`publiclab weekly`): `weekly/<yyyy>-W<ww>.json` = strategies whose current version is dated in the 7
  days, how many held up, plain words to paste (guarded, "education only, not advice"), and a collage `.jpg` of up to 3
  covers. Nothing is sent: the owner posts by hand until a channel exists and the site is published.

### 8.9 · Page side for contract v7 (12 Dec 2026, owner 19:42 IST "implement all")

- **The rule in pictures** page `/lab/{market}/{id}/pictures` (`Livewire/PublicLab/StrategyPictures`, view
  `strategy-pictures`): the gallery in rule order (setup, entry, management, target, exit, stop), each slide with its
  caption, "The rule:" sentence (`rule_text`, else the sheet text for that part) and ▶ Play this trade from here; last
  slide "Same rule: one win, one loss" from the `pair` pictures. Phone: one slide at a time (scroll-snap, ‹ › and a
  counter, arrow keys, `#stop` style links open at that part); laptop: two columns. 404 without a gallery.
- **Strategy page**: an opening picture under the idea, "▶ See the rule in N pictures" (the cover after the guess, the
  first rule picture before it, so the verdict stays locked); the 🖼 tile now opens the pictures page.
- **Leaderboard**: the cover thumbnail per row (a card per strategy on a phone, a picture column on a laptop), blurred
  until the visitor has guessed that strategy.
- **Link previews**: og/twitter tags on the strategy and pictures pages (`Livewire/PublicLab/OpenGraph`, layout `lab`),
  image = the cover.
- **Pictures served** only when the strategy lists them (`picture()` takes `gallery/…` or `cover/…`), routes
  `publiclab.cover` (og|thumb) and `publiclab.weekly` (`/lab/weekly/<yyyy>-W<ww>.jpg`).
- **Weekly post, owner only**: `/admin/system/lab-weekly` (left menu "Lab weekly post"): the newest weekly posts with
  picture, words + link, Copy text and Download picture. Nothing is sent.

## 9 · Built: wave 1, Laravel side (11 Dec 2026)

Mockup 111 v2 (owner 11 Dec: "no need to make so long page, use modern pop up, model, side drawer"): the answer on
one screen, every deeper part one tap away. Built as the public section `/lab` (no sign-in), DS-1 tokens only.

| Piece | Where |
|---|---|
| Read the published files (contract v1; only listed replays; no path escape; a file of another version is ignored) | `app/Domain/PublicLab/Repositories/File/FileLabSnapshotRepository.php`, folder from `config/public_lab.php` (`PUBLIC_LAB_SNAPSHOTS`, default `storage/bot-sentinel/public`) |
| Visitor actions: test requests + votes, guess first, "Would you take it?" answers, rule-step flags | `app/Domain/PublicLab/{Actions,Models}`, `EloquentLabEngagementRepository`, migration `2026_12_11_160000_create_public_lab_engagement_tables`. Visitors are anonymous: a random cookie stored as a keyed hash (`Support/Visitor`); no user_id, IP or account. Notes refuse links, group invites, handles and phone numbers (`Support/VisitorText`) |
| Pages | `app/Livewire/PublicLab/{LabHome,StrategyPage}`, views `resources/views/livewire/public-lab/`, layout `layouts/lab`, components `components/tg/lab-{top,overlay,tag}`, `resources/css/lab.css`, `resources/js/lab.js` (overlays, theme, share) |
| Guess first | the result (numbers, curve, test record, leaderboard row) stays locked until the visitor guesses; then their guess vs the crowd |
| Backtest trades (contract v3) | strategy page tile + drawer "Backtest trades (N)": every trade, newest first (day, side, entry → exit, SL, target, R), each with ▶ Story when the publisher wrote its replay; locked until the guess |
| A trade told on the chart (owner 11 Dec 17:30 IST: "replay must be like sentinel … story … for public to play with") | page `/lab/{market}/{id}/trade/{entry ms}` (`app/Livewire/PublicLab/TradeStory`, view `trade-story`), `resources/js/lab-story.js`: loads Sentinel's own `viewer/static/{story,palette,chartnav,sessions}.js` and `story.css` unchanged in kind (one renderer, SC-1 R1) and hosts them on lightweight-charts with the published 1M bars: timeframes, Play / speed, Whole trade, numbered steps, the step list, what the rule saw. `story.js` has `Story.setup({public, load})`: the public panel has no notes, no way back to the owner's views, no Live, no bells. Prev / Next walk the strategy's published replays. `?challenge=1` = "Would you take it?": plays to the setup, stops one minute before the entry, hides the story list until the answer, then plays on |
| Tests | `tests/Feature/PublicLab/` (19): reader, pages, backtest list after the guess, trade page only for a published replay, challenge answers, the words guard, delay tag + SEBI link + disclaimer on every page |

Shown in wave 1 only what contract v1 carries. **Contract v2 needed** (publisher side) for the rest of mockup 111 v2:
the verdict (held up / did not / only in …), "random entries did worse in X %", other markets, the backtest equity
curve, versions with their results, source video times per rule step, the "Still fails if…" and "Try it yourself"
grids, the next session time. Until then the page says "gained / lost in the test" from the backtest net R.
Wave 2 (accounts): follow, streaks and levels, discussion, concepts + quizzes, face-off, creator claim.
The design check (`design/check.py`, T40 tree) runs on `/lab` before it goes public.


## 10 · Go-live plan on the current (Hetzner) server (owner 12 Dec 2026 21:15 IST: "go live on our current server, plan first")

PLAN ONLY: nothing on the server changes until the owner says yes to each gated step; nothing is public until "publish".

**Shape.** The public site is a separate, lab-only copy of the app on the Hetzner server (157.90.244.59), never the
owner's full TradeGenome: its own folder, its own small database (only the `lab_*` tables: guesses, votes, requests,
comments), only the `/lab` pages + the image routes + one owner login for comment review and the weekly post. No
owner data, trades, broker keys or Sentinel on it. The T40 builds the files (publisher, as now) and pushes them one
way to the server (rsync over SSH, a key that can only write that one folder). The server never calls the T40
(speed rule: public traffic never on the T40).

**Server state last seen (TODO 0g, 21 Nov):** 4 GB RAM, no swap (scheduler OOM-killed 39 times), disk 87–95 % (MySQL
option chains, other sites), old app c68be273 with local changes, broker sidecars. So step 1 is a fresh read-only check.

| # | Step | Gate |
|---|---|---|
| 0 | Owner buys thetradegenome.com (domain only); decide Cloudflare free in front (recommended: HTTPS, caches images and files, hides the server IP, absorbs spikes) | owner |
| 1 | Read-only health check of the server: disk, memory, swap, PHP version, nginx sites, what still runs (old app, sidecars, other sites) | owner OK to log in |
| 2 | Prepare: 2 GB swap; free disk to ≥ 10 GB (old option-chain data is on the T40 already, confirm first); PHP 8.5 + extensions beside the old PHP (old app untouched) | owner yes (production changes) |
| 3 | Lab-only mode in the code (work copy, tests): a config switch that registers only the lab routes + owner login, lab tables only; nginx site for the domain → the lab folder | build on T40, tests |
| 4 | Install the lab copy on the server (git deploy, `.env` by the owner: DB password, app key), migrate the `lab_*` tables only | owner yes |
| 5 | Push: enable the T40 `public-lab` job + gallery/covers/weekly at low priority, rsync `storage/bot-sentinel/public` → server every 5 min, only when files changed | owner yes |
| 6 | Domain: DNS to Cloudflare / the server, Let's Encrypt HTTPS, robots + sitemap, link-preview test (WhatsApp / X) | owner (DNS) |
| 7 | Before going public: privacy notice + terms + takedown/grievance contact page (cookies, comments, names: India DPDP Act 2023), the lawyer's check of the SEBI reading (§6), rate limits on guesses/comments/requests, a 503 "maintenance" switch, uptime check, nightly backup of the lab database | owner + lawyer |
| 8 | Soft launch: the real domain behind a password for the owner only; Playwright check on phone + laptop | owner check |
| 9 | "publish": remove the password; announce (weekly post) | owner says "publish" |

**Rollback:** the maintenance switch or DNS off; the T40 and Sentinel are not affected by anything on the server.
**Capacity:** pages read ready-made files; images go through Cloudflare's cache; 4 GB is enough for the lab alone if
the old app's scheduler / sidecars are stopped or limited (decide in step 1). Memory `t40-main-server-decision` said
the Hetzner server would be deleted once broker feeds run from the T40: hosting the lab there changes that (keep it,
or move to a small India VPS later = copy + DNS).

**10.1 · Revised (owner 12 Dec 2026 21:23 IST): "use the tradegenome space and database on Hetzner; delete database data
which are not required".** The server hosts two sites, tradegenome and globetrader; globetrader is never touched. The
lab reuses the tradegenome folder, MySQL database and its user. Order (each gated, PLAN ONLY):
1. Read-only inventory (owner OK to log in): tables + sizes + row counts, services (scheduler, worker, Kotak / Fyers
   sidecars), disk, swap, PHP, nginx sites + domains, which `.env` keys exist (names only, never values).
2. Confirm nothing on the T40 still depends on the server (feeds, db:pull, broker relay).
3. Full backup to the T40 before any delete: compressed dump of the tradegenome database + the folder (incl. `.env`,
   kept private on the T40), counts checked against the server (memory `feedback-t40-data-never-deleted`).
4. Stop and disable the old tradegenome services (scheduler, worker, sidecars) — owner yes.
5. Empty the database: the public lab must hold no owner data (users, trades, journals, broker tokens, market data
   all go; ~24 GB option chains were the bulk). Drop every table (backup proven first), keep the database + user, run
   only the lab migrations, one owner login with a new password — owner yes (not undoable on the server; the T40
   backup is the copy).
6. Replace the code in the same folder with current main in lab-only mode (old local changes saved in the backup);
   binlogs 1 day or off; swap 2 GB; PHP 8.5 beside the old PHP if globetrader needs the old one.
7. Then §10 steps 5–9 (push job, domain + HTTPS, privacy/terms/lawyer/limits/backup, soft launch, "publish").

**10.2 · Step 1 done: read-only inventory of the Hetzner server (12 Dec 2026 21:30 IST, owner "Yes you can").** Logged
in as `tgsync` (key only, no sudo; MySQL `tg_archive` = SELECT). Nothing was changed.
- **Machine:** Ubuntu, 4 GB RAM (2.2 GB available), swap 1 GB (234 MB used), disk 38 GB at 52 % (18 GB free), up 195
  days, load 0.0. PHP 8.3.31 (fpm), MySQL, Redis, nginx.
- **Sites (nginx):** `marketplace` on :80 by IP (149 MB), **tradegenome on :8080 by IP** (2.1 GB folder incl. the
  sidecar venvs), `globetraderNew` (2.6 GB) + `globetraderNew-v1` (282 MB) on `*.157.90.244.59.nip.io`. No real domain
  on any site.
- **tradegenome processes:** `schedule:work` + `queue:work redis` (up 21 days), Kotak sidecar + Fyers sidecar (uvicorn,
  as root, up ~127 days), php-fpm. **Collection stopped 23 Nov 06:00 UTC** (last rows in instrument_bars, quotes,
  option_chain_captures, observations): the T40 became the sole collector that day.
- **Checkout:** 77f1c310 (21 Nov 2026), no uncommitted changes; `.env` readable only by root/www-data (keys not listed).
- **Database `tradegenome`: 3.0 GB, 91 tables.** Market data ≈ 2.95 GB: instrument_quotes 1.27 GB (1.29 M rows),
  option_chain_captures 492 MB, instrument_master 366 MB, option_chain_pattern_occurrences 292 MB,
  provider_health_events 191 MB, instrument_bars 187 MB, market_candles 78 MB, option_structure_facts/edges 99 MB,
  option_chain_strikes 27 MB (already trimmed), provider_instrument_map 22 MB, instruments 20 MB, observations 12 MB, the
  rest < 10 MB. Product tables are tiny: users 7 (all `tradegenome.test` seed accounts), trades 10, journal_entries 29,
  trade_legs 141, execution_reviews 30, strategy_executions 69, strategies 5, broker_sessions 3.
- **Server vs T40:** every product row id on the server also exists on the T40 (users 7/7, trades 10/10, journal 29 of
  31, strategies 5 of 10, strategy_versions 7 of 12, execution_reviews 30 of 280): nothing product-side lives only on
  the server. Market tables: the T40 archive (`server_sync status`) confirmed days **to 20 Nov**; last copy 22 Nov
  06:00 UTC. So the server's market rows from 21 Nov to 23 Nov 06:00 UTC may exist only there → the full dump in
  step 3 keeps them before anything is deleted.
- **T40 dependencies:** none running. `server_sync` has no timer (last run 22 Nov); `DB_PULL_SCHEDULE_ENABLED=false`;
  `sentinel-archive` only archives locally + pushes the backup. Open: whether any broker app still uses this server's
  IP / redirect URL (the Kotak + Fyers sidecars still run here).
- **Security:** `PermitRootLogin yes`, password login on (default), **fail2ban not running**, ufw active. Before going
  public: key-only SSH, no root password login, fail2ban.
- **Proposed delete list (after the step-3 dump is proven on the T40):** every one of the 91 tables in `tradegenome`
  (market, reference, product, logs; the public lab keeps none of them), then the lab migrations create only
  `lab_*` + users/sessions/cache/jobs/migrations. Frees ≈ 3.0 GB of tables (+ their binlogs). Disk is not short today
  (18 GB free), so the reason is privacy, not space. Also stop/disable: tradegenome scheduler, worker, both sidecars
  (≈ 200 MB RAM back), after confirming no broker uses them.

**10.3 · Cleanup done on the Hetzner server (12 Dec 2026, owner: "No stop all"; "Yes, delete all tables in the
tradegenome database on Hetzner"; "Backup not req").** Root access = the T40 key `~/.ssh/tg_hetzner_root_ed25519`
(added by the owner).
- Stopped + disabled: `tradegenome-scheduler`, `tradegenome-worker`, `tradegenome-sidecar`, `tradegenome-sidecar-fyers`
  (no /var/www/tradegenome process left). nginx, php8.3-fpm, MySQL, Redis untouched; marketplace 200, globetrader 302.
- Database `tradegenome`: all 91 tables dropped (no backup, owner's decision); the database and its MySQL user kept.
  `globetradeNew` (254 tables) and `marketplace` (60) unchanged, counted before and after. Binary logs purged (6 → 1).
- After: disk 52 % → 41 % (22 GB free), memory 2.4 GB available, swap 40 MB used.
- Open: login security (owner logs in as root with a password via PuTTY; user `deploy` has a password and no key;
  fail2ban not installed): owner to choose (a) keep passwords + fail2ban or (b) keys only. The users `tg_archive` /
  `tg_retention` (MySQL) and `tgsync` (SSH) still exist; remove once nothing needs them. Lab install waits for the
  account-model decision (Lab open + login for a limited journal, owner 12 Dec).

DECIDED 12 Dec 2026 (owner, 22:03 IST: "Yes yes" to the login plan): **release 1 = the Lab open to everyone, no
login**; **release 2 = sign-in (email code + Google) and a limited journal + analysis at /app** on the same site. The
owner's own data, Sentinel, brokers and admin stay on the T40 only.
### 10.4 · Lab-only mode, Laravel side (12 Dec 2026, owner 22:03 IST "Yes" to release 1 = lab open, no login)

`PUBLIC_SITE_ONLY=true` in the public server's `.env` (config `public_lab.site_only`, default off so the T40 is unchanged)
turns on `App\Http\Middleware\PublicSiteOnly`, first in the `web` group: only `/lab*`, `/livewire/*`, `/up`, `/login`,
`/logout` and the owner's `/admin/system/lab-comments` + `/lab-weekly` answer; `/` goes to `/lab`, the post-login
`/admin/dashboard` goes to lab-comments; every other route (journal, admin modules, `internal/sentinel/*`) is 404.
Tests: `tests/Feature/PublicLab/PublicSiteOnlyTest.php`. Release 2 (sign-in + a limited journal at `/app`) widens this
list on purpose, with its own tests. Server SSH: owner's choice (a), passwords kept + fail2ban.

**10.4 · Installed on the Hetzner server, private (12 Dec 2026 23:05 IST).** Owner's words: "1 not req, 2 delete,
3 delete, 4 delete all the table and create what req for go live"; option 2 ("keep tradegenome, update via git, run
the migration"); "Yes, set the MySQL trigger setting on Hetzner, and do steps 5 and 6".
- `/var/www/tradegenome` = current main (deploy kit `deploy/public-site/`), `.env` from `env.template`
  (PUBLIC_SITE_ONLY=true, no broker / Telegram / sidecar keys; DB login carried over on the server). The old app and the
  four old systemd units are deleted. fail2ban not installed (owner: not required).
- MySQL `log_bin_trust_function_creators = 1` (persisted); all migrations ran: 124 tables.
- nginx :8080 private: the server itself without a password, everyone else needs the owner's preview password
  (`/etc/nginx/tradegenome-preview.htpasswd`, made by the owner). Before: `/root/nginx-tradegenome-before-20261212.conf`.
- Lab files: user `labpush` (locked password, key only, `rrsync -wo /srv/lab-public`); the T40 pushes every 5 min
  (`tradegenome-lab-push.timer`); the files are kept fresh by `sentinel@public-lab` (enabled); daily 03:40 IST
  `tradegenome-lab-daily.timer` = gallery, covers, weekly, then the lab database backup to `~/backups/lab/` (14 kept).
- Still to do: a read-only GitHub deploy key (server key `/root/.ssh/tg_github_deploy`) so the folder becomes a git
  checkout (`git pull` + migrate + build); the owner's preview password and admin user; domain + HTTPS; "publish".

**10.5 · The server folder is a git checkout (12 Dec 2026 23:12 IST).** The owner added the read-only deploy key
(`/root/.ssh/tg_github_deploy`, write off). `/var/www/tradegenome` = shallow clone of main; `.env` kept. **Update =
`bash /var/www/tradegenome/deploy/public-site/update.sh` as root** (maintenance page, git pull, composer --no-dev, npm
build, migrate, caches, reload). Checked after the swap through 127.0.0.1:8080: /lab, strategy, pictures, trade, cover
200; /admin/journal, /internal/sentinel/strategies 404; nothing to migrate.

**10.6 · PUBLISHED on the server address (12 Dec 2026 23:11 IST, owner: "Right now publish, give url as we had for
tradegenome; when I purchase then we will point").** The preview lock is off: **http://157.90.244.59:8080/lab** is open
to everyone (lab-only mode; `APP_URL` = that address until the domain). The private conf is kept in
`/root/nginx-tradegenome-private-20261212.conf`. Checked from the T40 (outside the server), Pixel 5 + 1366, light + dark,
before + after the guess: /lab, strategy, pictures, trade 200, 0 errors, no sideways scroll; /admin/journal and
/internal/sentinel/strategies 404. Still before the domain: privacy notice + terms, the lawyer's check (§6), HTTPS.

**10.7 · Privacy, terms and contact pages (12 Dec 2026).** `/lab/about/privacy`, `/lab/about/terms`,
`/lab/about/contact` (Livewire `PublicLab\InfoPage`, views `info-*.blade.php`), linked from every lab footer
(`<x-tg.lab-links />`) and the ☰ menu; open under `PUBLIC_SITE_ONLY`. Privacy lists what is kept (visitor cookie,
what visitors send, theme in the browser, server logs ≤14 days) and what is never done. Terms = education only,
past results, no advice, takedown route. The contact email comes from `PUBLIC_LAB_CONTACT_EMAIL` (owner to give
it; until then the page shows the takedown steps without an address). Forbidden-words test covers the three pages.
Still before the domain: lawyer's check (§6), HTTPS.

**10.8 · Uptime watch (12 Dec 2026).** The Feed Guard (`feedguard/public_site.py`, in `feed_watch.py`) opens
`public_site_url` from `config/public_lab.json` every 5 min from the T40; 2 failed looks in a row (no 200, or no Lab
page) → one ops message; the first good look → "back up". Read-only. Visitor write limits already exist (per visitor,
LabPagesTest). Tests: `test_sentinel_feedguard_public_site.py`. Live once the Feed Guard restarts (owner's yes).

**10.9 · "Why it held up / did not hold up" (12 Dec 2026, owner's pick on the next-points card).** The publisher adds
`strategy.why` (`publiclab/why.py`, contract v7 additive field, no version bump): cohort splits of the page's own
backtest trades (long/short, session of the entry via `session_catalog`, how trades ended, first/second half of the
test) with trades, win % and net per group, the 5 largest wins (or losses) against the rest, and plain sentences
(`lines`, `text`) built only from those numbers plus the random comparison and other markets that lost. Null under 5
trades; groups under 5 trades are marked "few trades". Descriptive only (guard words checked, no causes). The page
shows a 🔍 tile after the guess ("Why it held up" / "Why it did not hold up" / "Where the result came from" by
verdict) that opens a drawer with the sentences, the two top-vs-rest boxes and the group tables. Pages only display.

**10.10 · Risk box (12 Dec 2026, owner: "Ok riskbox finish").** The publisher adds `strategy.risk`
(`publiclab/risk.py`): median stop size in points and % of price (entry–stop, else the row's `risk_pts`, now kept on
backtest rows), fees + slippage as % of the stop (from net vs gross points, else a full stop's loss beyond −1 R),
stop-hit % over the trades whose exit is known, the longest losing run and its R, the deepest drop from a high in R
with how many trades it took and when it was back, average win / loss and the worst trade. Null under 5 trades. The
page shows a ⚖️ tile after the guess and a drawer with the figures and the 1 %-risk reading of the drop.

**10.11–10.14 · The four lab points, page side (13 Dec 2026, owner: "Do all end to end in one go").**
- **Share cards:** the share sheet shows the result card (cover.og) after the guess, or the "I beat the crowd" card
  (cover.crowd, no numbers) when the visitor's guess matched the result and under half the crowd did. Phone share sends
  the picture itself (Web Share with a file), plus WhatsApp, X, copy link, save picture. `?card=crowd` makes the link
  preview (og:image, twitter large image) the crowd card. Route `/lab/cover/{m}/{id}/crowd`.
- **Would you take it? with your own stop + score:** at the pause the visitor picks ½×, as written, 1.5× or 2× the rule's
  stop. `OwnStopOutcome` walks the replay's own 1M bars (as written = the rule's trade with fees; other stops before
  fees, in R of the rule's risk; a wider stop that outlives the rule's stop runs to the rule's target or the last bar).
  `lab_challenge_answers` gains stop_mult, outcome_r, rule_r (migration 2026_12_13_070000); score = right calls and the R
  of the trades taken, shown after the story.
- **Still fails if… / Try it yourself:** the publisher's nightly variants (RC side) fill still_fails_if and try_it; the
  page shows the table with the rule as written first, and a 🎛 playground that looks up the tested cell (no compute).
- **Request credit + queue:** `lab_test_requests` gains strategy_key + tested_at (migration 2026_12_13_080000). Owner
  page `/admin/system/lab-requests` (menu "Lab test requests", open under PUBLIC_SITE_ONLY) marks a request testing /
  tested (with its page) / not testable. The strategy page says "🗳 Tested because N of you asked · first asked by X";
  the queue shows "Tested because you asked", each visitor's own requests with their place in the line, and the place
  right after a request.

**10.15–10.17 · Stats, rules open to correction, concept lessons, page side (13 Dec 2026, owner: "1 to 3 finish end to end").**
- **Stats (§10.15):** `lab_daily_stats` (day, metric, subject, count) + `lab_daily_visitors` (day, keyed visitor hash) —
  migration 2026_12_13_090000. `CountLabView` middleware on /lab counts page views (link-preview fetches as `preview`,
  robots not at all); share buttons send a beacon to POST /lab/count (allow-listed metrics, CSRF-exempt, throttled).
  Owner page `/admin/system/lab-stats` (menu "Lab stats"): visitors, views, guesses, challenges, quiz answers, shares,
  previews, comments, flags, requests per IST day (7/14/30/90), most viewed pages with all-time guesses and crowd-right %.
  Privacy page lists the daily counts.
- **Rules open to correction (§10.16):** a strategy whose rules were first published under 48 h ago shows an "Open
  review" banner (from `strategy.rules_since_ms`). Owner page `/admin/system/lab-corrections` answers rule flags:
  accepted needs the fixing version (`lab_rule_flags.fixed_in_version`) and credits the visitor on that version; kept
  shows the owner's public reply (`owner_note`). Versions also show `versions[].credit` from the registry. Creators claim
  a page from the source pop-up (`lab_creator_claims`: name, profile link, email seen only by the owner) —
  migration 2026_12_13_100000. Rule step video times were already linked (`rules[].at`).
- **Concept lessons (§10.17):** `/lab/learn` and `/lab/learn/<slug>` read `concepts/index.json` and
  `concepts/<slug>.json` (publisher, RC side): sections, real-replay pictures (light/dark, served only when the lesson
  lists them) with "▶ Play this trade", a quiz whose first answer per question is kept (`lab_quiz_answers`, migration
  2026_12_13_110000) with the crowd's right %, and the tested rules that use it. Strategy pages show "📚 Learn" chips
  (`strategy.concepts`); the top menu links Learn.

**10.18 · The public Telegram channel (13 Dec 2026, owner: "weekly post … very important for marketing").** The owner keeps
his channel, cleaned up (education-only description). A separate public bot (token only in
`~/.config/tradegenome/lab-telegram.env`, LAB_TELEGRAM_BOT_TOKEN, saved by the owner) posts. `publiclab/channel.py`,
every minute (`tradegenome-lab-channel.timer`): the weekly picture + words at `channel.post_weekday`/`post_time_ist`
(default Sunday 09:00 IST) and a "New test … guess first" card for each new strategy page or rule version, links
tagged `utm_source=telegram`, words guard first. With `channel.approval` (default on, first 4 weeks) each post first
goes to the owner's own chat from that bot with ✅ Post / ✖ Skip; only his tap posts. Nothing is scheduled until
`channel.live` is true; `publiclab channel test` sends one marked test post. The owner presses Start on the Lab bot once
so it can message him. Tests: `test_sentinel_publiclab_channel.py`.

**10.19 · Face-off, page side (13 Dec 2026, owner "Finish 13 14").** `/lab/face-off` (Livewire `PublicLab/FaceOff`) reads
`faceoff/<YYYY-MM-DD>.json` (contract v9, written by the publisher; plain JSON) and shows rounds as "Picks open",
"Running now" and "Finished rounds". A visitor picks a or b per pair until `picks_close_ms` (one anonymous pick per
pair, table `lab_faceoff_picks`, migration 2026_12_13_120000, LimitsVisitorWrites); after picking or once picks close,
the crowd split shows. Points = right picks in final rounds ("Your points: N of M"). First round 15–31 Dec 2026, then
calendar months (file on the 25th). The top bar and menu link it. Tests: `LabFaceOffTest`, words guard.

**10.20 · Session watch, page side (13 Dec 2026, owner chose "Yesterday's session, replayed").** No live view: a
finished session is shown the day after (the same one-day rule as paper trades) and never for an Indian market.
`/lab/{market}/{id}/session/{date?}` (Livewire `PublicLab/SessionWatch`) plays `sessions/<id>__<market>__<date>.json`
on the trade player (lab-story.js, with a session mode: no trade card, the session's sentence at the end), with a
pager over the last 7 sessions, a link to the session's trade replay, and a countdown to the next session. The JSON
for the player comes from `/lab/session-data/...` (`Support/SessionReplay` turns the session's lines, trades and
words into story steps; when the publisher adds the strategy's own `story`, that is used as is). Only dates before
today IST and files with `tag.lag_days <= 1` are served. The strategy page's "Next session" card links "Replay the
last session". Tests: `LabSessionWatchTest`, words guard.
