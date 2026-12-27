# 99 · Auto trade: execution (built for CoinDCX)

**Status (27 Dec 2026): BUILT and in use for CoinDCX, One-click only** (first live order 30 Nov; 24 One-click trades by 22 Dec).
Auto is locked for every strategy. NSE and MCX orders are not built. All markets in one picture: **doc 114**. §12 to §17 say what
was built; the lines below are the design as first written.

**First status:** design written 27 Nov 2026 (owner: "Ok next" after doc 98's panel and Telegram Undo). **No order is sent by
anything in this doc** until the owner says yes to each live test in §9 and to the build in §10. Doc 98 is the "what";
this doc is the "how": how Sentinel turns a ready signal into an entry + SL on CoinDCX, safely, and what it does when
anything goes wrong.

**Scope:** CoinDCX futures only (gold first: EMA buy 15M · gold · USDT · One-click, doc 98 §9). MCX stays blocked until
SEBI's retail-algo rules are checked with Kotak (doc 98 §5.6).

**Owner, 27 Nov 2026: "coach is a different module and auto trade a different module."** The auto-trade settings stay
the panel's (Laravel); the coach's rules file stays the coach's. Open question Q1 (§11): may the auto job call the coach's
*calculators* (`coach/size.py`, the brake maths in `coach/beats.py`) with the panel's numbers, so a quantity is computed
by one piece of code?

---

## 1 · What CoinDCX gives us (official docs read 27 Nov 2026; live-proven where marked)

| Question | Answer | Consequence |
|---|---|---|
| Entry order | `POST …/futures/orders/create`, `order: {side, pair, order_type, price, total_quantity, leverage, time_in_force, margin_currency_short_name, notification}` | proven live 7 Nov (book 50 %: `market_order`) |
| Client order id | **none** on futures: no field in the request, the response or the order list | doc 98 §5.1 "the exchange refuses a repeat" is **not possible** → §4 intent log + read-before-send under a lock |
| SL on the entry order | **none** | entry first, then `positions/create_tpsl` on the new position (proven live: Place SL, doc 61) |
| SL type / trigger | `create_tpsl` supports only `stop_market` / `take_profit_market`; responses show `stop_trigger_instruction: last_price`, not settable | the SL fills at market on a **last-price** touch; a spike can trigger it (doc 98 §5.2 accepted) |
| Price cap on the entry | `limit_order` with `time_in_force: immediate_or_cancel` | fills now up to our cap, the rest is cancelled by the exchange: **no resting order can be left behind** (§3). **Owner 27 Nov: a panel choice per strategy ("Entry order"), default Market**; IOC limit is the safer option |
| Read an order back | `…/futures/orders` filters only status, side, page, size, wallet (no id, no pair); `…/futures/trades` accepts `order_id`; positions list per pair | read back by the **position** (it is what carries risk) and by `order_id` in trades |
| Timestamp | every request is signed with a timestamp; an order > 10 s late is refused | already ms in `account/client.py` (works live); clock check §6 |
| Futures rate limits | **not stated** | ≤ 1 entry a second by design; count our own calls (as doc 17 Z2) |
| Server time | **no endpoint** | check our clock against the response `Date` header and NTP (§6) |
| Leverage | must equal the position's leverage, set once per pair | read the pair's leverage before; never change it from the auto path |
| Lot rules | `…/futures/data/instrument`: `quantity_increment`, `min_quantity`, `min_notional`, `max_quantity`, `price_increment`, `time_in_force_options` | sizing step 5 (doc 79 §4.5) reads these; refuse if IOC is not in `time_in_force_options` |

Docs mismatches to settle by a zero-risk test (§9 T1): `market` vs `market_order` spelling (code proves `market_order`),
flat vs nested `order` body (code proves nested), seconds vs ms (code proves ms).

---

## 2 · The process (SC-1 R16: one job per process)

New Sentinel job **`auto`** (`bots/tradegenome_sentinel/auto/`, systemd `sentinel@auto`), its own process. It is the
**only** code that may send an entry. It reads; it never edits a strategy, an alert or a paper record.

```
 alerts job ── fired.jsonl (ready signal, settled bars) ──┐
 Laravel panel ── GET internal/sentinel/auto-trade/settings ┤
 account job ── lots / positions view ───────────────────────┤──► auto job ──► gates ──► size ──► mode
 Feed Guard, news, tracker health, bias ─────────────────────┘                                   │
                                                                        One-click card ◄─────────┤ (PIN)
                                                                        DRY: log the exact order ┤
                                                                        LIVE: intent → send ─────┘
                                                                               │
                                   reconciler (every 15 s, and first at every start) ◄─┘
```

Inputs, each with its owner (never a second copy):
- **Signal:** the strategy's ready event (doc 86), read through `protect.core.setups(market)` — the same reader Place
  SL uses (one owner): it joins the `ready` event in `storage/bot-sentinel/alerts/<market>/fired.jsonl` with the alerts
  state's trade for that key (side, entry, SL, target or trail). Checked in the live logs 27 Nov: EMA buy 15M, EMA5 and
  Trendline F1 fire `ready` (19 / 104 / 14); FVG fires `setup` / `place` (limit orders, later). Acted on only if ≤ 120 s
  old and built from **settled** bars (doc 96). For EMA buy the entry is at the next 15M open: the order is sent in the
  first seconds of that candle, and the chase gate is measured from its open.
- **Settings:** the panel endpoint (doc 98 §11). Read every 30 s and just before any send. **Fail closed:** no valid
  read within 60 s, a bad hash, or `master = off` → no entry. `dry` → the whole path runs and logs, nothing is sent.
- **Positions / orders / wallets:** read from CoinDCX directly just before sending (the lots view is up to a minute old).
- **Gate facts:** Feed Guard (fresh data), news (doc 62), tracker health + version (doc 49), bias (doc 72), session
  table (doc 76), the account's today / week R (account ledger ACC-1).

---

## 3 · One entry, step by step

| # | Step | Detail | On failure |
|---|---|---|---|
| 1 | Signal | the strategy's ready event (§2); one setup key = one chance, forever | older than 120 s → skipped, logged |
| 2 | Settings | the cell's mode (strategy × market × wallet) and its rules (own or Default) | no valid settings → OFF |
| 3 | Gates | doc 98 §3, every one, each result logged (✅/❌ + the number) | any hard ❌ → skipped; in Auto modes soft = hard |
| 4 | Size | doc 79 §4.5 steps 1–6, with the **smaller** of the strategy's risk and your limit (doc 98 §11); max qty ceiling | 0 or below the minimum → skipped, risk never raised |
| 5 | Mode | Paper / Alert: as today. One-click: card with the exact order, Place → PIN (doc 61 flow), expires 5 min (owner 8 Dec 2026; was 2) or once price passes the chase limit | expired → skipped |
| 6 | Intent | written and fsynced **before** anything is sent (§4) | cannot write → no entry |
| 7 | Lock + read | book lock (§4) → read positions + open orders of the book: must be flat and order-free; re-check chase + stop side at the live price | busy → skipped |
| 8 | Entry | `limit_order`, `immediate_or_cancel`, price = entry ± slippage cap (doc 98 §3.4), quantity from step 4, the pair's own leverage, the cell's wallet | refused → intent `failed`, logged, card says why |
| 9 | Fill read-back | poll the position (≤ 10 s, every 1 s): filled qty and average price | no position after 10 s → read trades by `order_id`; nothing → `not_filled` (IOC: nothing can rest) |
| 10 | SL | `create_tpsl` stop_market at the rule SL for the **filled** qty (the position's SL covers the position) | refused → **full exit at once** (positions/exit), loud alert, cell → Off, master → DRY |
| 11 | SL read-back | the SL order is listed `untriggered` on that pair | missing → treat as refused (step 10) |
| 12 | Target | if the cell's plan has one: `create_tpsl` take_profit (a refused TP never costs the SL, as doc 61 SL + TP) | logged, plan goes on without it |
| 13 | Record | journal trade (internal/sentinel/trades, tag `sentinel_setup` + `opened_by`: `one_click` or `auto` (doc 101)), card edited: "placed · qty · avg · SL · risk R" | the trade is real anyway; retried |
| 14 | Hand-over | the trade is managed by Sentinel with the cell's plan (doc 98 §4): the existing trail job does SL/book/exit | — |

Entry order (owner 27 Nov: "Want option to select. Default will be market order"): the panel rule **Entry order**
(Market · default, or Limit IOC). Market always fills and leaves nothing resting, but has no price cap: the slippage
limit is then checked **after** the fill and a fill worse than it is logged and shown on the card (the SL still
protects the trade). IOC limit caps the price in the exchange itself; moving from IOC to Market is a riskier change and
waits (doc 98 §6.2).

---

## 4 · Never twice, without a client order id

**Intent log** `storage/bot-sentinel/auto/intents.jsonl`: append-only, each line carries the previous line's hash
(doc 98 §6.5), fsynced. One intent per setup key; states only move forward:

```
planned → sending → sent(order_id) → filled(qty, avg) → protected(sl_id) → managed → done
                 ↘ failed(why)    ↘ not_filled         ↘ unprotected → exited
```

Rules:
- **Before send:** a `sending` line is written. If the job dies after that line, the restart **never sends again**: it
  settles the intent by reading the exchange (§5).
- **Timeout on send:** never resend. Read the book's position and the trades for that pair since the intent's time;
  a new position or fill on that book → `filled` (go to SL); nothing after 10 s → `not_filled` (IOC: nothing rests).
- **Book lock:** one lock file per book (`pair@wallet`) held from step 7 to step 11; two signals in the same second →
  the second finds the lock and is skipped (doc 98 §3.6 "one owner per book").
- **Same setup:** a setup key with any intent line is never planned again, across restarts.

**Single-runner lease** (two machines, doc 98 §5.3): a row in Laravel (`auto_trade_lease`: host, since, heartbeat) taken
in a DB transaction. The auto job sends only while it holds the lease and its heartbeat (every 10 s) is fresh. Another
host can never take a live lease; moving it is an artisan command **on the machine** (`auto-trade:lease <host>`), never
the panel or Telegram. The T40 holds it; the home PC is a cold standby with `master` effectively off.

---

## 5 · The reconciler (every 15 s, and first at every start, before any new entry)

| It finds | It does |
|---|---|
| intent `sending` / `sent` with no answer | reads position + trades → `filled` (then SL) or `not_filled` |
| intent `filled` without `protected` | places the SL now (step 10); fails → exit |
| a managed trade whose position is gone | SL or target filled → trade closed in the journal, brakes updated |
| a position on a managed book with no SL | puts the rule SL back; fails → exit + alert |
| a position on a book **with no intent** | yours (hand trade): left alone; the "your hand" gate blocks auto entries there |
| an open order on a managed book nobody planned | alert (cannot happen with IOC; would mean a bug or a hand order) |
| our log vs CoinDCX's order history (daily) | any order the log doesn't know → alarm, master → OFF (doc 98 §6.5) |

Until the start-up reconcile is clean, the entry path stays closed. Telegram on restart lists what it settled.

---

## 6 · Clock, keys, and the order module

- **Clock:** at start and hourly, compare the machine clock with NTP and the CoinDCX response `Date` header; > 2 s off →
  no entries (doc 98 §5.2).
- **Keys (owner 27 Nov: "CoinDCX does not support a separate key"):** the entry uses the **same** trade key as SL /
  exit / close (`COINDCX_TRADE_KEY`). The public API docs do not say whether a second key is possible (checked 27 Nov;
  the help page refuses automated reads); the owner can confirm in the logged-in API dashboard. Consequence, recorded:
  revoking the key to stop auto entries also stops Sentinel's SL / close. The safety therefore sits in code: only the
  `auto` process may call `orders/create` for an entry, through `auto/orders.py`'s one body builder, and `/stop` or
  master OFF closes the entry path without touching the key.
- **`auto/orders.py`:** an allow-list of one path (`orders/create`) and one body builder: side, pair, `limit_order`,
  `immediate_or_cancel`, a price within the cap, a quantity ≤ the panel's max qty and ≤ the code ceiling, the pair's
  own leverage. Anything else is refused in code before signing. SL / TP / exit reuse `protect/orders.py` unchanged.
- **No AI in the path**; every number from engine code, the panel and the exchange (doc 98 §6.6).

---

## 7 · Telegram (trade bot, doc 86 one message per event, edited in place)

> **Owner 30 Nov 2026: "I want it this card only."** No separate 🤖 READY card. The auto job's answer goes on the
> strategy's own **↪ Setup ready** message: edited in place (text as sent + a block: `🧪 Auto · DRY RUN: nothing sent`,
> one line per One-click wallet — `✅ INR: would SELL 0.01 at market · risk ₹… (… %)` or `⛔ USDT: skipped, <why>` —
> and the checks not wired yet); Left / Took it and Show on chart are rebuilt so they stay. When the ready step is the
> card itself, the block goes as a silent reply under it (the alert loop re-renders the card). Built: `auto/card.py`,
> called once per signal per pass (`Runner.tell`); a Telegram failure never stops the job. The **Place (PIN)** button
> goes on the same message when sending is built. The lines below are the earlier plan, kept for history.

- One-click card: `🤖 READY · EMA buy 15M · GOLD BUY · USDT` / entry ≤ cap · SL · qty · risk R / every gate ✅ in one line,
  ❌ named / `[Place (PIN)] [Skip]` / expires in 5 min.
- After Place: the same card becomes `placed · 0.004 @ 3583.40 · SL 3575.10 · −1.00 R if hit` or the reason it did not.
- DRY: the card says `DRY: would send …` with the exact body; nothing is sent.
- Faults (SL refused, orphan, mismatch) go to the **trade bot** too: they are about money, not the machine.

---

## 8 · Every doc 98 §5 case → mechanism → test

Each line is one test in `tests/test_sentinel_auto_*.py`, with a fake exchange:

| Case (doc 98 §5) | Mechanism here |
|---|---|
| entry timeout | §4 never resend; reconcile by position + trades |
| partly filled | IOC: the rest is cancelled by the exchange; SL on the filled qty (§3 step 9–10) |
| fills, SL refused | §3 step 10: exit, cell Off, master DRY |
| price ran through the SL first | step 10 refused ("stop beyond price") → exit at market, "stop missed" |
| exit refused / exchange down | retry with back-off, alert every minute "close it in the app now", no new entries |
| limit not filled | IOC → `not_filled`, nothing to cancel |
| orphan order | impossible with IOC; reconciler alerts if seen |
| second order from a retry | §4 intent + lock + read-before-send |
| qty 0 / below minimum | §3 step 4 skip |
| liquidation inside SL | gate 3.5 margin, from the position's liquidation price after fill too → exit if inside |
| crash between send and record | §4 `sending` line first |
| two machines | §4 lease |
| config / settings broken | §2 fail closed |
| clock drift | §6 |
| disk full | intent cannot be written → no entry |
| engine re-emits old signals | §3 step 1 (120 s, one key one chance) |

---

## 9 · Live tests, each only with the owner's yes, smallest size, gold USDT

| # | Test | Risk | Proves |
|---|---|---|---|
| T1 | IOC `limit_order` **far from the price** (a buy 5 % below), min qty | none: cannot fill | spelling, body layout, ms timestamp, IOC accepted, response shape, nothing rests afterwards |
| T2 | instrument call for gold USDT | none | `time_in_force_options`, min qty / notional, max qty |
| T3 | IOC limit at the price, min qty → SL → exit at once (by hand-pressing Place in DRY→LIVE for one cell) | fees + spread on min qty (≈ cents) | the whole path end-to-end: fill read-back, SL, record, exit |
| T4 | send nothing for a minute, read our own call counts | none | our request rate vs any 429 |

---

## 10 · Build order (each step shown before the next)

1. `auto/` skeleton: settings reader (fail closed), signal reader, intent log, gates, sizing — **DRY only, no key needed**.
2. A week of DRY on EMA buy 15M · gold · USDT (doc 98 §8 L1 needs it): every would-be order compared with the paper trade.
3. T1 + T2 (zero risk), then the lease table + `auto/orders.py`.
4. T3 with the owner, then One-click LIVE at minimum size (L1).
Auto-veto / Auto stay locked (doc 98 §8: no strategy has passed its holdout).

---

## 11 · Owner questions

Answered 27 Nov 2026:
- **Q1** reuse the coach's calculators with the panel's numbers: **yes**.
- **Q2** entry order: **an option per strategy, default Market** (panel rule "Entry order", built 27 Nov).
- **Q3** separate key: **owner: CoinDCX does not support it** → one key (§6).
- **Q4** start step 1 (DRY only): **yes**.

---

## 12 · Built: step 1, DRY only (27 Nov 2026, owner: "Start DRY build")

Nothing in it can send an order: there is no order call and no key is read for orders.

| Part | Where |
|---|---|
| Settings read from the panel, hash checked (Python rebuilds Laravel's bytes: proven on the live endpoint), every part present, older than 60 s or broken → OFF; a locked mode reads as off | `auto/settings.py` |
| Hash-chained log, one line per signal × One-click cell, fsynced; a key with a line is never planned again; `show` checks the chain | `auto/log.py`, `storage/bot-sentinel/auto/log.jsonl` |
| Every doc 98 §3 gate in order; a gate whose fact is not connected yet says **not wired** (never a pass) and every hard not-wired gate is listed on the line: LIVE stays closed while any is | `auto/gates.py` `evaluate`, `verdict` |
| Wired now: signal fresh (≤ 120 s), session (overlap = London + New York; off-hours is outside every allowed session), tier-1 news ± N min, chasing, stop side at the live last price, R:R (n/a when the rule trails), trades today (strategy / all, day from 06:00 IST), book busy (an open position on the pair + wallet) | |
| Not wired yet: version + health, open / close minutes, Feed Guard, spread, stop × ATR, bias, spike, daily loss stop, losses in a row, weekly brake, margin / liquidation, open Sentinel trades, open orders, your hand, one idea one risk | step 1b |
| Size: the coach's calculator (`coach/size.py`, owner Q1) with the smaller of the strategy's risk and your limit, your total open risk and leverage, then your max quantity for the market (none set → blocked) | `auto/gates.py` `plan` |
| The exact order: panel "Entry order" (Market default; IOC limit capped at the slippage, rounded never past the cap) | `auto/gates.py` `body` |
| One pass: settings → each live strategy's fresh ready signal (`protect.core.setups`) → each One-click cell → gates → size → order → log. DRY: `would_send`; LIVE: `not_sent` ("LIVE not built yet") | `auto/run.py` |
| Job `auto` (own process, R16) every 5 s; status in `storage/bot-sentinel/auto/status.json` | `auto/__main__.py`, `sentinel_job.py`, `install.sh`, Windows start/stop lists |
| One owner moves on the way: CoinDCX lot rules → `account/client.instrument_rules` (viewer calls it); nearest tier-1 news → `news/calendar.nearest_tier1` (coach calls it) | |
| Tests | `tests/test_sentinel_auto_dry.py` (15); Laravel `entry_order` (16 in `AutoTradeControlPanelTest`) |

To see it work: on the panel set **master = DRY** and **EMA buy 15M · Gold · USDT = One-click** (both riskier: they wait
until 06:00 IST, Telegram sends the line with Undo). From then every EMA buy gold signal is logged; read it with
`python -m bots.tradegenome_sentinel.auto show`.

Next, step 1b: wire the remaining gates (each from its owner), a DRY line on Telegram per decision, then a week of DRY.

## 13 · STOP: kill auto execution at once (built 27 Nov 2026)

Owner, 27 Nov: "we must have a way to kill auto execution from immediate effect, suppose something suspicious or my
mobile stolen". Three ways, each instant, none needs a password or PIN because each can only stop:

| From | What happens |
|---|---|
| Telegram `/stop` (trade bot, owner chat; checked before anything else, a waiting PIN prompt cannot swallow it) | the **STOP file** on the T40 first (local, instant), then the panel: master OFF + every waiting change cancelled; the reply says what was done; if the panel is down the STOP file holds anyway |
| Panel **■ Stop auto trading now** (top of every tab, one tap + confirm, no password) — for a lost phone, from any other device | master OFF + every waiting change cancelled (`AutoTradeChangeService::stopAll`) |
| The T40 shell: `python -m bots.tradegenome_sentinel.auto stop` | the STOP file |

The auto job checks the STOP file **first, every pass**: while it exists nothing is planned or sent, whatever the panel
says (even if Laravel or the database is wrong). It is cleared **only on the T40**:
`python -m bots.tradegenome_sentinel.auto start`. Raising master again on the panel is a riskier change and waits.
So a stolen phone can stop auto trading, never start it. `… auto show` prints whether it is stopped.
Tests: Laravel 2 (18 in `AutoTradeControlPanelTest`), Sentinel 3 (`test_sentinel_auto_dry.py`).

**On the panel (owner 27 Nov: "all methods must be written in the info so the user sees the ways to stop"; "how to start"):**
Overview opens with **Stop and start**: the auto job's live state (running and the master it sees, or STOPPED on the T40
by whom and when, read from Sentinel's `storage/bot-sentinel/auto/status.json` and `STOP` via `SentinelAutoState`,
config `sentinel.auto_root`), the three ways to stop, and how to start again (clear the STOP on the T40 when there is
one → master DRY/LIVE on Limits & changes, which waits → a strategy cell to One-click, which waits).
The panel button does not write the STOP file (only `/stop` and the T40 do), so after a panel stop, starting again needs
only the panel.

**Status card (owner 27 Nov: "UI is very bad … not able to understand what is the status of auto trade, is it on, off,
what?"):** every tab of the panel now opens with ONE card that answers it: **Auto trading is OFF / in DRY RUN / set to
LIVE / STOPPED**, one plain line of what that means, the red Stop button, and three facts — orders sent to CoinDCX
(none: sending not built), strategies that may trade (none while every cell is Paper), waiting changes (named, with
when). A warning shows if the Sentinel auto job stops answering (its status file is now a heartbeat, every 30 s).
One owner of the wording: `AutoTradeStatus`. The small pills are gone; Overview keeps "How to stop and start".
Checked at 400 and 1366 px (no sideways scroll).



## 14 · Limit-entry strategies (FVG after CHoCH) in the dry run (30 Nov 2026)

Owner, 30 Nov: "FVG after CHoCH · 15M + 3M — please make this strategy functional; I want to activate crude in this
strategy." FVG does not enter at once: its **Setup · place the limit** step gives a price to wait at (the middle of
the 3M gap), the trade fills later or not at all, and an unfilled order is cancelled at 05:30 IST (end of the CoinDCX
day). What changed:

| Part | Market entry (EMA5, EMA buy, Trendline) | Limit entry (FVG) |
|---|---|---|
| Registry `entry` | `market` | `limit` (both automatable now; panel `RuleCatalog::AUTOMATABLE_ENTRIES`) |
| Signal | the `ready` step | the `setup` step ("Setup · place the limit") |
| Chasing gate | price past the entry ≤ chase × R | n/a: the order waits at its own price |
| Order | panel "Entry order": market, or IOC limit capped by slippage | `limit_order` at the strategy's price (on the tick grid, never worse), `good_till_cancel`, cancelled at 05:30 IST if not filled |
| Card | the block on "↪ Setup ready" | the same block on "↪ Setup · place the limit": `✅ INR: would place SELL 1 LIMIT @ 83.98, cancelled 05:30 IST if not filled · risk …` |

Every other gate, the size and the max quantity are the same. DRY only, as everything in step 1. For LIVE, a resting
order needs more than a market entry and is designed before it is built: the order stays on the book (the reconciler
must know it), the SL is placed after the fill (the fill can come hours later), the cancel at 05:30 IST and when the
strategy drops the setup, and what happens if the price runs through the SL before the fill.


## 15 · One-click Place (PIN) — built 30 Nov 2026

Owner, 30 Nov: "How I can do one click? There must be a button, one click and the trade is executed. I want to test."
Decisions: **the PIN is the approval** (Place works while master is DRY too; Auto stays locked), **EMA5 and FVG
together**, Default min R:R → 1 (riskier, waits to 1 Dec 06:00).

| Step | Who | What |
|---|---|---|
| Decision | auto job | a One-click cell's decision that would send becomes an **offer** (`storage/bot-sentinel/auto/offers.json`, id = the log line's hash, 12 chars); open 5 min (market; 2 min before 8 Dec 2026) or 30 min (FVG limit) |
| Button | auto job | `▶ Place USDT · BUY 0.01 (PIN)` under the block on the strategy's own card (reply edit, or the card's own buttons via `alerts/cards.auto_buttons`) |
| PIN | trade bot (`auto/approve.py`) | the keypad replaces the card's buttons; the **same PIN and 3-wrong lock** as Place SL / Close (`protect/core.py`); a right PIN drops `approvals/<id>.json`; the bot never sends |
| Place | auto job (`auto/execute.py`), the only sender | offer still open, no STOP, panel valid and not OFF, cell still One-click → book lock → fresh CoinDCX read (book flat, no open order) → every gate again at the live price (not "signal fresh") → the pair's leverage from CoinDCX → intent `sending` fsynced → entry (`auto/orders.py`, one body builder, qty ≤ the decision's max qty) |
| Market | auto job | position read back ≤ 10 s → SL (create_tpsl) → SL read back on the position → else **EXIT at once** → target (refused target never costs the SL) |
| Limit (FVG) | auto job | resting `limit_order` GTC at the strategy's price; every pass: filled → SL + target as above; **cancelled** at 05:30 IST, when price reaches the SL side first, or on STOP |
| Card | auto job | the wallet's line becomes 🟢 PLACED qty @ avg · SL seen · target / ⏳ LIMIT resting / ⛔ NOT placed: why / ⌛ expired / ✖ cancelled |

