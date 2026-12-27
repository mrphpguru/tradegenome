# 98 · Auto trade: the control panel, every case, and security

**Status:** control panel BUILT 26 Nov 2026 (owner: "No need mockup. Build. One is default rule, but every strategy has
their own rule"): Laravel page `/admin/auto-trade`, see §11. **Execution is built too (doc 99) and One-click sends real orders on CoinDCX since 30 Nov 2026.** The picture for all markets, built or only agreed: **doc 114**.

**NSE and MCX (owner, 27 Dec 2026: "We have settings page for auto trade That must be used to controle everything's"):** this
page is the only control for them too. Limits & changes: the broker, then NSE and MCX **each with its own** switch, loss per trade / day /
all open, open trades, lots, safety stop (owner, 27 Dec: "Nsc and mcx seperatly") (`RuleCatalog::indiaRows`, 0 = not set = no real order, and each section names what is still missing). Strategies › Your builder
rules: Off / One-click per rule version (`BuilderRuleCatalog`), open after `live_gate.min_paper_trades`. Same password, same
wait for riskier changes, same history, same Stop. Sentinel reads it through `broker/rules.owned()`; page not readable = off.

**Owner, 26 Nov 2026:** "Yes I agree to go. Now first we have control panel where we can define in details if and buts
if auto and one click. We can leave any trade in auto mode after that sentinel take care trade. And think in details all
possibility and loop holes and security. Then we will move to execution level design."

**Owner decision recorded here (26 Nov 2026):** two earlier rules are reversed, **only inside this doc's limits**:
- master plan §1 "not an auto-trader": Sentinel may now **open** trades, in One-click and Auto modes;
- doc 61 "no plain orders": an **entry** order is now allowed, built only by the auto-trade path described here.
Every other order rule in `protect/orders.py` stays as it is.

**One owner per concept (SC-1).** This doc does not add a second rules store. The panel **is** doc 79 §6 "My trading
rules", extended with the auto-trade settings. Sizing and brakes are doc 79 §4.5–4.6. Managing an open trade reuses
doc 61 (SL), doc 63 (close / move SL / target), doc 64 (trail, book 50 %). Strategy evidence comes from doc 49 (tracker)
and doc 81 (live / retired).

**Mockups:** [98](mockups/98_auto_trade_panel_mockup.html) auto trade panel (built) · [132](mockups/132_auto_trade_nse_mcx/index.html) NSE and MCX on the same page. Owner's words: [mockup list](mockups/README.md).

---

## 1 · The idea in one picture

```
 signal (engine) ──► ENTRY GATES (§3, all must pass) ──► mode of this strategy × market (§2)
                                                            │
                     Off / Paper ◄──────────────────────────┤
                     Alert only (you trade by hand) ◄───────┤
                     One-click (PIN) ───────────────┐       │
                     Auto with veto (60 s) ─────────┤       │
                     Auto ──────────────────────────┤       │
                                                    ▼
                                           ENTRY + SL placed
                                                    │
 any trade you opened by hand ── "Hand over" ──►  MANAGED BY SENTINEL (§4): SL, target, book, trail, time and news exits
                                                    │
                                    "Take back" (one tap, always allowed) ──► yours again
```

Two separate switches, on purpose:
- **Entry mode**: may Sentinel open a trade, and how?
- **Manage mode**: once a trade is open (by Sentinel or by you), does Sentinel run it?

You can hand over **any** trade, even one you opened by hand, and Sentinel runs it to the end with the plan you chose.

---

## 2 · Entry modes (per strategy × market × wallet)

> **Changed 27 Nov 2026 (owner):** "remove Off, Paper, Alert, it creates confusion" · "All strategy which is live must
> record and alert the way it is doing, no changes" · "this panel only allows to automate" · "One-click and Auto" ·
> "A only for now". So: **alerts and the paper record are not set on this panel**; each live strategy × LIVE market ×
> wallet has one switch **Automate** (off by default; on = riskier, waits; off = at once) and, when on, **how**:
> One-click or Auto (Auto locked until earned, §8). **Auto with veto is dropped.** Only strategies that enter at once
> (registry `entry: market`: EMA5, EMA buy 15M, Trendline F1) can be switched on; FVG (`entry: limit`, resting orders)
> shows "not available yet" until a limit-entry design exists; a market without a max quantity cannot be switched on.
> Stored Paper / Alert / veto values became Off (migration 2026_11_27_100000); History still shows them as "(old)".
> The table below is the original design, kept for the record.
>
> **Rules per cell and size (owner 27 Nov 2026):** "it must have its own rule, if not set then it takes the default";
> "strategy rule not limited to size, it can overwrite any rule of the default one"; "in gold EMA5 I take 0.25 XAU in
> the INR wallet but 0.10 in USDT"; "in some instruments I take a fixed qty, in some according to the SL".
> Three levels, each overriding any rule it sets: **Default → strategy → cell** (strategy × market × wallet, page
> "Rules & size"). Size lives on the cell: **Risk-based** (quantity from the SL; the default when not set), **Fixed,
> reduced when the SL is far** (min of the fixed quantity and risk ÷ SL), **Fixed** (skipped, never resized, when its
> risk is over your max risk per trade or the open-risk / margin limits; owner: "yes"). Risk = % of the wallet or a
> fixed amount in the wallet's currency, never above your max risk %. **Max quantity per trade, per market × wallet
> (code ceiling = default limit):** INR gold 0.25 · silver 1 · crude 2 · natural gas 50; USDT gold 0.05 · silver 1 · crude 0.5
> · natural gas 15 (owner, 27 Nov).
>
> **Editing in place (owner 27 Nov: "I do not want to leave that page… UI/UX must be easy and understandable"):** on the
> Strategies tab, "Strategy rules ▾" and each wallet's "Rules & size ▾" open right there (tap again or ✕ to close).
> A wallet's editor shows three lines first — **Trade** (who places it, size, risk, wallet), **Skips**, **Then** — built
> from the values on screen as they are typed (`AutoTradeCellSummary`); then Size (with risk %, fields that do not
> apply hidden) and the other groups folded, each showing how many are its own; then **N changes if you save**, each
> old → new marked safer (at once) or riskier (from the next change-wait time), before the password.
> Next (planned): size preview on the wallet's real balance and the last signals (needs Sentinel's sizing, one owner),
> the account strip, evidence beside each switch, the DRY decision log, and the 30-day what-if.

