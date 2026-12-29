# 114 · Sentinel handles every live trade: NSE, MCX and crypto

**Status:** RULE, agreed by the owner 27 Dec 2026. **The rule covers three markets; today only crypto can place an
order.** Every table below keeps **built** and **agreed, not built** apart. Read §4 before you say something works.

**Owner, 27 Dec 2026:** "So agree Sentinel will handle all the trade, Telegram and order execution and order management,
risk management on live market, of NSE, MCX and crypto. Prepare a complete doc … so that every agent know and follow it."

This page says **who does what, on which market, and what is missing**. The details stay with their owners: doc 98
(panel and checks), 99 (execution), 101 (stages and record), 109 (take it late), 61 / 63 / 64 (SL, close, trail),
60 / 86 (Telegram), 104 (NSE options). If this page and one of them disagree, fix it in the same commit.
The owner's short version for the phone: https://claude.ai/artifact/5BJJ5s3NY8oWsbVAZybKb6 (update it when §4 changes).

---

**Before this page:** [116](116_BUILDER_AND_SENTINEL.md), the builder is the workshop and Sentinel takes over at Start paper.

## 1 · The rule

1. **Sentinel is the only thing that touches the live market.** Signals, Telegram, sending an order, managing it and
   limiting the risk all run in Sentinel (`bots/tradegenome_sentinel/`).
2. **Laravel never sends an order.** It owns the strategy list, the settings page, the password, the journal and the reports.
3. **One path for every market and every strategy.** Hand-coded or from the builder, crypto, NSE or MCX: same signal
   record, same checks, same Telegram card, same PIN, same journal. A new market adds a **broker adapter**, never a second path.
4. **As tested.** Sentinel trades a strategy with its own entry, exit and filters. It may only add safety checks (doc 101 §1).
5. **The owner decides every step up.** Paper, One-click and Auto are opened per strategy × market × wallet. Steps down may be automatic.
6. **Every live trade has its stop.** On crypto the stop rests at the exchange. On NSE / MCX this is an open design point (§6).
7. **When Sentinel is not sure, it does not enter.** Missing settings, old data or an unclear order = no new entry.

## 2 · Who does what

| Part | Owner | Where |
|---|---|---|
| Strategy rules, versions, stage | Laravel (record) | `strategy_versions`, `strategy:stages`, `config/strategy_stages.json` |
| Settings: mode, size, limits | Laravel page, read by Sentinel | `/admin/auto-trade`, `app/Domain/AutoTrade/`, doc 98 |
| Signal on candle close, paper record | Sentinel `alerts` | `alerts/`, builder rules `alerts/irpaper.py` |
| Telegram cards, Took it / Left, PIN keypad | Sentinel `alerts`, `decisions` | docs 60, 86 |
| Checks, size, sending an entry | Sentinel `auto`, the only sender of entries | `auto/`, docs 98, 99 |
| Placing SL, closing, moving SL | Sentinel `protect` | `protect/`, docs 61, 63 |
| Trailing, booking 50 % | Sentinel `trail` | `trail/`, doc 64 |
| Account, positions, lots, wallets | Sentinel `account` | `account/`, docs 36, 38, 65 |
| Sizing and loss brakes maths | Sentinel `coach` calculators; auto trade keeps its **own settings** (owner, 27 Nov) | `coach/size.py`, doc 79 |
| News, data health | Sentinel `news`, Feed Guard | doc 62, `docs/api-work/17` |
| Margin, charges, option price | one library each | `options/margin.py`, `options/charges.py`, `options/pricing.py` |
| Journal and account ledger | Laravel | `opened_by`, `sentinel_setup`, ACC-1 |

## 3 · One live trade, start to end (built, crypto)