Never twice: an offer id with any line in `intents.jsonl` (hash-chained) is never sent again, across restarts.

**Speed (owner 7-8 Dec 2026, several cards at once):** the listener keeps one Telegram connection open (`notify.KeepAlive`);
the 6 digits may also be sent as one message (deleted at once); market offers stay open **5 min** (was 2); after a right
PIN, other cards for **5 min** need ▶ Place + ✅ Confirm (two different buttons, no PIN, so a stray tap never places).
A wrong PIN, `/lock`, `/stop` or a listener restart asks for the PIN again. A 2-digit PIN was declined as unsafe.
Not built yet (doc 99 §3–5 rest): journal record with `opened_by: sentinel_auto` (the account sync + setup question
still see the lot), the trail job's hand-over plan, the full reconciler for crashes between send and SL, the lease.


## 16 · Step 1b: every gate wired (30 Nov 2026, owner "Yah")

No gate is "not wired" any more. A fact that cannot be read now **fails** its gate (fail closed): since a PIN can send
while master is DRY (§15), "not read" can never mean "passed".

| Gate | Fact, from its one owner | Blocks when |
|---|---|---|
| version + health | the strategy tracker via the market viewer `/api/strategies/detail` | the live engine is not on this version's settings, or health is **alert** (red) |
| open / close minutes | `data/sessions.py` (weekend, daily break, closed days) | closed now, < `open_skip_min` after the open, or < `close_skip_min` before a break / close |
| data fresh | the market viewer `/api/live/status` + the coach's feed check | session not open, feed not fresh, newest minute > 150 s old |
| spread | CoinDCX public order book (best ask − best bid) | spread > `spread_r` × R |
| stop width × ATR (soft) | the coach's ATR(15M) (`/api/coach` facts) | stop > `stop_atr_max` × ATR |
| bias (soft) | the coach's 15M / 1H bias (doc 72) | against either |
| spike | the coach's last 1M candles | the last closed 1M range > 4 × ATR(1M) within 3 min |
| daily loss stop | the coach's today R (all trades, journal) | today ≤ `daily_loss_floor_r` (all) or ≤ the strategy's `daily_loss_r`; R not known → blocks |
| losses in a row | the coach's streak | 2 in a row → 15 min cool-off; 3 → half risk |
| weekly brake | the coach's week R | ≤ `weekly_brake_r` → half risk (never blocks) |
| margin / liquidation | wallet free balance + the pair's leverage (CoinDCX) | margin > free balance, or the estimated liquidation (90 % of 1/leverage away) is < 1 R beyond the SL |
| open Sentinel trades | the account's open positions | ≥ `max_open_trades` |
| open orders / your hand | CoinDCX positions + orders of this pair + wallet (fresh) | any position or entry order on the book |
| one idea one risk | open positions on a correlated market (coach groups: metals, energy, crypto) | any |

