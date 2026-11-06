# 36 · CoinDCX account → chart + journal (plan, P0 in progress) — 2026-10-24

Owner: "automation of journal and pulling all the trades of CoinDCX to the chart so that I can watch my trade here only,
no need to go to the CoinDCX chart". The owner approved the recommendations below ("go with your recommendations").

## Decisions (owner, 2026-10-24)

| Topic | Decision |
|---|---|
| Where the sync runs | A **Sentinel job** (supervisor), polling about every 10 s, so the chart is near live. It writes nothing itself: fills go to the journal through its internal API (the trade ticket's path, extended with "import a fill"), so the journal stays the only store and calculator of trades. |
| Trade shape | **Flat → flat = one journal trade.** First fill = entry, same-side adds = scale in, opposite fills = partial exits, the fill back to flat = exit. |
| Funding fees | Added to the trade's costs (from position transactions), not only shown. *Recommendation adopted; confirm in P0 once the transaction stages are seen.* |
| Trade ticket | Its Buy / Sell buttons are retired once sync works (no double entries). |
| Markets | Gold and natural gas from day one. |
| Key | `COINDCX_API_KEY` / `COINDCX_API_SECRET` in the gitignored `bots/tradegenome_sentinel/.env`; signed server-side, never in the browser; a key without trading / withdrawal permission if CoinDCX offers one, IP-bound if possible. |

## Phases

| # | What | Writes to the journal? |
|---|---|---|
| **P0 · check** | Read-only probe: the last 7 days of fills, positions and open orders; compared with journal #70–73; confirm the field names and the fill identity | No |
| P1 · chart | Live position line (side, quantity, average entry, open P&L, liquidation price), open orders as lines (limit / SL / TP), fills drawn within about 10 s | No |
| P2 · journal | Fills → journal automatically: actual fees, stop / target from SL / TP, one-time backfill, #70–73 matched (fees and order ids filled in, never duplicated) | Yes |
| P3 · tidy | Ticket Buy / Sell retired; a daily check that the journal matches CoinDCX (P&L, fees, funding) | — |

## CoinDCX API (docs.coindcx.com, "Futures End Points"; verified against the account in P0)

- **Auth:**
  - POST with a JSON body holding `timestamp` (epoch ms);
  - headers `X-AUTH-APIKEY`, and `X-AUTH-SIGNATURE` = HMAC-SHA256(compact JSON body, secret) hex.
- **06-11-2026:** `account/client.py` stays read-only. The one exception, a position SL after the owner's PIN, has its
  own key and module (doc 61, `protect/orders.py`).
- **Read-only endpoints used** (`account/client.py` `READ_ONLY`; every other path is refused in code):
  - `/exchange/v1/derivatives/futures/positions`: `active_pos`, `avg_price`, `take_profit_trigger`,
    `stop_loss_trigger`, `liquidation_price`, `mark_price`, …
  - `/exchange/v1/derivatives/futures/orders` (list): `side`, `status`, `price`, `stop_price`, `avg_price`,
    `total_quantity`, `remaining_quantity`, `fee_amount`, …
  - `/exchange/v1/derivatives/futures/trades` (fill history; `pair`, `from_date`, `to_date`): `price`, `quantity`,
    `fee_amount`, `side`, `timestamp`, `order_id`, `is_maker`, …
  - `/exchange/v1/derivatives/futures/positions/transactions`: P&L, fees, funding (`stage`, `amount`,
    `fee_amount`, …).
- **Finding:**
  - the fill history has **no fill id**;
  - the candidate identity of a fill is **(order_id, timestamp, price, quantity)**;
  - P0 checks that this is unique on the real fills before anything is imported.

## P0 results (2026-10-24, read-only)

- **Fill identity: `fill_id`.** The account returns it although the docs omit it; it is unique across 115 fills
  (gold 73, natural gas 42, 7 days).
- **One order fills in many pieces:** gold 19, natural gas 25. They are merged per `order_id` into one fill: the
  summed quantity, the quantity-weighted price, the summed fee, the first piece's time.
- **The account is INR-margined** (`margin_currency_short_name: INR`), so positions must be asked for with INR (USDT
  alone returned only an old BTC row). `active_pos` < 0 = short (seen on natural gas −100).
- **Position TP / SL** are untriggered orders with `order_category: complete_tpsl` and quantity 0 (the whole
  position). Their level is the trigger (`stop_price`). The position row carries `take_profit_trigger` /
  `stop_loss_trigger` / `liquidation_price`.
- **The journal does not match CoinDCX:**
  - #71 was really two shorts closed by one 0.6 buy;
  - #72's exit is 4136.36, not 4136.77;
  - #73's exit is 4134.82 at 22:07, not 4144.90 at 23:43, so it is about −1.57, not +1.46;
  - #70 has no CoinDCX fills at all;
  - the ticket recorded click times, minutes off the fills.
- **Fee unit, open:** the API gives 0.1466 for a 0.3 gold fill (about 1,240 USDT notional). The owner says the
  app shows ₹. 0.1466 USDT ≈ ₹12.4 is a normal fee, while ₹0.15 is not, so the unit is checked on one named fill
  before P2 imports fees.

**Owner decisions after P0:** CoinDCX is the truth. **Void #70–73** (kept with a note, excluded from stats), not
matched. **Backfill from 2026-04-01.** Fees in ₹ per the app; the unit is confirmed as above.

## P1 · on the chart (built 2026-10-24)

- **`account/view.py` (pure):** position (side from the sign), open orders (the trigger for stops; position TP / SL
  marked "whole position"), fills merged per order.
- **`account/live.py`:** `AccountCache`, which reads CoinDCX at most every 8 s per viewer and keeps the last good
  view with the error when a read fails.
- **Viewer:** `GET /api/account` (read-only, display only).
- **Page:**
  - Live mode: a blue entry line, TP / SL lines, a dotted liquidation line ("Liq"), and other open orders as purple
    lines;
  - the position chip on the entry line shows quantity and open P&L in USDT (quantity × move, before fees and
    funding);
  - fills are markers "B 0.4" / "S 100" on their candles (both modes, up to the clock), with fee and pieces in the
    tooltip;
  - the panel "CoinDCX · your account" shows the position, open orders, the last 24 h of fills and the update time.
- Until P2 voids #70–73, their journal markers can show beside the CoinDCX fills of the same trades.
- **Tests:** `test_sentinel_account_view.py` (5) plus `test_sentinel_account.py` (4).

## P2 · journal (built and run 2026-10-24)

**Fee unit settled.** The owner saw ₹12.4 in the app for the fill that the API gives as 0.14669. So the API fee is
**USDT**, and it is stored as given: the journal's prices and P&L for these trades are USDT, and no exchange rate is
assumed.

**Journal (Laravel):**
- **Void:**
  - migration `2026_10_24_120000` adds `voided_at` and `void_reason`;
  - `ExecutionStatus::Voided`;
  - the state machine allows open / closed / abandoned → voided;
  - `VoidExecutionAction` and `ExecutionService::void` record the workflow event `execution.voided` (allowlisted);
  - `php artisan executions:void {ids} --user= --reason=`;
  - analytics count `closed` only and the chart draws `open` / `closed` only, so voided trades drop out with no
    other change.
- **Sync:**
  - `BrokerTradeSyncService` with `BrokerTradeData` / `BrokerFillData`, endpoint
    `POST internal/sentinel/trades/sync` (shared key, one account);
  - a trade is found by `dedup_key` (`dcx:<pair>:<first order id>`), and only fills whose `broker_order_id` is not
    on it yet are added, through `ExecutionService` (plan / open / add leg / close and the orchestrator replay);
  - actual fees, never pending; `imported_from = coindcx_futures`; `plan_recorded = after_trade`; times UTC;
  - stop / target of the open trade come from the position's TP / SL triggers;
  - a voided trade is never revived; a fill that does not fit (no entry first, an exit larger than the open
    quantity, before the last fill) is refused with nothing half-written.

**Sentinel:**
- `account/sync.py`:
  - merges an order's pieces into one fill;
  - sends an order only when it is **settled** (not open on CoinDCX, last piece ≥ 20 s old);
  - groups flat → flat;
  - splits a flipping order with its fee pro rata;
  - checks that the position rebuilt from the fills since the last flat moment equals CoinDCX's, or nothing is
    written.
- `python -m bots.tradegenome_sentinel.account sync [--dry-run]` runs one pass.
- The supervisor job **account-sync** (`sync --loop`) runs every 15 s. It logs a market only when something
  changes. Its state is `storage/bot-sentinel/logs/account_sync_state.json` (gitignored; losing it only means
  re-sending, which is idempotent).
- The viewer's journal reader now gives `imported_from` and each fill's `order_id`, so the chart draws a CoinDCX
  fill once (as the journal fill) and the open position once (the journal's line, chip, TP / SL, plus CoinDCX's
  liquidation line).

**Run on 2026-10-24:**
1. Backup `storage/app/backups/journal_before_coindcx_sync_20261024_172836.sql` (gitignored).
2. Only the void migration was run; three unrelated market-data migrations stay pending on this machine.
3. #70–73 voided.
4. Backfill from 2026-04-01:
   - gold 332 orders → 143 trades (first 2026-04-05);
   - natural gas 12 orders → 6 trades (first 2026-10-20);
   - 148 closed + 1 open (#222, natural gas short 100 @ 3.052, SL 3.083, TP 3.029);
   - 348 fills, 0 fees pending;
   - the position check matched (gold 0, natural gas −100);
   - a second run added nothing.
5. The real #71 is #206: +2.67 USDT after fees (the ticket had +1.21 before fees).
6. The symbols were renamed to the journal's `XAUUSDT` / `NATGASUSDT` (metadata only); the sync now sends those.

**Tests:**
- `tests/Feature/Domain/Execution/BrokerTradeSyncTest.php` (3);
- `test_sentinel_account_sync.py` (5);
- the journal view test extended;
- the execution suite: 62 pass and the 1 known unrelated failure (`ComputeExecutionExcursionActionTest`, warehouse);
- state machine and workflow event unit tests: 13 pass.

**Still open (P3):**
- retire the ticket's Buy / Sell;
- funding fees: `cumulative_funding_fee` is null so far, and the transaction stages are still to be read;
- stop / target for past trades from their TP / SL order history;
- a daily journal ↔ CoinDCX check.

## Open positions everywhere (2026-10-25)

Owner: "everywhere I want to see all active positions, the active P&L of each and combined, in USD and INR; the
conversion rate from CoinDCX (102 now)."

- **`GET /api/portfolio`** on every viewer: every open CoinDCX position, whatever the instrument (one positions read,
  all pairs, INR + USDT margin), cached `PortfolioCache` (8 s; the rate 5 min; last good view kept with the error).
- **P&L — as CoinDCX's app shows it (corrected 2026-10-25):** quantity × (**LTP** − entry), at the **last traded
  price**, before fees and funding, in USDT (= USD) and in ₹ at CoinDCX's public **USDTINR conversion**
  (`/api/v1/derivatives/futures/data/conversions`, no key; 102.0). **ROE** = P&L / `locked_margin` (rounded to 2 dp
  as the app does; amounts truncated to 4 dp). Checked against the owner's app: short 100 @ 3.052, LTP 3.073, margin
  ₹3,114.06 → **−₹214.20, ROE −6.88 %** (test `test_portfolio_values_pnl_at_the_live_last_price_like_the_coindcx_app`).
  - Prices come from the public `public.coindcx.com/market_data/v3/current_prices/futures/rt` (`ls` last, `mp`
    mark; no key) via `client.prices()`.
  - **Refresh (2026-10-25):** the live price every **2 s** (`PRICE_TTL`; the page polls `/api/portfolio` every 2 s,
    one request at a time) — P&L follows the market within ~2–4 s. Positions / SL / TP / margin (signed, rate-limited)
    stay at **8 s** (`TTL`), open orders and chart fills ~10 s, the ₹ rate 5 min, fills → journal 15 s (account-sync).
    No price read while flat.
  - **Why not the positions API's `mark_price`:** it is a snapshot written when the position last changed — on
    2026-10-25 it was 34 h old (3.0525 while the market was at 3.073), so the first version showed −₹5.59 instead of
    −₹214.20. It is now only the fallback when the public prices cannot be read, and the error line says so.
- **Page:**
  - header **◉** button on every viewer page: `1 open · −2.10 USD · −₹214.20` (or `Flat`);
  - its drawer: each position (instrument, linked to its viewer when there is one; side, quantity, entry; SL / TP /
    Liq; LTP, mark on hover; P&L in USD and ₹, ROE) and the combined line;
  - the right column's position card shows the same row: USD, ₹ and ROE.
- **If SL / TP hits (2026-10-25):** under each position in the drawer, what it makes if its stop-loss or take-profit
  trigger is hit — quantity × (level − entry), in USD and ₹, before fees and funding (a triggered stop fills at market,
  so it can slip) — plus reward : risk (TP amount / SL loss). With 2+ positions, combined "if every SL / TP hits"
  lines (of those set). E.g. short 100 @ 3.052: SL 3.083 → −3.10 USD / −₹316.20; TP 3.029 → +2.30 USD / +₹234.60;
  0.74 : 1. `view.portfolio()` `at_sl_* / at_tp_* / total_at_*`.
- **One price everywhere:** in Live, a market with an open CoinDCX position is valued at CoinDCX's LTP on its chart
  chip, its position card and the journal panel too (`jnPrice`), so every number matches the header and the app.
- A new instrument appears in the list as soon as it has a position; it gets a link once it has a viewer
  (`alerts/store.py MARKETS`).
- Tests: `test_sentinel_account_view.py` (portfolio at LTP + ROE, prices and rate read without the key, cache,
  snapshot fallback).

## P0 · how to run

1. The owner creates the API key on CoinDCX and adds `COINDCX_API_KEY=` and `COINDCX_API_SECRET=` to
   `bots/tradegenome_sentinel/.env`.
2. `bots/.venv/Scripts/python.exe -m bots.tradegenome_sentinel.account probe [days]`:
   - prints positions, open orders and fills per market, and whether the fill identity is unique;
   - prints the journal's trades in the same window;
   - writes the raw report to `storage/bot-sentinel/logs/coindcx_probe_*.json` (gitignored: it holds account
     data).

Tests: `test_sentinel_account.py` (4): only read-only endpoints, the documented signature, no key, a refusal never
echoes the key, paging.

## Lots (2026-10-26)

Several entries into one netted CoinDCX position are tracked as separate lots, each its own journal trade with its own
SL / TP, plus checks for left-over and over-covering orders: see `38_COINDCX_LOTS.md`.
