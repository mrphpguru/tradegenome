# 63 · Close from Telegram (with your PIN)

**Status:** built 07-11-2026, switched **DRY** on the home machine. Live only when the owner runs `close live`.

The owner asked for this on 07-11-2026: "In low internet suppose I have some trade open. On emergency I want to close or
reduce my trade." Telegram still works on a weak network, but the heavy viewer and often the CoinDCX app do not.

## What you see

1. `/trades` or `/price` shows each open CoinDCX position. While Close is switched on, a **✖ Close GOLD**
   button sits under 🔄 for each one.
2. Tap it and Sentinel reads CoinDCX fresh, then sends one message:
   `✖ CLOSE LONG GOLD 0.4 at market · Entry · now ≈ · ± pts ≈ ± USDT before fees`, with a PIN keypad.
3. Approve it with your PIN in one of two ways:
   - Tap the 6 digits on the keypad. This is 6 taps, and each one is a round trip.
   - On a bad network, **send the 6 digits as one message**. Sentinel deletes that message straight away, then checks the PIN.
4. Sentinel reads the position again and sends the exit. It then reads the position back and replies with one of these:
   - ✅ Closed: CoinDCX shows no position.
   - ⚠ Accepted but still open, or could not read it back: check the app.
   - ⛔ Not closed, with the reason.

## Why it is "close all" only (no reduce, no move SL)

These are the CoinDCX futures API docs as read on 07-11-2026:

| Action | CoinDCX | Decision |
|---|---|---|
| Close the whole position | `POST /exchange/v1/derivatives/futures/positions/exit`, body `{id}` only. The stage "exit" is a quick exit that closes the entire position. | **Built.** There is no size, side or price to get wrong, and it can only close. |
| Close part of it | No quantity on exit, and no reduce-only flag on `orders/create` | **Not built.** A partial close would need a plain opposite order. If the position changed before it filled, that order could open a new position the other way. Doc 61's rule stays: plain orders are never used. |
| Move the SL | No edit or cancel endpoint is documented. **Live test on 07-11-2026** (SHORT GOLD 0.002 @ 4079.74): `create_tpsl` with 4100 created order `40cc969b…`. A second `create_tpsl` with 4095 returned **the same order** with stop 4095, and there was still 1 SL order and the position SL was 4095. | **Built (🛡 SL).** CoinDCX moves the SL in place, so the position is never without one. |

A partial close can come back only if the owner decides to reverse doc 61's no-plain-orders rule, or if CoinDCX documents
a reduce-only option.

## 🛡 Move SL

- Tap **🛡 SL GOLD** under `/trades`. Sentinel reads the position fresh and shows the current SL with two buttons:
  - **→ entry** (break-even)
  - **5 pts tighter** (silver and crude 0.2, natgas 0.02)
  
  Each button shows only if it's allowed right now. You can also **send any price as a message**, like `4092.5`.
- **Tighten only.**
  - Never wider than the current SL.
  - Never at or past the current price: that would close at once, so use ✖ Close.
  - Never more than 5% from the price.
  - With no SL yet, the same button places one.
- PIN, then a fresh read. The position must be the same, **its SL must still be the one you saw**, and the new SL must still be on the right side of the price. Then `create_tpsl` is sent and the SL is read back: "✅ SL moved … SL now 4095 on CoinDCX".

## Safety (the same model as doc 61)

- **The machine is the master.**
  - Close has its own switch, `close_mode`, separate from Place SL's. It can only be turned on at home:
    `python -m bots.tradegenome_sentinel.protect close off | dry | live`.
  - The phone can only approve a close or `/lock`. `/lock` turns off both Place SL and Close.
