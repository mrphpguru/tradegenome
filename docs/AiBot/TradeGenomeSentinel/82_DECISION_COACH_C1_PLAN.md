# 82 · Decision coach C1: the read-only cockpit (build plan, no code yet)

Status: **building. Steps 1–3 done (18 Nov 2026), step 4 (beats, plan, verdict) next.** This is phase C1 of doc 79, the decision coach. It covers the five beats,
the verdict and the trade plan (stop, target, management and size, with every limit and brake of doc 79 §4), in Trading
view, for the strategies live today, plus "My trading rules" saved on the server.
- Display only: no orders and no Telegram changes in C1.
- C2 adds Take / Skip and the decision log; C3 adds your record; C4 adds the Telegram coach line.
- Mockup: `mockups/79_coach_cockpit_mockup.html`, screens 1–3.

## 1 · What C1 delivers

1. **The cockpit card in Trading view** (all six markets, desktop and phone):
   - the setup line;
   - the verdict (READY / WAIT / STAND ASIDE) with its reason;
   - the five beats, each with its source;
   - the trade plan card: stop, target and R:R; management steps; size and the limit that set it; the risk strip.
2. **The size worked out step by step**, as on the mockup's "Take it" screen, as a view only (no buttons yet).
3. **A "My trading rules" page.** It holds:
   - wallet and risk % per instrument, with a Default row;
   - allowed strategies per instrument;
   - hard limits and brakes;
   - an exit plan per strategy, picked from measured options;
   - the counter-trend option.
   
   It is saved on the server, versioned, and the same for every instrument, current and future.
4. **No setup open?** The card says "no setup from your allowed strategies" and still shows the Day and Self beats, the
   nearest liquidity and the risk strip.

**Not in C1:** Take / Skip buttons, the decision log, the SL-in-2-minutes guard, Telegram changes, personal-record
cohorts (SELF shows only today's facts and the strategy's paper record), and Sweep + shift (not live).

## 2 · Architecture

```
 strategy engines (unchanged)        the coach (new, neutral package bots/tradegenome_sentinel/coach/)
 ema5 · emabuy · trend200 · ngfvg ─► setups.py   one adapter per engine → Setup (stage, levels, steps, management)
 viewer live day: facts, regime ──► beats.py    DAY · FOCUS · TRUST · TRIGGER · SELF, each check hard / soft
 account sync: lots, SL, rate ────► size.py     fixed risk → limits 1–6 → quantity + "decided by"
 news calendar ───────────────────► plan.py     the trade plan: strategy (tested) → your default; exit plan
 journal: today's trades ─────────► verdict.py  READY / WAIT / STAND ASIDE + one-line reason
 coach/rules.json (versioned) ────► rules.py    schema, defaults, validation, versions
                                       │
              viewer/server.py  GET /api/coach?market=… (one JSON for the card; read-only)
              home/server.py    GET/POST /api/coach/rules (the one writer of rules.json) + page /rules
              viewer/static/coach.js  renders the card; app.js only mounts it in Trading view
```

- **One implementation, in Python.** The browser only draws what `/api/coach` returns. C4 (Telegram) will call the same
  functions, so the page and Telegram can never disagree.
- **Neutral names** (doc 81 §2.4): `coach/` is a tool for every strategy; nothing in it is named after a strategy, except
  each adapter in `setups.py`.
- **Strategy engines are not changed.** The adapters call each engine's own `past()` / `scan()` on the recorder's
  minutes, the same code its alerts run, so the coach can never show a different setup than Telegram sent.

## 3 · Data per beat: what exists, what C1 builds

| Beat | Needs | Source | Status |
|---|---|---|---|
| DAY | 15M / 1H bias | viewer live MTF regime rows + `setups/stage_a_bias` reader | exists |
| DAY | session, time left | `session_catalog` (doc 75) | exists |
| DAY | ATR(15M) today ÷ its 20-day median | the viewer's 15M bars | **build** (small) |
| DAY | high-impact news window | `storage/bot-sentinel/news/calendar.json` (`/api/news/next`) | exists |
| DAY | feed health | feed watch / the recorder's newest minute | exists |
| FOCUS | the setup's side vs 15M bias; nearest liquidity, room in ATR / R | lq-0.5 facts in the viewer, Asia H / L | exists |
| TRUST | the strategy's own steps, stage, time | **adapters** over each engine's `past()` / `scan()` | **build** |
| TRIGGER | entry / stop / target / management | the adapter (tested plan) or your default plan | **build** |
| TRIGGER | quantity | wallet balance (new read-only call, §8.1) × risk %, CoinDCX lot rules (`instrument_rules`), USDT→INR rate (`account/client.inr_rate`) | rules and rate exist; **balance read: build** |
| TRIGGER | open risk, group risk | open lots and their SLs (account sync `account_lots.json`, trail state) | exists; **sum-up builds** |
| SELF | trades today, day P&L, losses in a row | journal (`viewer/journal.py`), IST trading day | exists; R only where the journal has an SL (§8.4) |
| SELF | this strategy's record | the Strategies page tracker (paper / since live), cached | exists |