| Mode | What happens on a ready signal | Needs |
|---|---|---|
| **Off** | Nothing. | — |
| **Paper** | Recorded on paper only (doc 49). The default for every new cell. | — |
| **Alert** | Telegram card as today (doc 86). You trade by hand. | — |
| **One-click** | One card with the exact order: side, entry, SL, target, qty, risk ₹/R, every gate's result. **Place** asks for your PIN. It expires after 5 min (owner 8 Dec 2026; was 2 min) or once price passes the chasing limit, whichever is first. | PIN set, trade key |
| **Auto with veto** | Card: "Placing in 60 s" with **✖ Don't**. No answer = placed. | ladder level 2 (§8) |
| **Auto** | Placed at once; card says what was done and why. | ladder level 3 (§8) |

Rules about modes:
- A mode belongs to **one strategy × market × wallet**. Example: EMA buy 15M · gold · USDT = One-click, EMA5 · gold · INR = Paper.
- **Master switch** above everything: `OFF / DRY / LIVE`. DRY runs the whole path and logs exactly the order it would
  send, but sends nothing. Every cell spends at least one week in DRY before LIVE (§8).
- **Mode can only be raised on the machine (§6.2).** Lowering is allowed from anywhere, at once.
- **Auto-demotion** (§8.2) can lower a mode on its own. Nothing ever raises a mode on its own.

---

## 3 · Entry gates: the "ifs and buts"

Every signal is run through every gate. **A trade is placed only if all hard gates pass.** Soft gates add a warning to
the card (One-click) or block (Auto: in Auto a soft gate counts as hard, there is nobody to read the warning).