| # | Step | What Sentinel does |
|---|---|---|
| 1 | Signal | A candle closes, the rule is ready. One setup key = one chance; it is written once and never twice. |
| 2 | Telegram | One card per setup. Earlier steps edit it silently; the ready step rings. |
| 3 | Checks | Every check is run and logged, passed or not (§5). |
| 4 | Size | Quantity from the owner's risk or fixed size, never above the market's maximum. Too small = skipped, never raised. |
| 5 | Approval | One-click: ▶ Place, then the 6-digit PIN, within 5 minutes (30 for a waiting limit order). For 5 minutes after a right PIN, another card needs only ▶ Place and ✅ Confirm. Auto: none, but Auto is locked for all. |
| 6 | Second look | Price, position and open orders are read again at the PIN. |
| 7 | Order | The intent is saved to disk **before** sending. A timeout is never re-sent; the position is read instead. |
| 8 | Stop | SL placed at the exchange for the filled quantity and read back. Refused = the position is closed at once. |
| 9 | Manage | Target, trailing, time exit as the strategy was tested. Checked every 15 s. |
| 10 | Close | SL, target, time, or ✖ Close with the PIN. |
| 11 | Record | Journal trade with strategy, wallet and `opened_by` (empty = by hand, `one_click`, `auto`), beside the paper trade of the same setup. |

**Missed it?** ↻ Take it late (or reply "take") offers it once more while the strategy's own trade is open (doc 109).

> **DRY does not block ▶ Place.** With the master switch on DRY, Sentinel sends nothing **by itself**, but ▶ Place plus the
> PIN **sends a real order** (owner, 30 Nov: the PIN is the approval; `auto/execute.py`). Only **OFF** or **/stop** blocks new
> orders. Say this plainly wherever "DRY" is shown or explained.

## 4 · What works today and what is missing

✅ built and in use · 🟡 partly · ❌ agreed, not built

| Part | Crypto (CoinDCX) | NSE | MCX |
|---|---|---|---|
| Live prices | ✅ | ✅ | ✅ |
| Backtest, hand-coded and builder | ✅ | ✅ | ✅ |
| Paper, hand-coded strategies | ✅ | ✅ RSI 52/32 | ❌ none |
| Paper, builder rules | 🟡 built, **not proven**: no closed builder paper trade yet | 🟡 same | 🟡 same |
| Telegram cards, Took it / Left | ✅ | ✅ signal cards | 🟡 builder cards only |
| Safety checks and size | ✅ | 🟡 built 27 Dec, only the day limit is set (doc 115 §0) | 🟡 same |
| Dry run of builder rules | ❌ | 🟡 runs; the first one (28 Dec) gave up, signal 2 min late (doc 115 §0) | 🟡 same |
| One-click with PIN | ✅ hand-coded only; ❌ builder rules | 🟡 built 27 Dec, switched off, never used | 🟡 same |
| Sending an order | ✅ | 🟡 built for Kotak and Fyers, switched off; one test order passed at each (28 and 29 Dec) | 🟡 same; Kotak counts units (crude 100), settled 27 Dec |
| SL, close, trailing from Telegram | ✅ | ❌ | ❌ |
| Positions and fills | ✅ every minute | 🟡 read through the Kotak sidecar for the journal | 🟡 same |
| Several legs as one trade | not needed | 🟡 paper, test, dry run; One-click built, off | 🟡 same |
| Auto without approval | ❌ locked for all | ❌ | ❌ |

**Read on the T40, 27 Dec 2026, 14:47 IST (changes daily; read it again before you use it):**
- Master switch **DRY** since 30 Nov. 8 cells on One-click, none on Auto, all on the INR wallet, at most 2 open trades.
- 24 One-click trades, 30 Nov to 22 Dec:

| Strategy | On One-click for | One-click trades so far |
|---|---|---|
| EMA5 snap-back | gold, silver, crude | gold 8, silver 6, crude 2 |
| FVG after CHoCH | natural gas, crude | crude 3, natural gas 2 |
| EMA buy 15M | gold | 2 |
| Asia box breakout | gold | 1 |
| EMA200 trendline | gold | 0 |