### Setup adapters (TRUST / TRIGGER)

| Engine | Stages it can show | Steps shown | Tested plan |
|---|---|---|---|
| EMA5 (gold, silver) | forming (return candle closed: "ready if the next close ≤ X") · ready · open | gap → return → confirm | stop setup extreme ± buffer · target 1R · Full |
| EMA buy 15M (gold) | forming · ready · ATR-skip · open | gap → return → confirm, ATR check | stop setup low − 1 · trail after 1R · Trail only |
| EMA200 trendline F1 (gold) | ready (strong break) · weak break · filled · open | line → break → strength | stop beyond the swings · step management · Trail only |
| FVG after CHoCH A (natural gas, crude) | setup (FVG found) · place (limit) · open · cancelled | CHoCH → FVG → touch | stop beyond the move · target 1R · Full |

## 4 · My trading rules (`storage/bot-sentinel/coach/rules.json`)

- **Writer:** one, the home server (8760), as alerts.json has one writer. The viewers and later Telegram only read it.
- **Versioned:** every save appends a new version (number, time, changes); older versions are kept. Each `/api/coach`
  answer names the version it used, so C2's decision log can link to it.
- **Schema (defaults in brackets, all owner-editable):**
  - `wallets`: per instrument and `default` → `{wallet: INR|USDT, account: amount | "live", risk_pct}` [INR,
    typed account, 0.5 %; gold 0.75 %].
  - `allowed`: per instrument → engine ids. Only strategies live on that instrument can be on. [all live ones on]
  - `exit_plan`: per strategy × instrument → `full | partial_trail | trail` [the tested plan]; `default_plan` [partial_trail].
  - `limits`, each `{on, hard}`:
    - against_15m [on, hard];
    - news ±min [15, hard];
    - rr_min [1.5, hard, applies to liquidity-target plans only, agreed 18 Nov];
    - daily_stop_r [−3, hard];
    - max_trades [4, hard];
    - cooloff after N losses [2 → 15 min, hard];
    - stop_wide_atr [3, soft];
    - chase_r [0.3, soft];
    - open_risk_pct [2, hard];
    - group_risk_pct [1.5, hard];
    - leverage_max [10, hard].
  - `brakes`: losses_in_row 3 → next 2 at half risk; week −6R → half risk; month −10 % → stand aside.
  - `groups`: metals xau xag · energy cl natgas · crypto btc eth. A new instrument goes to `default` (no group) until
    it is set.
  - `counter_trend`: never | warn [never].
- **The rules page** (`/rules` on 8760): the mockup's screen 3. Saving shows "version N saved". A value outside its
  range is refused with the reason, as the alerts settings do.

## 5 · The trade plan and size (doc 79 §4, exactly)

1. **Plan source:** the strategy's tested plan, else your default plan. Each number is labelled strategy / your default /
   exchange rule.
2. **Stop:** the strategy's own. Never tightened. Wider than `stop_wide_atr` × ATR(15M) gives a warning or STAND ASIDE.
3. **Target and R:R:**
   - Full: the target distance ÷ the stop distance.
   - Partial: the worst case after the first booking (+0.5R) and the trail's replay average (`trail/replay.json`, the
     strategy × instrument row, with n).
   - The `rr_min` check applies to liquidity-target plans only. Fixed-R plans show in amber.
4. **Size, in this order; the card names the limit that decided it:**
   1. risk per trade = account × risk % ÷ stop distance (INR → USDT at the CoinDCX rate);
   2. total open risk (open lots at their current SL; an SL at entry or better counts 0);
   3. same-direction group risk;
   4. margin / leverage cap;
   5. rounded **down** to the lot step; min quantity / min notional / ₹612. Below the minimum: "skip, or this needs ₹X
      risk", and risk is never raised;
   6. a partial plan needs both halves valid, else "Full only at this size".
