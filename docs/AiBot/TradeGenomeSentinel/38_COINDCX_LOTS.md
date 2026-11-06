# 38 · CoinDCX lots — manage each entry as its own trade

Status: **Step 1 built 2026-10-26 (read-only).** **Step 2 (Sentinel cancels / places orders) is PLANNED, NOT BUILT**
— see the Step 2 section: it reverses the binding "CoinDCX client is read-only" rule (doc 36) and waits for the
owner's explicit go-ahead.

## The problem (owner, 2026-10-25)

> "I buy 100 NATGAS at 3.572 … another setup forming so I placed 200 at 3.610. I have two trades but CoinDCX makes
> it one. I want to manage both separately — SL and TP for each."

CoinDCX keeps **one net position per pair**: the two buys are one long 300 @ ~3.597, and the position's own TP / SL
(`complete_tpsl`) always closes **all 300**. No setting changes that, so lots are tracked on our side.

## How to trade it on CoinDCX (no software needed)

Do **not** use the position's TP / SL. Place separate orders with the lot's quantity:

| Lot | Stop (Stop Market, sell) | Target (Limit / Take Profit, sell) |
|---|---|---|
| A — 100 @ 3.572 | sell **100** @ SL_A | sell **100** @ TP_A |
| B — 200 @ 3.610 | sell **200** @ SL_B | sell **200** @ TP_B |

**Stop = a Stop order, target = a Limit order. Never a Limit order for a stop.** A limit fills at its price *or
better*, so a limit priced through the market fills at once. Owner, 2026-10-26: short 100 @ 3.052 with the market at
3.074; a "stop" placed as Limit BUY 100 @ 3.083 filled immediately at ~3.074 and closed the short.

| Position | Stop loss | Target |
|---|---|---|
| Long | **Stop Market SELL**, trigger below the market | **Limit SELL** above the market |
| Short | **Stop Market BUY**, trigger above the market | **Limit BUY** below the market |

A correctly placed stop shows under Orders as *untriggered*. If it fills at once, it was the wrong type. Stop Market
always closes the position; Stop Limit can miss the fill in a fast move.

CoinDCX does not pair them (no OCO): when TP_A fills, SL_A stays open and would later sell 100 more (cutting lot B,
or opening a short once flat). **Cancel the partner by hand** — Sentinel now warns when one is left over.

## Owner decisions (2026-10-25, "go with your recommendations")