- On paper only: RSI 52/32 v0.1 and v0.2 (NIFTY options), News bracket (gold, silver), Asia sweep FVG (gold).
- Builder rules on paper: **none**. Five were started and all are paused; no closed trade.

**Why some cannot be automated yet**

| Strategy | Missing piece |
|---|---|
| Asia sweep FVG | limit entry with a move to breakeven and a time exit together |
| News bracket | two resting stop orders, one cancels the other |
| RSI 52/32 | its own paper runner does not feed the leg trader (doc 115 §8) |
| Any builder rule on crypto | `protect.core.setups` and `auto/run.engines` do not read `ir:` rules (NSE / MCX rules go through doc 115) |

## 5 · Risk management

**Built (crypto), set on `/admin/auto-trade`.** Default → strategy → cell, the most specific wins. Each save needs the
password; a riskier change waits until 06:00 IST, a safer one works at once.

| Check | Rule |
|---|---|
| Risk per trade | default 0.5 % of the wallet; account maximum 1 % (code ceiling 2 %) |
| Total open risk | 2 % (ceiling 5 %) |
| Open trades / trades a day | set by the owner (ceilings 6 / 20) |
| Leverage | 5× (ceiling 20×); liquidation at least 1 R beyond the SL |
| Largest quantity, INR wallet | gold 0.25 · silver 1 · crude 2 · natural gas 50 |
| Largest quantity, USDT wallet | gold 0.05 · silver 1 · crude 0.5 · natural gas 15 |
| Daily loss | strategy −3 R, all trades −5 R: no new entry until 06:00 IST |
| Losing streak | 15-minute pause after 2 losses, half risk after 3; half risk after −6 R in a week |
| Data | last candle at most 90 s old, price at most 15 s, no price spike, spread within limit |
| Signal | at most 120 s old, inside the tested window, same version, health not red |
| Your own trades | no entry on a pair you hold, have an order on, or traded by hand in the last 15 minutes |
| Same idea | gold and silver together count as one risk |

With "as tested" on, the general filters (session, news, bias, stop width, open / close minutes, reward to risk) step
aside so the strategy trades as in its test. The safety checks above stay.