5. **Brakes** cut risk before step 1 (half risk) or block (stand aside). The card says which brake is active.

## 6 · Verdict

| Order | Rule | Verdict |
|---|---|---|
| 1 | a hard limit fails (news, daily stop, max trades, cool-off, month brake, against 15M, R:R, open / group risk at zero room, stale feed) | ⛔ STAND ASIDE: that limit, one line |
| 2 | the setup is forming (not ready) | ⏳ WAIT: what is missing and the exact "ready if …" |
| 3 | the setup is ready / placeable and every hard check passes | ✅ READY: the plan |
| — | no setup from allowed strategies | "No setup" with DAY, SELF, the risk strip and the nearest liquidity |

- Soft checks show amber in their beat and never change the verdict.
- Words: descriptive only ("your rules are met", "your news rule"), never buy / sell / should / will. A vocabulary guard
  test, as in the analytics layer, keeps it that way.

## 7 · Where it shows

- **Trading view, side panel:** the cockpit replaces the "On this chart" note at the top. Analysis view is unchanged.
- **Phone:**
  - the card sits under the chart where the deck is;
  - the deck's nearest-level lines move inside the card's FOCUS beat;
  - the position card (doc 73) still replaces it while you are in a trade, and gains the plan steps.
- **Chart:** the setup's own marks (already drawn for live strategies in Trading view) plus the plan's stop / target
  lines and the risk / reward boxes.
- **Refresh:** each Live poll; `/api/coach` caches per minute (the engines' inputs change once a minute).

## 8 · Owner decisions (18 Nov 2026)

1. **Account size = the live CoinDCX wallet balance (option b).**
   - Account sync adds **one read-only signed call**, the futures wallet details (INR and USDT), to its `READ_ONLY`
     allowlist in `account/client.py`. Nothing that changes an order or a position is added.
   - It writes `storage/bot-sentinel/logs/account_wallets.json` with, per wallet: balance, locked (margin in use),
     available and read time.
   - The coach's "account" = the wallet **balance** (cash, without open P&L), so a trade's risk does not move with open
     P&L. Available is shown beside it for the margin check (limit 4).
   - If the read is older than 15 min or fails, the card says so, and sizing falls back to the last good balance with
     its time. It never guesses.
   - The exact CoinDCX path and fields are checked with one live read on the T40 in build step 1, before anything uses
     them.
2. **The rules page is on the home page** (8760, `/rules`): one place for every market.
3. **ATR band kept:** amber when today's ATR(15M) is under 0.6× or over 2× its 20-day median.
4. **The day runs from 05:30 IST** (the CoinDCX day). The daily stop has an R form and a money form (default 3 × the
   per-trade risk in money); whichever is hit first counts.
5. **Default plan:** book 50 % at 1R, SL to entry, trail the rest on 3M swings.

## 9 · Build order, tests, rollout

| Step | What | Done when |
|---|---|---|
| 1 | The wallet balance read (account sync, read-only) + `coach/rules.py` + `rules.json` + home `/api/coach/rules` + `/rules` page | save / version / refuse tests; the page works on the phone |
| 2 | `coach/size.py` | tests: lot step round-down, ₹612 / min notional, halves, each limit deciding once, brakes; parity with today's 📏 Size on the same inputs |
| 3 | `coach/setups.py`, four adapters | tests per engine on recorded fixtures: the same setups and levels as `past()`; forming → ready → open |
| 4 | `coach/beats.py` + `verdict.py` + `plan.py` | tests per beat and per verdict row; the vocabulary guard |
| 5 | `/api/coach` in the viewer + `coach.js` card + chart lines | Node render tests; phone and desktop screenshots on gold, silver and natural gas |
| 6 | Deploy, then **one shadow week** | the card runs; I compare each READY / STAND ASIDE with the Telegram messages and your trades, and report mismatches before C2 |

- **Effort:** about 3–4 working sessions for steps 1–5.
- **Tests:** the coach's own files, the strategy tests, and the viewer and alerts tests (the full Sentinel suite once
  before deploy).
- **No new table in C1.** C2's decision log is the first Laravel migration.

## 10 · Progress