Each gate has three settings: **hard / soft / off**, plus its number. Each cell can override the Default row (doc 79 §6
pattern). **Every signal, placed or not, is logged with every gate's result**, so "why did it not trade?" always has an
answer (§7 screen 5).

### 3.1 · Strategy

| Gate | Rule | Default |
|---|---|---|
| Version | the live engine's version = the version you approved for this mode; any setting drift (doc 49 red warning) blocks | hard |
| Health | the tracker health light for this cell is not red | hard |
| Evidence | the cell's ladder level allows this mode (§8) | hard |
| Conditions | doc 97 §13 conditions the strategy declares (e.g. EMA5 15M EMA200 side): pick which ones are allowed | off |

### 3.2 · Time

| Gate | Rule | Default |
|---|---|---|
| Sessions | allowed sessions / UTC hours per cell (doc 76 session table) | all where backtest ≥ 0 |
| Market open / close | no entry in the first N min after open, nor the last N min before the daily break, close or weekend | 15 min / 30 min |
| News | no entry ± N min around tier-1 news (doc 62) | ± 30 min, hard |
| MCX expiry / roll | no entry on expiry day or the day the contract rolls (when MCX comes) | hard |
| Calendar | no entry on days you mark (holiday, travel, "sit out today") | — |

### 3.3 · Market state

| Gate | Rule | Default |
|---|---|---|
| Fresh data | Feed Guard green; last closed 1M bar ≤ 90 s old; live price ≤ 15 s old | hard |
| Spread | spread ≤ X pts (per market) | gold 1 pt |
| Volatility | ATR(15M) inside a band; a stop wider than N × ATR is refused | soft |
| Bias | against the 15M / 1H bias (doc 72) | soft |
| Spike | the last 1M bar's range > N × ATR(1M) (bad tick or news spike) | hard |

### 3.4 · Price at the moment of placing

| Gate | Rule | Default |
|---|---|---|
| Chasing | price already > 0.3 R past the entry → skip | hard |
| Stop side | the SL is on the loss side of the **current** price by at least the min distance | hard |
| Min R:R | below your minimum (fixed-R strategies: doc 79 §4.4) | hard |
| Slippage | a market entry may fill at most X pts worse than the planned entry (limit price at entry ± X) | gold 2 pts |

### 3.5 · Risk and account (doc 79 §4.5–4.6)

| Gate | Rule | Default |
|---|---|---|
| Size | qty = risk ÷ stop distance, rounded **down** to the lot step | — |
| Risk per trade | 0.5–1 % of the wallet; never more than the hard cap in code (§6.1) | 0.5 % |
| Min order | below CoinDCX's minimum (₹612 for INR, 7 Nov) → skip, never raise the risk | hard |
| Total open risk | all open trades ≤ 2 % (counted at their current SL) | hard |
| One idea one risk | the same setup on correlated markets (gold + silver) counts once | hard |
| Max open auto trades | per market and overall | 1 / 3 |
| Max trades a day | per cell and overall | 3 / 6 |
| Daily loss stop | −N R today (all trades, hand and auto) → no new auto entries until tomorrow 06:00 IST | −3 R |
| Losses in a row | 2 → 15-min cool-off; 3 → half risk for the next 2 | hard |
| Weekly drawdown | −6 R → half risk until the week ends | hard |
| Margin | free margin after the trade ≥ X %; liquidation price must be **beyond** the SL by ≥ 1 R | hard |
| Leverage | ≤ the leverage cap | 5× |

### 3.6 · Conflicts (the dangerous ones)

| Gate | Rule | Why |
|---|---|---|
| **Book busy** | no auto entry into a wallet that already holds a position on that pair, in either direction | inside one wallet CoinDCX **nets** orders (doc 65): an opposite entry would close or reverse your trade, a same-side one would add to it under someone else's SL |
| **Open orders** | no auto entry while any open order exists on that pair + wallet | a left-over order could fill on top |
| **One owner per book** | at most one strategy may hold an entry in flight on a book; the second signal waits or is skipped | two signals in the same second |
| **Your hand** | if you placed or changed anything on that pair + wallet in the last N min, no auto entry | you are trading it yourself |
| **Same setup** | a setup already placed (or refused) is never placed again, even after a restart | duplicate signals |