1. Step 1 now (read-only); Step 2 planned for later (see below).
2. A close by hand (no lot order) goes to the **oldest lot first (FIFO)**.
3. Lots for **new positions only**: `LOTS_FROM = 2026-10-26T00:00Z`. Older trades (148 imported + open #222) stay as
   imported — verified: on the real history since 2026-04-01 the lot engine with lots off reproduces P2's grouping
   exactly (332 gold + 12 natgas orders → 143 + 6 trades, identical fills).
4. A lot's SL / TP: **its CoinDCX order first, else a level typed in Sentinel** (recorded only, no order placed).

## The rules (`account/lots.py`)

- **Lot = one order that opens or adds to the position** (from LOTS_FROM). Key `dcx:<pair>:<entry order id>` — the
  first lot keeps P2's key format. Named A, B, C… within a flat → flat cycle.
- **A reducing order** closes the lot its order was linked to; the rest, and every unlinked close, oldest lot first.
  The fee is split by quantity. An order that flips the position closes every lot and opens a new one.
- **Linking an open order to a lot** (`link`): reduce-side orders only; the position-level TP / SL is never linked.
  An order keeps the lot it was linked to; a new one goes to the open lot whose open quantity equals the order's
  quantity — a lot without that kind (stop / target) first, then the oldest. Stops = `stop_market` / `stop_limit`;
  everything else reducing = target. Links are stored in `account_sync_state.json` (per market, pruned at each flat
  moment) — a filled order's link is what assigns its fill.
- **Checks** (`view`), each with a stable key:
  - ⛔ `leftover` — an order linked to a closed lot is still open (it would cut another lot or open a position);
  - ⛔ `over` — stop (or target) orders close more than is held;
  - ⚠ `nosl` — a lot has no stop order (after a 2-min grace; a typed level does not count — it is not protection);
  - ⚠ `postpsl` — the position-level TP / SL is set while 2+ lots are open (closes all);
  - ⚠ `incomplete` — the fills do not add up to CoinDCX's position;
  - ⓘ `unlinked` — an order matches no lot's quantity (it will close the oldest first). Page only.

## Where it runs

- **account-sync job** (every 15 s): builds the lots from every order since the last flat moment, links the open
  orders, writes `storage/bot-sentinel/logs/account_lots.json` (gitignored: account data), and sends each lot to the
  journal as **its own trade** with its own stop / target.
- **Journal** (`BrokerTradeSyncService::fillPlan`): a stop / target that arrives after the entry is recorded while
  the trade is open and has none; a recorded one is **never replaced** (it is the plan R is measured against).
- **Alerts** (`alerts/__main__.py`): open-trade alerts (near / at stop and target) follow each lot's **current** order
  levels, not the first-recorded journal stop; `pass_lots` fires ⛔ / ⚠ checks once while they last (again if they come
  back after being fixed), as kind `account`, through Windows / Telegram.
- **Page**:
  - positions drawer (◉): under the position, the checks (⛔ first), then each lot: quantity, entry, live open P&L
    (USD + ₹), its SL and TP with "what it makes if hit" and reward : risk, `(typed, no order)` when the level is
    only in Sentinel, and ✎ to type a lot's SL / TP (`POST /api/lots/levels` → `logs/lot_levels.json`);
  - chart: each lot's entry line (`Lot A 100`), its name on its own SL / TP order lines, typed levels as lines too;
  - lots shown only when there are 2+ or the position started after LOTS_FROM.

Tests: `test_sentinel_account_lots.py` (engine, links, checks, typed levels, portfolio rows, page wiring),
`test_sentinel_alerts.py` (lot alert follows the current stop order; checks fire once),
`BrokerTradeSyncTest` (stop / target filled in once, never replaced).

## Step 2 — Sentinel cancels / places orders (PLANNED, NOT BUILT)

**06-11-2026:** one narrower action is built instead, with the owner's go-ahead: the position's own SL after the
owner's PIN, single-lot positions only (doc 61). 2a and 2b below are still not built.

Owner 2026-10-26: "ok clear … NOTE it properly as we will implement it later." Explained and accepted; to be built
later, after Step 1 has run for a while. **Do not start it without the owner's explicit go-ahead in that session.**

**The problem it solves.** CoinDCX does not pair a lot's stop and target (no OCO). Lot A = 100 @ 3.572 with
SL_A sell 100 @ 3.550 and TP_A sell 100 @ 3.650. TP_A fills → lot A is closed, but SL_A stays open. When price later
falls to 3.550, SL_A sells 100 more: it cuts lot B, or — when flat — opens a short the owner never meant to take.
Step 1 only warns (⛔ `leftover`); the owner must cancel it in the app. Asleep or away, the warning just waits.

**What Step 2 does.**
1. **2a · Auto-cancel the partner (OCO) — build first, alone.** When a lot closes (its TP or SL filled, or a hand
   close that ended it), Sentinel cancels that lot's remaining linked orders on CoinDCX within seconds. Only orders in
   the `leftover` check (linked to a lot that is now closed) are ever cancelled.
2. **2b · Place a lot's SL / TP (later, optional).** On a new lot, place its stop / target orders from the levels the
   owner sets on the page. Only after 2a has run cleanly.

**Why it is not built yet — the binding rule it reverses.** Doc 36: "the CoinDCX client is READ-ONLY: it can never
place, edit or cancel orders." Step 2 needs the owner to lift that rule explicitly, for exactly these actions.

| | Step 1 (built) | Step 2 |
|---|---|---|
| Sentinel trades | never | cancels (2a) / places (2b) orders |
| Cost of a bug | a wrong number on screen | real money: e.g. a wrong cancel leaves a lot with no stop |
| Left-over orders | owner cancels by hand | cancelled automatically |
| API key | read-only | a separate key with trade permission |

**Required safeguards (all of them, before the first live action).**
- **Separate trade key** (`COINDCX_TRADE_KEY` / `_SECRET` in the gitignored `.env`), its own module (e.g.
  `account/orders.py`); the existing `account/client.py` stays read-only and keeps its "never places orders" test.
- **Allow-list of one action (2a):** cancel an order id that (i) is linked to a lot, (ii) that lot is closed in the
  same pass's fresh read, (iii) the order is reduce-side and still open, (iv) cancelling it cannot leave an open lot
  without a stop. Never open, increase, move or replace anything. Re-read positions + orders immediately before
  acting; act on nothing older than one pass.
- **Kill switch:** an on / off switch on the page (default OFF), a dry-run mode that only logs "would cancel …", and a
  daily cap on actions.
- **Audit:** every action (and every refusal) logged to a gitignored file and sent on Telegram: what, why, the lot,
  CoinDCX's reply.
- **Rollout:** dry-run for some days alongside the Step 1 warnings → tiny quantities live → normal size.
- **Tests:** the allow-list cases (closed lot ✓; open lot ✗; position-level TP / SL ✗; order of another pair ✗;
  stale read ✗; switch off ✗), and that the read-only client still cannot reach any order endpoint.

**Decide when.** Use Step 1 for a few weeks. If left-over orders keep having to be cancelled by hand, build 2a. If the
warnings are enough, keep Sentinel read-only.

## Not in Step 1

- Reassigning a close to another lot in the journal (manual closes are FIFO).
- Step 2 (above): planned, not built.
