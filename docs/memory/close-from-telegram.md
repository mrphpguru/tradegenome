---
name: close-from-telegram
description: "Close, Move SL, Target from Telegram (doc 63, protect/close.py): ✖ Close, 🛡 SL tighten-only, 🎯 Target set/move/remove/trail-at-target; SL and TP move in place, cancel removes TP (tested live 7 Nov); PIN, close_mode DRY"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-07T12:39:33.128Z
---

Owner 2026-11-07: on a weak network they wanted to close or reduce an open trade in an emergency. Built as "close all" only. The full exit goes through CoinDCX `positions/exit`, whose body is just the position id.

**Not built:**
- **Partial reduce:** CoinDCX documents no reduce-only flag and no exit quantity, and doc 61 forbids plain orders.
- **Move SL:** BUILT later on 7 Nov. A live test on a 0.002 gold short showed a second create_tpsl moves the same SL order in place.

Reduce needs an owner decision (reversing doc 61) and a live test before it is built.

**State:**
- `close_mode` went LIVE on 2026-11-07 at 23:21 IST, at the owner's request (it was DRY from 18:08). Place SL is LIVE too.
- The listener was restarted.
- Live needs the owner to run `python -m bots.tradegenome_sentinel.protect close live`.
- Committed in 61b6f864 and pushed. First live booking was armed overnight: SHORT GOLD 0.004, book 50% at 4063.52, backstop 4032.03, trail C. Check it on the morning of 2026-11-08.

**Why:** the phone only approves. Three wrong PINs, `/lock`, or `unlock` affect both switches.

**How to apply:** never add a phone path that turns Close on, and never add a plain opposite order for partial closes without the owner explicitly reversing doc 61. Related: [[place-sl-pin]], [[telegram-light-status]].

2026-11-07 late: 🎯 Target built. Live test showed create_tpsl take_profit moves in place (closer and further), never touches the SL, and orders/cancel on the TP order removes it. `orders.cancel_target` only accepts an untriggered take-profit of the same pair.