---

## 4 · Hand over a trade: Sentinel runs it

### 4.1 · Which trades

Any open position on a book: opened by Sentinel (it is handed over from the start, if the cell says so) or by you by
hand (tap **🤖 Hand over** under `/trades`, or on the panel). One **plan** is chosen at hand-over:

| Part | Choices (existing building blocks) |
|---|---|
| SL | keep yours · rule SL · structure SL · fixed pts. **A hand-over without an SL on the loss side is refused**; Sentinel proposes one first. |
| Target | none · rule target · R multiple · fixed price |
| Book | none · book 50 % at target (doc 64) |
| Trail | none · A rule · B R-steps · C 15M candle · D 1 R behind best (doc 64) |
| Time stop | exit if not +N R after T min · exit at a set time |
| Session end | hold · exit before the daily break / weekend (CoinDCX gold trades on weekends) |
| News | hold · SL to entry before tier-1 · exit before tier-1 |
| Give-back | if the trade reached +N R and falls back to +M R, exit |

The plan is saved as a version; the trade card shows "managed by Sentinel · plan v3".

### 4.2 · What Sentinel may do while it runs a trade

Only take-off-risk actions, the ones already built: move the SL **tighter only**, set/move the target, book half,
full exit. It **never** adds, averages, reverses or loosens the SL.

### 4.3 · When you touch a managed trade by hand

The exchange is the truth; Sentinel reads it every 15 s.

| You do | Sentinel does |
|---|---|
| Move the SL tighter in the app | accepts it as the new SL, keeps managing |
| Move the SL looser, or remove it | **stops managing**, tells you "you took it back"; never fights you |
| Add to the position | stops managing (the size no longer matches the plan); tells you |
| Reduce or close | follows: smaller size, or the trade is finished |
| Tap **Take back** | stops at once; the SL stays where it is on the exchange |

**Take back is always one tap, no PIN** (it lowers automation). Hand over needs the PIN (it gives Sentinel power).

---

## 5 · Every case we could think of, and what happens

Grouped by where it goes wrong. "→" is the designed behaviour. Doc 99 must show a test for each line.

### 5.1 · Orders and the exchange

| Case | What happens |
|---|---|
| Entry sent, no answer (timeout) | → never send again blindly; read open orders and positions by our own order id; act on what is there |
| Entry partly filled | → SL for the filled qty at once; cancel the rest; size the target / book on the real qty |
| Entry fills, SL refused | → full exit at once (positions/exit); loud alert; cell goes to Off |
| Price ran through the SL before the SL was placed | → full exit at market; logged as "stop missed" |
| Exit refused / exchange down | → retry with back-off; alert every minute with "close it in the app now"; master switch to OFF for new entries |
| Limit entry not filled in N sec | → cancel; read back that the cancel worked; if it filled meanwhile, treat as filled (SL at once) |
| Cancel fails, order fills later (orphan) | → the reconciler finds a position nobody planned: puts the rule SL on it, or exits; alerts |
| Our retry creates a second order | → impossible by design: one client order id per setup; the exchange refuses a repeat (doc 99 must confirm CoinDCX supports this; if not, read-before-send under a lock) |
| Rounded qty = 0 or below the minimum | → skip, logged; risk is never raised |
| Liquidation price inside the SL | → refused (gate 3.5 margin) |
| Rate limit / exchange maintenance | → no new entries; managed trades keep their exchange SL |
| Exchange-side SL fills (stop hit) | → reconciler sees the position gone; trade closed in the journal; brakes updated |
| Funding fee, fees, INR ↔ USDT | → counted in the trade's real R (account ledger, ACC-1) |
| CoinDCX changes the API | → read-back checks fail → fail closed (no entries), alert |