**Step 1, done 18 Nov 2026** (b14cb67e, plus two phone fixes for the rules page):
- **Wallet balances:**
  - CoinDCX answers a GET on `/exchange/v1/derivatives/futures/wallets` with `balance`, `locked_balance`,
    `cross_order_margin` and `cross_user_margin` (checked live on the T40).
  - Account sync reads them once a minute into `logs/account_wallets.json`, which is gitignored (private).
  - available = balance − locked − cross margins. How margin in use shows is confirmed during the shadow week, when a
    position is open.
  - A failed read never stops the sync.
- **Trading rules:**
  - `coach/rules.py` and `storage/bot-sentinel/coach/rules.json`, versioned and backed up with the data.
  - Only live strategies can be allowed; exit plans only from measured options.
- **Rules page:**
  - `/rules` and `/api/coach/rules` on the home page (8760), with a "My trading rules" tile.
  - A save is refused if the rules changed since the page was opened. A bad value is refused with its reason, and
    nothing is saved.
- **Default plan, confirmed by the owner 18 Nov:** 50 % at 1R, then **B · R-steps** (rules version 2; also the code
  default). "3M swings" is not a trail Sentinel has.
- **Tests:** `test_sentinel_coach_balances.py` (4) and `test_sentinel_coach_rules.py` (6). Home, account and Linux
  ops tests pass.

**Step 2, done 18 Nov 2026: `coach/size.py`.** A pure function: everything is passed in, nothing is read, written or
ordered.
- **Order:** risk per trade → total open risk → same-direction group → margin → exchange rules → halves. The answer names
  the limit that decided and lists what each one allows.
- **Limits:** a hard limit caps the size, and blocks it with "no room left" when the room is zero. A soft one only warns.
- **Money:** the account for the open-risk and group limits = both wallets in INR at CoinDCX's rate. An open trade
  without an SL is reported, not counted.
- **The smallest order:**
  - below it means no trade: "skip, or this needs ₹X risk"; risk is never raised;
  - a 50 % plan whose halves would be too small says "Full only at this size";
  - a halving brake halves the risk %.
- **Tests:** `test_sentinel_coach_size.py` (12), including 5 parity cases that run the 📏 Size tool's own code (gold,
  silver, natural gas, BTC; both below and above the smallest order).
- **Live check:** an EMA5 gold short (3861.20, stop 3874.60) on today's INR balance, rate 102 and CoinDCX's gold lot
  rules gives 0.130, decided by risk per trade (₹177.68). Open risk, group and margin allow more.

**Step 3, done 18 Nov 2026: `coach/setups.py`.** One pure reader per live strategy, all returning the same `Setup`
shape: stage, side, levels, the strategy's own steps, the tested plan, and "ready if …" while forming.
- **Sources:**
  - ready / open setups come from the alert loop's tracked trades: what Telegram announced, with its levels;
  - forming setups come from the engine's own `scan()` (EMA5, EMA buy) and FVG after CHoCH's own "waiting" row;
  - EMA200 trendline shows its open trades (its ready moment is a single minute).
- **Stale:** a ready trade more than 10 minutes past its entry time, or a forming setup past its confirm candle, is not
  shown.
- **Tests:** `test_sentinel_coach_setups.py` (6), built on real EMA5 / EMA buy candles. The levels equal the engine's
  `levels()`, as in the Telegram text.
- **Live check, 18 Nov:** run on the T40's live state, it found the gold EMA200 trendline open short (3785.22, stop
  3805.79) and the natural gas FVG after CHoCH ready long (3.553 / 3.533 / 3.573). Both equal the Telegram "filled" and
  "setup" messages to the tick.

**Step 4, done 18 Nov 2026: `coach/plan.py`, `coach/beats.py`, `coach/answer.py`.** Pure, like steps 2–3.
- **Plan:** the trader's exit plan for this strategy × instrument (measured options only), else the strategy's tested
  plan, else the default plan. Steps in words (SL, booking, trail), R:R and where each number came from; the replay
  sample (n, avg R) when one exists. The stop is always the strategy's own.