**Agreed, not built, for NSE and MCX** (the numbers are the owner's to set):

| Need | Why it differs |
|---|---|
| Risk in ₹ per trade, per day and for all legs | option rules are judged in ₹ after charges, not in R |
| Margin before entry | `options/margin.py` gives an estimate; the broker's own figure is switched off (owner, 26 Dec: "Not now, use our estimate") |
| Lots and freeze quantity per order | lots change per contract; large orders must be split |
| Bought leg first, sold leg second; the reverse on exit | margin, and never an uncovered sold leg |
| One leg filled, the other not | repair or close within a time limit |
| Expiry day, MCX delivery period, contract roll | crypto futures have none |
| One total limit across crypto, NSE and MCX | the accounts are separate, the owner's money is one |

## 6 · Orders on NSE and MCX: what the brokers require

Read 27 Dec 2026. Check again before building; the rules are new.

| Fact | Source |
|---|---|
| Kotak and Fyers accept API orders only from a registered fixed internet address, since 1 Apr 2026. Kotak allows two and one change a week | [Kotak](https://www.kotakneo.com/platform/kotak-neo-trade-api/static-ip-details/), [Fyers](https://support.fyers.in/portal/en/kb/articles/what-are-the-new-sebi-rules-for-retail-algo-trading-from-april-01-2026) |
| Market orders are not permitted for algos; Kotak turns them into a protected limit order | [NSE FAQ](https://nsearchives.nseindia.com/web/sites/default/files/inline-files/FAQ_Retail_Algo_03112025_NSE.pdf), [Kotak](https://www.kotakneo.com/support/are-market-orders-allowed-trade-api/) |
| Up to 10 orders a second without registering the algo | NSE FAQ above |

- The T40 has no confirmed fixed address. Its CoinDCX keys are bound to its IPv4 (memory `coindcx-ipv4-only`), so moving it affects crypto too.
- **Broker order (owner, 27 Dec 2026): Kotak first, then Fyers, Dhan later.**
- Still to ask Kotak: doc 104 §6.
- **The stop at the exchange** for a trade with several legs: one resting stop per sold option leg (doc 115 §3). How far away is the owner's number.

## 7 · From paper to One-click to Auto

Doc 101 is the rule. 30 paper trades open the question, they do not answer it: a rule with **no edge** ends 30 trades in
profit about half the time (checked on the NIFTY straddle's 75 trades).

| Step | In force today | Proposed 27 Dec, **waits for the owner** |
|---|---|---|
| Paper → One-click | 30 paper trades, paper close to backtest, grade A or B, and his yes (`config/strategy_stages.json › live_gate`). **The page only shows this text; the code does not check it** | also 20 new trading days, passed exam, worst fall at most 1.5 times the backtest, no signal without a result |
| Dry run | at least 1 week (doc 101 §9) | the last 5 paper days |
| One-click → Auto | passed holdout, at least 20 One-click trades, no incident in the last 20, his yes on the machine | the same, starting with 1 lot |
| Down | by the owner | automatic (planned in doc 101 §10) |

Any rule change is a new version and starts from paper again. Plan with all stages:
https://claude.ai/artifact/617CVdxXDQa47adgvAHdq6

## 8 · When something goes wrong

| Case | What happens (crypto, built) |
|---|---|
| Stop everything | Telegram `/stop`, the panel button, or the T40 command. Starting again is possible **only on the T40** |
| What /stop does not do | It does not close open trades, and Sentinel stops doing its timed exits (the card says so). Use ✖ Close |
| Restart or crash in the middle of an order | The saved intent is settled against the exchange before anything new |
| SL missing on a Sentinel trade | Put back; if that fails, the trade is closed and the owner is told |
| Two machines | Only the one holding the lease may send |
| T40 or internet down | The exchange still holds the SL; no new entries; **trailing and timed exits wait** |
| Phone stolen | It can stop trading, but not enter or close without the PIN (except inside the 5 minutes after your own right PIN); 3 wrong PINs lock it |
| Settings unreadable | Treated as OFF |

NSE and MCX: each row has its answer and test in doc 115 §4.

## 9 · Build order

Owner's go for NSE and MCX: 27 Dec 2026, "Let's do the to do and finish one by one". Steps 3, 5 and 6 are built (doc 115); each still has to
prove itself on a market day, and step 5 has never met the real order door.

1. Prove builder paper: one rule runs to closed trades and matches its test on the same days.
2. The gate, worked out by the page instead of only shown.
3. Dry run for builder rules, option legs included.
4. Builder rules on CoinDCX into the One-click path that exists.
5. Broker adapter for NSE and MCX: fixed address, read, place, cancel, read back; tested with the smallest order the owner allows.
6. One-click for option legs, 1 lot.
7. Auto, one strategy at a time, with automatic step-down.

**Owner's decisions still open:** the paper gate · the Auto gate · the fixed address · ₹ risk limits for NSE and MCX.

## 10 · If you build anything here

- **Never** write a second order sender, risk check, Telegram bot, sizing or margin function. Extend the owner in §2.
- **New strategy:** doc 81, then doc 101 §2 "Automation readiness", then doc 86 for its card.
- **New market or broker:** an adapter behind `auto/` and `protect/`, never a branch inside a strategy. It needs identity
  and lots, calendar, live price, place / cancel / read back, positions, charges, margin, a maximum quantity from the
  owner, and every row of §8.
- **Real orders:** always the owner's yes first, each new kind of order, starting with the smallest size.
- **Docs:** change §4 of this page in the same commit as the code (SC-1 R20).
- **Screens:** the approved pictures are in [`mockups/README.md`](mockups/README.md) (panel: mockup 98; waiting for his
  yes: 130).
