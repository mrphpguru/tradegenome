# 111 · Strategy Truth Lab: public, honest tests of popular strategies (product plan)

Status: PLAN, owner "Write it" 11 Dec 2026 14:47 IST ("I love your suggestion… I do not want to go any legal issue so
no recommendation"). Engine: doc 110 (strategy factory). Mockup: `mockups/111_truth_lab_strategy_page_mockup.html`
(owner approval needed before any build, DESIGN_SYSTEM §10).

## 1 · The promise

"Strategies people share on YouTube and social media, tested honestly on real data and then followed in public.
We show what happened, so you can learn without paying for it with your own money."

The site is **education and published test results only.** It never tells anyone to buy or sell (§6).

## 2 · What a visitor sees

| Page | What it shows |
|---|---|
| **Strategy page** (one per strategy) | the claim as published (source link, the rules in the creator's words) · our written rules, fixed before testing · verdict badge · backtest · live paper record · every trade as a Replay story |
| **Verdict badge** | one of: **Held up** · **Did not hold up** · **Too early** (fewer than N paper trades) · **Only in …** (one market / session). Facts, never advice |
| **Backtest block** | trades, net R after fees and slippage, win rate, worst losing streak, max drawdown, equity curve, "random entries at the same risk did as well in X% of runs", the same rules on a second market |
| **Cost of learning** | "following these rules for the tested period, after fees, would have changed ₹1,00,000 to ₹X" (a past fact, labelled as such) |
| **Risk box** | typical stop size, fees as a share of the stop, longest losing streak, how often the stop was hit |
| **Live paper** | runs every day in public from the day it starts; today's setup forming on the live chart (delayed, §6); results cannot be edited |
| **Replay** | any trade, step by step on the real chart (the existing Story view, doc 102): sweep, entry, stop, exit, in plain words |
| **Version history** | each rule change is a new version shown beside the old one; nothing is hidden |
| **Leaderboard** | every tested strategy ranked by its record after fees; filters by market, timeframe, verdict; the "did not hold up" list stays visible |
| **Request + vote** | visitors submit a public video/post link and vote; the most-voted are tested next |
| **Predict first** | before a result is revealed, visitors guess "will it hold up?"; after the reveal they see how the crowd did |

## 3 · Why people come back

- A weekly "Truth Report" video + short clips: one strategy, one verdict, linked to its page.
- Share images for every verdict (X, Instagram, WhatsApp), generated from the published numbers.
- Comments per strategy and per trade; "I tried this too" notes (moderated).
- Live paper pages change every day, so there is always something new to watch.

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
3. **Request + vote + predict-first.**
4. **Share images + weekly report routine**: link → rules written → backtest (~1 day) → video → paper.
5. Longer data: a long outside 1-minute series per market, kept as its own source (no vendor mixing), so tests can
   say "years", not months (memory: gold 1M on the T40 starts Jan 2026).

## 6 · Education only: the lines we do not cross (owner, 11 Dec 2026)

- **No recommendations.** No "buy", "sell", "take this trade", targets for others, or "this will make money".
  Verdict words are past facts about a test ("held up / did not hold up in this test").
- **No live signals to the public.** Public live paper is shown with a delay (e.g. after the trade closes, or at
  least 15–30 minutes late), so the site can never work as a tip service.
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

1. Public host and domain (separate small server; the T40 only publishes).
2. Paper trades before a verdict leaves "Too early" (proposal: 30 trades).
3. Public delay for live paper (proposal: shown after the trade closes).
4. Site name ("Strategy Truth Lab" is a working name).