- **Beats:** DAY (bias, session, ATR band, news window, feed), SELF (trades today, daily stop in R and money, cool-off,
  brakes), and per setup FOCUS (against the 15M, room to the next liquidity), TRUST (the strategy's own steps) and
  TRIGGER (R:R, stop width, chase, size). A hard limit is a STOP, a soft one amber, an off one silent.
- **Verdict:** STAND ASIDE (first stop, with its reason) > WAIT (forming, "ready if …") > READY ("the decision is
  yours"); OPEN shows its plan steps; NONE when no allowed strategy has a setup.
- **Answer:** only strategies allowed on the market are shown (the others are listed by name); only a ready setup is
  sized; the halving brake halves its size.
- **Rules version 1 (18 Nov, 07:16 UTC):** the news window, against-15M and R:R minimum were saved as **soft** (amber
  only), not hard as in §8. Version 2 kept that; the owner confirms or switches them back on /rules.
- **Tests:** `test_sentinel_coach_answer.py` (8), including a guard that no answer says buy/sell now, should, will,
  recommend or similar. All coach tests pass (36).

**Step 5, done 18 Nov 2026: `/api/coach` and the card in Trading view** (2ee6c843, ee7fd0f3).
- **Server:** `viewer/coach_api.py` gathers the inputs once a minute per market and calls `coach/answer.py`; nothing is
  written or ordered. `coach/inputs.py` shapes them (pure, tested):
  - DAY: the bias panel's 15M / 1H rows (turning counts as its direction), the session from the session catalog,
    ATR(15M) 14 against its 20-day median (the live recorder's minutes), the nearest tier-1 news (an hour back too),
    the feed's freshness;
  - FOCUS: the live chart's untouched key levels, one row per price, three each side;
  - SELF: the journal of every market since the month start. The day starts 05:30 IST. A trade without R (the
    CoinDCX-synced ones) counts its money ÷ its own market's risk per trade, so the day's R is the same on every card;
  - size: the wallet balances (named "not read" when older than 15 min), CoinDCX's rate and lot rules, and every open
    lot at its own SL.
  - A source that cannot be read is listed under "Not read"; the card goes on without it.
- **Page (`coach.js`, Trading view in Live only; Analysis view unchanged):**
  - side panel top: rules version and risk per trade, one card per setup (verdict, beats, plan steps, size), then DAY
    and SELF;
  - the deck under the chart (phone): the top card's verdict in one line; with no setup, the nearest level above and
    below;
  - chart: the top setup's entry, SL and target (or +1R) as dashed lines;
  - in a trade, the position card adds the open setup's plan steps.
- **Open trades:** 1R stays the strategy's first stop when the SL has moved (EMA200 trendline steps).
- **Tests:** `test_sentinel_coach_card.py` (7: inputs, Node render, escaping, vocabulary guard, page wiring). Coach 43;
  viewer, trade view, journal view, chart tools and live-delta tests pass.
- **First live answer, 18 Nov (London):** every market shows the daily stop reached (3 gold trades today,
  −₹1,016 = −5.7R at gold's ₹178 per trade), 3 losses in a row (half risk), the week at −11R (half risk) and the month
  at −23.7 % of the account (stand aside, review first). The natural gas FVG setup shows STAND ASIDE for the daily
  stop. These are the journal's real numbers.

**After step 5, 18 Nov (owner): other markets' setups on every page** (a282824f, e229af54). Reviewing gold, a setup on
crude still shows: in Live, in both views, one line per ready / open / forming setup on another market at the top of
the deck and of the side panel, linked to that market's Trading view (`/api/coach/others`, asked every 20 s). Each
viewer now computes its answer in the background once a minute, so a request gets the last answer at once.

**Step 6, the shadow week, started 18 Nov 2026 ~15:45 IST; report due 25 Nov** (957e7ec9 + the start rows).
- **Record:** each viewer of a market with a live strategy writes `storage/bot-sentinel/coach/shadow/<market>/<date>.jsonl`:
  a `start` row when it starts, then a row only when a setup appears, changes stage or verdict, or goes away (verdict,
  reason, levels, size, rules version). Append-only. It runs whether or not a page is open.
- **Report:** `python -m bots.tradegenome_sentinel.coach.shadow report --days 7` on the T40, from each market's first
  `start` row:
  - a Telegram ready / setup message (EMA5, EMA buy, EMA200 trendline, FVG after CHoCH) with no coach card within
    10 min, and a coach READY with no Telegram message: each one a mismatch, to explain before C2;
  - the READY / STAND ASIDE counts and the stand-aside reasons;
  - each journal trade against the card at its entry: the verdict, or "no setup on the card (off-plan)".
- **Before the record began:** a dry run of the report over 11–18 Nov found every gold trade in the journal
  (#267–#277) off-plan, i.e. with no live-strategy setup on the card. That is what the record will measure from now
  on, against the card as it really was.