### 5.2 · Data and signals

| Case | What happens |
|---|---|
| Feed stale or gap | → gate 3.3 blocks; Feed Guard alerts as today |
| A past minute is revised (doc 96 rewind) and the signal disappears | → a signal is only acted on from **settled** bars; if it disappears after placing, the trade stays (its SL is its protection); logged |
| Bad tick / spike | → gate 3.3 spike; the SL is stop market on the exchange's mark/last price (doc 99 to choose which) |
| Engine restarts and re-emits old signals | → same-setup gate; signals older than 2 min are never placed |
| Engine settings differ from the approved version | → gate 3.1 blocks the whole cell |
| Wrong contract (MCX roll) | → expiry/roll gate; contract named in every card |
| Clock drift (signatures and "2 min old") | → time checked against the exchange's clock at start and hourly; > 2 s off → no entries |

### 5.3 · Machines and processes

| Case | What happens |
|---|---|
| Crash between "send" and "record" | → **intent first**: the order is written to the intent log before it is sent; at restart the reconciler settles every open intent against the exchange before anything new |
| Two machines both live (T40 and the home cold standby) | → **single-runner lease**: only the machine holding the lease may send orders; the standby can never trade unless the owner moves the lease on the machine |
| Power cut / internet down | → open trades keep their exchange SL; no new entries until the restart checks pass; Telegram on restart lists what happened |
| The auto job hangs | → heartbeat; no beat for 60 s → supervisor restart, and the entry path stays closed until a clean reconcile |
| Deploy during a trade | → deploy waits for no entry in flight; managed trades survive a restart (the plan is on disk, the SL on the exchange) |
| Config file missing or broken | → **fail closed**: everything reads as OFF |
| Disk full | → cannot write the intent log → no entries |
| Redis / DB down | → no entries; managing continues from the exchange + local state |

### 5.4 · You, the trader

| Case | What happens |
|---|---|
| You trade the same pair by hand while auto is on | → gate 3.6 "your hand" + "book busy" |
| You raise risk after losses (tilt) | → raising any risk setting takes effect next day 06:00 IST, not now (§6.2) |
| Fat-finger setting (10 % risk) | → hard caps in code (§6.1); the panel cannot save outside them |
| You forget auto is on before travel | → daily 08:00 IST line: "Auto is ON for 2 cells"; "away mode" switches all to Alert |
| You disagree with an Auto trade | → Take back, or ✖ Close (doc 63) |
| You want to stop everything now | → `/stop` (no new entries) or `/flatten` (close every Sentinel-managed trade, PIN) |

### 5.5 · Strategy and money

| Case | What happens |
|---|---|
| The strategy stops working | → auto-demotion (§8.2) |
| Gold and silver signal together | → one idea one risk |
| Many small losses in a row | → brakes 3.5 |
| A big gap over a weekend or news | → session-end / news plan options; SL is stop **market** so it fills, possibly worse |
| Backtest flattered the rule | → ladder needs paper + DRY + level-1 real trades before Auto |

### 5.6 · Rules and law

- **CoinDCX first.** Indian MCX auto-orders through a broker API come under SEBI's retail algo rules (broker-approved
  algos, order-rate limits, static IP, algo id per order). **No MCX auto until that is checked** with Kotak and
  recorded here. One-click with your PIN on MCX may be treated differently; also to check.
- Crypto profits are taxed and TDS applies; the account ledger already records it. Nothing new here.

---

## 6 · Security

### 6.1 · Your limits, and the safety ceiling (owner 26 Nov: "I need place to manage all")

**Every limit is a setting on the panel** (Limits & changes): risk per trade, total open risk, leverage, max open
Sentinel trades, max quantity per market, deepest daily loss stop. Defaults: 1 % · 2 % · 5× · 3 · gold 0.01 · −5 R.