- **Same PIN, same lock.** Three wrong PINs, counted across Place SL and Close together, turn both switches off and lock them until `unlock` is run on the machine.
- **Expiry.** An offer lasts **2 minutes**. On a weak network, a delayed tap or PIN must never close anything later.
- **One close waits at a time.** Starting a new close replaces the older one.
- **Fresh read at the PIN.** The position must still be open, on the same side and the same size. Anything changed means nothing is sent, and you start again from `/trades`.
- **Sent once.** The state changes to `closing` and is saved before the exit is sent. A second PIN or tap finds the offer already handled.
- **Two allowed paths.** The trade key can call only `create_tpsl` and `positions/exit` (`orders.ALLOWED`). The read-only account client still refuses both.

## Limits

- **The home machine and its internet must be up.** Telegram only carries the request. In a power cut at home, use the CoinDCX app.
- **It is a market exit.** In a news spike the fill can be several points worse than the price in the offer.
- **CoinDCX does not document what happens to the position's own TP/SL on exit.** The reply reads the position back, but not the orders.

## Records

- `storage/bot-sentinel/logs/protect.json`: the switch and the offers, under `closes`, kept for 2 days. This file is gitignored.
- `storage/bot-sentinel/logs/protect_audit.jsonl`: every event: close offered, wrong pin, dry run passed, sent (with CoinDCX's reply), refused, dismissed, order failed.

## Code

- `bots/tradegenome_sentinel/protect/orders.py`: `EXIT_PATH`, `exit_body`, `exit_position`.
- `bots/tradegenome_sentinel/protect/close.py`: `buttons`, the offer, the keypad and the typed PIN, the checks, the exit and the reply.
- `bots/tradegenome_sentinel/protect/core.py`: `close_mode`, `close_active`, `closes`. Three wrong PINs turn both switches off.
- `bots/tradegenome_sentinel/decisions/__main__.py`: routes `cx|`, `cxp|` and `cxno|`, takes a typed PIN first, and adds the buttons under `/trades` and `/price` and on 🔄.
- Tests: `bots/tradegenome_sentinel/tests/test_sentinel_close.py`.

## 🎯 Target (built 07-11-2026)

**Live test on 07-11-2026** (SHORT GOLD 0.002 @ 4079.74, SL 4095):

| Step | CoinDCX | Target | SL |
|---|---|---|---|
| `create_tpsl` take_profit 4040 | new order `63bf8b75…` | 4040 | 4095 ✔ |
| again with 4050 (closer) | **same order**, 4050 | 4050 | 4095 ✔ |
| again with 4040 (further) | **same order**, 4040 | 4040 | 4095 ✔ |
| `orders/cancel` on `63bf8b75…` | success | **none** | 4095 ✔ |

The documentation's example reply "TP already exists" did not happen. A target moves in place, closer or further, and a
target-only request never touches the SL. Cancelling the target order removes it.

**The added call:** `orders/cancel`, through `orders.cancel_target` only. That function refuses anything except an
**untriggered take-profit order of the same pair**, so an SL or any other order can never be cancelled.

**On the phone:** `/trades` → **🎯 Target**. The buttons are:
- 1R / 1.5R / 2R / 3R from entry, where R is the distance from entry to the SL
- the rule's target, from an open EMA5, EMA buy (fixed target) or FVG trade on the same side
- 25% further / 25% closer, measured on the gap between the target and the price
- **🗑 Remove target**
- **📈 At target, trail instead**
- or send a price as a message

**The rules:**
- A target can move either way, because a target only ever closes the position.
- A target is never at or past the price (that would be "reached": use ✖ Close), and never more than 5% away.

**At the PIN**, Sentinel reads CoinDCX fresh and checks:
- the position is the same
- the target is still the one you saw
- the target order exists (for remove and trail)

**At target, trail instead:**
1. Sentinel cancels the target and checks CoinDCX shows none.
2. Only then does it arm trail C (doc 64) with `start_r` = the old target's distance from entry, in R.
3. When the price reaches the old target, the SL goes to entry and the 15M candle trail takes over.

If the target cannot be confirmed gone, no trail is armed.
