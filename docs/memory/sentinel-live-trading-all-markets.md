---
name: sentinel-live-trading-all-markets
description: Read before any signal, Telegram, order, SL or risk work on NSE, MCX or crypto; who owns live trading and what is really built
metadata:
  type: project
---
Owner, 27 Dec 2026: Sentinel handles ALL live trading on NSE, MCX and crypto: Telegram, order execution, order management,
risk management. Full doc: `docs/AiBot/TradeGenomeSentinel/114_SENTINEL_LIVE_TRADING.md`.

- **Real strategy orders have only ever been sent on CoinDCX**, One-click, hand-coded strategies (NSE: one test order at Kotak 28 Dec and one at Fyers 29 Dec, both cancelled). No builder rule had a closed paper
  trade on 27 Dec. Auto is locked for all.
- **NSE / MCX (doc 115, 27 Dec):** broker order is the owner's: Kotak first, then Fyers, Dhan later. Built for Kotak and
  Fyers, both switched off: `sidecar/orders.py`, `sidecar-fyers/orders.py`, `broker/`, `auto/legs*.py`, job `sentinel@legs`. The paper trade is the brain; the leg
  trader only follows it. What must be true before a real order: doc 115 §5; **taking over: doc 115 §0** (on, off, missing). His ₹ limits are his to give, never ours.
- **Master DRY does not block ▶ Place + PIN**: that sends a real order. Only OFF or `/stop` blocks it.
- `/stop` leaves open trades open and stops Sentinel's timed exits.
- Laravel keeps settings and records and never sends an order.

**Why:** one path means the same checks, card, PIN and record everywhere; a second path is how money gets lost.
**How to apply:** extend `auto/` and `protect/`; a new market = a broker adapter; update doc 114 §4 in the same commit.
Related: [[auto-trading-development-rule]], [[builder-to-auto-cycle]], [[feedback-auto-trade-as-tested]], [[place-sl-pin]].

**27 Dec 2026, 15:18 IST (owner):** "We have settings page for auto trade That must be used to controle everything's". Every switch, limit, broker and One-click choice for NSE, MCX and crypto lives on `/admin/auto-trade` (doc 98). NSE and MCX limits are separate, ₹2,500 max each (owner, 27 Dec 15:52 IST). Never put an owner's limit or switch in a config file or ask for it in chat: he types it there.
- **First real order (27 Dec):** owner said yes to exactly one NIFTY test order at Kotak on 28 Dec 09:30, ₹500 at most, cancelled after: `broker/try_order.py`, doc 115 §9. Not a yes for any other order.
- **28 Dec:** that Kotak test order passed (placed, seen, cancelled). Overnight holding is built in the leg trader (doc 115 §4). **29 Dec:** the same test passed at Fyers with his new Trading app (App ID ends in -200), which now also gives our prices. Both yeses are used up; orders are off at both. Clock starts reach the leg trader in 15 to 22 s since 29 Dec. Natural gas version 5 (2 lots, up to ₹8,410) does not fit his ₹2,500 on MCX.
