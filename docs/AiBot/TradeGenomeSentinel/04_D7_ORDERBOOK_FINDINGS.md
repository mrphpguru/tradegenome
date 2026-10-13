# TradeGenome Sentinel — D7: CoinDCX Order Book / Ticker Investigation

Investigated 2026-10-13 (about 08:00 UTC, Tuesday, London session). Public endpoints only, no credentials, read-only
GETs.

## Endpoints tested

| Endpoint | Result |
|---|---|
| `https://public.coindcx.com/market_data/v3/orderbook/B-XAU_USDT-futures/10` | **200, works.** `{"ts": <ms>, "vs": <sequence>, "asks": {price: qty, …}, "bids": {price: qty, …}}`, 10 levels per side, prices and quantities as strings |
| `https://public.coindcx.com/market_data/v3/current_prices/futures/rt` | **200, works.** All futures; for `B-XAU_USDT`: `ls` (last), `mp` (mark price), `h`/`l`/`v` (24 h), `pc` (% change), `fr`/`efr` (funding), plus exchange timestamps (`btST`, `ctRT`, `bmST`, `cmRT`). **No bid/ask fields.** |
| `https://api.coindcx.com/exchange/v1/derivatives/futures/data/instrument?pair=B-XAU_USDT&margin_currency_short_name=USDT` | **200**: instrument terms, e.g. `unit_contract_value 1.0`, `price_increment 0.01`, `quantity_increment 0.001`, `kind perpetual` |
| `…/market_data/v3/orderbook/B-XAU_USDT/10`, `…/market_data/orderbook?pair=B-XAU_USDT` | 422 (spot-style paths; not for futures) |
| `…/market_data/v3/trades/B-XAU_USDT-futures`, `…/market_data/trade_history?pair=B-XAU_USDT` | 404 / 422 (no public futures trade feed found at these paths) |

## Sample: 20 order-book snapshots, 3 s apart

| Measure | Result |
|---|---|
| Spread (best ask − best bid) | **0.01 in all 20** (one tick) |
| Crossed or locked books | 0 |
| Sequence `vs` repeated | 0 (every snapshot was new) |
| Snapshot age (local receive midpoint − `ts`) | median **170 ms**, max 459 ms, min −67 ms (the local clock is slightly behind the exchange clock) |
| Depth | 10 bid + 10 ask levels every time; top of book had tens of lots |

## Conclusion

- **Verified:** the endpoint exists, is public, returns real bid/ask with an exchange timestamp, and was internally
  consistent in this sample.
- **Not yet verified:** the spread across sessions, the daily break, weekends, news spikes and disconnects. One minute
  of one London session is not evidence of "0.01 typical".
- **Display rule** (to apply from Phase 4; until then **no spread is displayed**). Show the live spread only when all
  hold:
  - the snapshot is ≤ 2 s old, measured against a clock offset estimated from the exchange `ts`;
  - the book is not crossed;
  - both sides have levels.
  
  Otherwise show "Spread unavailable". Label it "live, CoinDCX order book".
- **Cost-model impact:**
  - A one-tick spread (0.01) is tiny next to the confirmed fee (about 0.42 points per fill).
  - The slippage rows (0.10–0.50 per fill) remain the conservative assumption until a sampled spread and depth
    distribution exists.
- **Next step:**
  - Add a low-rate read-only order-book sampler, for example one snapshot per minute: top-of-book, spread, depth and
    age. Store it with the archive (and later in the proposed MySQL schema).
  - After a full week covering every session, the weekend and the daily break, report the spread distribution. Only
    then may the cost model use it.
