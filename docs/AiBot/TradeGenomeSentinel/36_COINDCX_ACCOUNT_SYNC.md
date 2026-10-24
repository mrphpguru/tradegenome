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
