---
name: sentinel-live-trading-all-markets
description: Read before any signal, Telegram, order, SL or risk work on NSE, MCX or crypto; who owns live trading and what is really built
metadata:
  type: project
---
Owner, 27 Dec 2026: Sentinel handles ALL live trading on NSE, MCX and crypto: Telegram, order execution, order management,
risk management. Full doc: `docs/AiBot/TradeGenomeSentinel/114_SENTINEL_LIVE_TRADING.md`.

- **Agreed is not built.** Real orders exist only on CoinDCX, One-click, hand-coded strategies. NSE and MCX have no order
  call; builder rules stop at paper, and no builder rule had a closed paper trade on 27 Dec. Auto is locked for all.
- **Master DRY does not block ▶ Place + PIN**: that sends a real order. Only OFF or `/stop` blocks it.
- `/stop` leaves open trades open and stops Sentinel's timed exits.
- Laravel keeps settings and records and never sends an order.

**Why:** one path means the same checks, card, PIN and record everywhere; a second path is how money gets lost.
**How to apply:** extend `auto/` and `protect/`; a new market = a broker adapter; update doc 114 §4 in the same commit.
Related: [[auto-trading-development-rule]], [[builder-to-auto-cycle]], [[feedback-auto-trade-as-tested]], [[place-sl-pin]].