Behind them sits a **safety ceiling in code**, shown read-only beside each limit: risk 2 % · total 5 % · leverage 20× ·
6 trades · gold 0.05 · −10 R. It is not a setting; it only stops a typing mistake or a bug (e.g. 10 instead of 1.0).
The panel cannot save a limit above its ceiling. Changing a ceiling is a code change with a test and the owner's yes.

### 6.2 · Who can do what, from where

**The panel is the one place to manage everything** (owner 26 Nov). Telegram only approves or lowers (doc 61's model).

| Action | Phone (Telegram) | Panel (Laravel, password) | Machine (shell) |
|---|---|---|---|
| See everything | ✅ | ✅ | ✅ |
| Lower a mode, `/stop`, away mode, Take back, cancel a waiting change | ✅ no PIN | ✅ | ✅ |
| `/flatten`, ✖ Close, Hand over, One-click Place | ✅ PIN | ✅ PIN | ✅ |
| **Raise** a mode or risk, loosen or switch off a check, master to LIVE | ❌ | ✅ password again + PIN, then the change wait | ✅ |
| Unlock after 3 wrong PINs, set the PIN, change a safety ceiling | ❌ | ❌ | ✅ |

**The change wait** (owner 26 Nov: "need place to manage"): a setting on the panel, choices *At once · After 1 hour ·
Next day 06:00 IST* (default next day). A **safer** change (lower risk, fewer trades, a mode down, a stricter check) always
works at once. A **riskier** change waits; while it waits it shows on the Overview with Cancel, and Telegram sends one
line with **Undo**. Shortening the wait is itself a riskier change, so it waits too. **Master OFF ↔ DRY works at once
(owner 30 Nov: "today we must get option to dry run"): DRY sends nothing, so it is neutral; only a move to LIVE waits
(LIVE → DRY / OFF is safer, at once).** This gives you time to undo a change
made in a bad moment, or by someone with your laptop.

### 6.3 · Keys

- A **new, separate CoinDCX key only for entries** (`COINDCX_AUTO_KEY`), trade permission, **no withdrawal**, bound to
  **Superseded 27 Nov 2026 (owner: "CoinDCX does not support a separate key"):** one trade key for entries and protection; see doc 99 §6.
  the T40's IP. The SL/close key stays separate, so the auto key can be revoked alone without losing protection.
- Keys only in the gitignored `.env` (mode 600) on the T40; never in git, logs, Telegram, the panel or a backup copy.
- Only the auto job's process reads the auto key. `orders.py` style: an allow-list of endpoints; every body built in code.

### 6.4 · The panel and Telegram

- The panel is a **Laravel page behind the password login** (owner 26 Nov), served **only on the T40, over
  Tailscale**; never on the public server. CSRF, session timeout 15 min, every save asks the password again and the
  PIN, login failures limited and told on Telegram. Laravel owns the settings (doc 79 §6, versioned); Sentinel reads
  them and does the work (ONE_PRODUCT D-1). If Sentinel cannot read valid settings, everything is OFF.
- Telegram: commands and buttons accepted only from the owner's chat id; every button carries a one-time nonce that
  expires (One-click 5 min (8 Dec; was 2), others 10 min); a PIN message is deleted at once (doc 63); 3 wrong PINs lock everything
  until unlocked on the machine.
- **Lost phone:** the worst a thief can do is lower modes, close trades, or approve a One-click that Sentinel itself
  proposed, and only with your PIN. They cannot raise anything.

### 6.5 · Audit

Every signal, gate result, intent, order, read-back, setting change (old → new, who, where) is written to an
append-only log, each line carrying the previous line's hash, so a gap or edit is visible. Copied nightly with the bot
data. A daily check compares the log with the exchange's own order history; any order the log does not know is an alarm.

### 6.6 · Code

- The order path is its own small module with its own tests; any change to it needs a test showing the cases of §5.
- Dependencies pinned; updated on the normal Python rule, never mid-session.
- No AI or LLM in the order path; every number comes from engine code and the gates.

---

## 7 · The panel (screens; mockup `mockups/98_auto_trade_panel_mockup.html`, DS-1, checked at 400 and 1366 px)

1. **Overview**: master switch (OFF / DRY / LIVE, shown, changed only on the machine), today's R and brakes, open
   Sentinel-managed trades with their plan, `Stop new entries` and `Flatten` buttons.
2. **Grid**: strategy × market × wallet; each cell shows mode, ladder level, health, today's signals placed/skipped.
3. **Cell rules**: the gates of §3 for that cell (override or use Default), its default manage plan (§4.1).
4. **Hand over**: open positions; Hand over / Take back; the plan and every action Sentinel took.
5. **Signal log**: every signal with each gate ✅/❌ and what happened ("skipped: chasing 0.42 R").
6. **Limits & changes**: your limits with the safety ceiling beside each (§6.1); the change wait and waiting changes (§6.2).
7. **History**: every setting version, who changed it, from where, when it took effect.

Telegram: `/auto` (status), `/stop`, `/flatten`, `/away`, and the cards of §2 and §4. One message per event, edited in
place (doc 86), short (Telegram = conversation rule).

```
┌ Auto trade ───────────────────────── DRY ● ┐
│ Today −0.6 R · brakes: none · open risk 0.5 % │
│ [Stop new entries]   [Flatten all (PIN)]      │
├───────────────────────────────────────────────┤
│ EMA buy 15M · gold · USDT   One-click  L1 🟢  │
│   2 signals · 1 placed · 1 skipped (news)     │
│ EMA5 · gold · INR           Paper      L0 🟡  │
│ Trend200 F1 · gold · USDT   Alert      L0 🟢  │
├───────────────────────────────────────────────┤
│ 🤖 SHORT GOLD 0.004 @ 4079 · plan v3 · B trail │
│    SL 4071 (+1 R locked) · [Take back]        │
└───────────────────────────────────────────────┘
```

---

## 8 · The ladder: earning each mode

### 8.1 · Promotion (owner confirms on the machine, never automatic)

| Level | Mode allowed | Needs |
|---|---|---|
| L0 | Off / Paper / Alert | live in the library (doc 81) |
| L1 | One-click | one week DRY on this cell with every intended order matching the paper trade |
| L2 | Auto with veto | ≥ 30 One-click trades; real R within the paper's range; no execution fault |
| L3 | Auto | the strategy **passed its holdout** (doc 81) **and** L2 agrees with paper over ≥ 30 trades |

Today no strategy has passed its holdout, so **no cell can reach L3** yet. The first real use is L1, at minimum size,
as an execution test, not a profit test.

### 8.2 · Demotion (automatic, only downwards)

| Trigger | Action |
|---|---|
| Health light red, or engine version drift | cell → Alert |
| Real drawdown deeper than the backtest's worst by 50 % | cell → One-click |
| Any execution fault (SL refused, orphan, mismatch with the exchange) | cell → Off, master → DRY until you look |
| Daily loss stop hit | no new entries today (modes kept) |
| Audit mismatch with the exchange's history | master → OFF |

---

## 9 · Owner decisions (answered 26 Nov 2026)

1. **First cell:** EMA buy 15M · gold · USDT at One-click. ✅
2. **Default numbers** of §3: yes, **all changeable** on the panel. ✅
3. **Hard caps:** "need place to manage all" → every limit is a panel setting; only a wide safety ceiling stays in
   code against typos and bugs (§6.1).
4. **Cool-off:** "need place to manage" → the change wait is a panel setting, default next day 06:00 IST (§6.2).
5. **Trades Sentinel opened are run by it without a PIN** (the cell's plan applies). ✅
6. **Panel home:** Laravel, password protected. ✅

Still open: max quantity per market for silver, crude and natgas (gold 0.01 proposed); approval of the mockup.

## 10 · Next: doc 99, the execution-level design

To be settled there, each checked against CoinDCX's docs and a small live test (with the owner's yes):
- can an entry carry its SL in the same request (the order's own stop loss), or entry then `create_tpsl` within seconds;
- client order id / idempotency support; how to read an order back by it;
- market vs limit entry, limit expiry and cancel read-back;
- SL trigger price source (mark or last);
- the intent log format, the reconciler loop, the single-runner lease;
- the `auto` job's place in the supervisor (R16: its own process) and its tests for every line of §5.

## 11 · Built (26 Nov 2026)

| Part | Where |
|---|---|
| Every setting: default, unit, ceiling, which way is riskier | `app/Domain/AutoTrade/Support/RuleCatalog.php` (one place) |
| Strategies and markets | read from Sentinel's `strategies/registry.json` (`SentinelStrategyCatalog`, config `sentinel.registry_path`); retired ones left out |
| Settings in force | table `auto_trade_settings`: scope `account` · `default` · `strategy:<id>` (only the rules a strategy has as its own; no row = Default) · `mode` (`<strategy>\|<market>\|<wallet>`) |
| Change log | table `auto_trade_changes`: old → new, safer / riskier / neutral, applied / pending / cancelled / replaced / refused, hash-chained |
| The only writer | `AutoTradeChangeService`: safer + neutral at once, riskier waits for the change wait in force; a newer change replaces a waiting one; `auto-trade:apply-due` every minute applies it (re-checked; refused if no longer allowed) |
| Page | `/admin/auto-trade` (sidebar "Auto trade"): Overview (waiting changes + Cancel, modes in force, always-on checks) · Strategies (mode per market × wallet; Auto + veto and Auto locked) · a strategy's rules (each rule ticked "Default" or its own) · Default rules · Limits & changes · History |
| Sentinel reads | `GET internal/sentinel/auto-trade/settings` (X-Sentinel-Key): plain values, locked modes, qty ceilings, version, hash |
| Tests | `tests/Feature/Domain/AutoTrade/AutoTradeControlPanelTest.php` (13) |

Decisions taken while building:
- **Every save asks the account password again** (5 wrong a minute → wait). The PIN stays Sentinel's (Telegram); the
  panel does not hold a second PIN.
- A strategy's risk per trade can never be above your limit (Limits). Lowering the limit below a strategy's own risk is
  allowed (safer); Sentinel must use the smaller of the two.
- Max quantity is a setting only for gold (ceiling 0.05). Silver, crude and natgas have no ceiling yet, so Sentinel
  cannot trade them until the owner gives one.
- Sessions, news, chasing, R:R etc. are per strategy (Default or own); spread and slippage are in R so one number fits
  every market.

**Telegram line + Undo for a waiting riskier change (built 27 Nov 2026, owner: "Start 2"):**

| Part | Where |
|---|---|
| The words for a setting and a change, one owner for the panel and Telegram | `app/Domain/AutoTrade/Support/AutoTradeChangeText.php` |
| Riskier changes that waited (last 7 days), one batch per save (scope + request instant) | `GET internal/sentinel/auto-trade/changes` (`AutoTradeChangeService::waited`) |
| Undo: cancels only changes still waiting; the note says "cancelled from telegram" | `POST internal/sentinel/auto-trade/changes/cancel` `{ids}` |
| The trade bot's line: one message per waiting save, ↩ Undo, edited in place when it takes effect / is undone (here or on the panel) / replaced / refused; a save already settled when first seen is not sent; owner chat only; checked every 30 s | `bots/tradegenome_sentinel/decisions/auto_changes.py` (job `decisions`), state `storage/bot-sentinel/decisions/auto_trade_changes.json` |
| Tests | Laravel 2 more (15 in `AutoTradeControlPanelTest`); Sentinel `tests/test_sentinel_auto_changes.py` (7) |

Sample, as sent:
```
⏳ Auto trade: a riskier change waits until 28 Nov 06:00 IST
• Default · Risk per trade: 0.5 % of wallet → 0.75 % of wallet
↩ Undo keeps what is in force now.
[↩ Undo]
```

Built since (27 to 30 Nov): Sentinel reads the settings and fails closed (doc 99). Not built: the ladder levels, automatic
step-down, managed trades and the signal log on the page.
