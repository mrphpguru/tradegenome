---
name: two-wallets
description: CoinDCX INR + USDT futures wallets hold separate positions per market (tested live 9 Nov); Sentinel is wallet-aware everywhere since 9 Nov 07:42 (doc 65, account/wallets.py)
metadata:
  type: project
---

On 2026-11-09 the owner wanted to run a 15m setup and a 5m setup at the same time, sometimes in opposite directions.

**Live test:** a gold INR sell 0.002 and a USDT buy 0.002 stayed separate positions. Inside one wallet, orders still net together.

**Built the same day (doc 65):**
- A "book" is one wallet's position. Its key is the pair for INR and `pair@USDT` for USDT.
- account-sync, /trades, the buttons (`cx|xau|USDT`), Close/SL/Target/Book, the trail and Place SL all act per wallet.
- Old buttons, offers and trails without a wallet mean INR.

**Why:** the owner will use both wallets and wants a clear view of two positions per market, in the same or opposite directions.

**How to apply:**
- Never assume one position per pair. Use `wallets.find(rows, pair, wallet)`.
- Not done yet: the viewer chart page still draws one position per market.
- Not committed yet as of writing.

Related: [[close-from-telegram]], [[trailing-sl]].