The coach's answer (`viewer/coach_api.py`) now carries these raw numbers as `facts`; the auto job reads them, it never
recomputes them. Soft gates warn on One-click and block in Auto. Constants in code (to move to the panel later):
spike 4 × ATR(1M) / 3 min, cool-off 15 min, liquidation estimate 90 %.


## 17 · Automation = the strategy as tested (owner, 30 Nov 2026)

Owner: "the strategies as tested. This must always be as tested as we are automating the strategy, so entry, exit and
other filters remain the same. When Sentinel takes a trade it follows the trade." Then: offers **only inside each
strategy's tested window**, and the panel's untested filters **off for automation**. Shared memory:
`docs/memory/feedback-auto-trade-as-tested.md`.

| Part | What Sentinel does |
|---|---|
| Entry | the strategy's own (market at once; FVG's resting limit at its price) |
| Exit | the strategy's own: EMA5 and FVG the fixed 1R target on CoinDCX; a trailing strategy (EMA buy 15M, Trendline F1) is handed to the trail job with **style A · rule**, which follows that setup's own trail stop (`auto/execute.arm_rule_trail`) |
| Tested window | registry `window` → session catalog `strategy_windows` (FVG rule A: 18:00–23:00 IST, at the setup's time); outside → "skipped, tested window", no ▶ Place |
| Panel filters not in any test | session, news, open/close minutes, bias, stop width × ATR, reward : risk → **n/a** for automation (`gates.AS_TESTED_OFF`; the panel marks them "Not used") |
| Panel "Running the trade" | not used (the panel says so) |
| Safety checks that stay | version + health, market open, data fresh, spread, spike, chasing, stop side, trades a day, daily loss stop, losses in a row, weekly brake (half risk), margin / liquidation, open Sentinel trades, open orders, book busy, your hand, one idea one risk, the max quantity |

A different exit or filter is a new strategy version through the lifecycle, never a panel setting.


## 18 · Crash safety: the reconciler and the lease (built 30 Nov 2026)

**Lease** (§4): table `auto_trade_lease` (one row). `php artisan auto-trade:lease <host>` on the machine is the only way
to set or move it (no argument: shows the holder). The auto job (`auto/lease.py`) beats every 10 s
(`POST internal/sentinel/auto-trade/lease {host}`, host = `socket.gethostname()`); it may send only while the last
"held" is ≤ 30 s old. Asking never takes a lease over; no row = nobody sends. Place, the reconciler and the resting-limit
follow-up all check it.

**Reconciler** (§5, `Executor.repair`, `Runner.repair_all`): first at start, then every 15 s; ▶ Place approvals wait
until one pass read CoinDCX cleanly. From each offer's last intent line:

| Last line | CoinDCX shows | Done |
|---|---|---|
| sending / sent | a position (same side) | filled → SL (read back) or EXIT → target / own trail |
| sending / sent (limit) | its resting limit | `sent` + resting, followed as usual |
| sending / sent | nothing for 60 s | `lost`: "nothing is open" on the card |
| filled | the position | its SL now, or EXIT |
| filled | no position | `closed` |
| protected / target / trail / sl_restored | position, SL there | nothing |
| same | position, **SL gone** | SL put back (`sl_restored`), or EXIT; exit fails → `unprotected`, "close it NOW" |
| same | no position | `closed` (card: ⚪ trade closed) |

Never sends a new entry. A read failure leaves everything for the next pass.


## 17 · ↻ Take it late (doc 109, built 10 Dec 2026, not deployed)

A market ▶ Place that expired unused can be asked for once more per setup and wallet (`↻ Take it late` on the card, or a
reply "take"), only while the strategy's own trade is still open and price is within the panel's chase limit; sized from
the live price; your PIN as always. Detail in doc 109.
