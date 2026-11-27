---
name: trailing-sl
description: "Trailing SL (doc 64, trail/): styles A rule / B R-steps / C 15M candle / D 1R behind, armed by PIN via 🛡 SL → 📈 Trail, `trail` job moves the CoinDCX SL tighter only; DRY with close_mode since 2026-11-07"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-08T15:46:15.502Z
---

Owner 2026-11-07 asked for "trailing system monitor by sentinel". They approved all four styles A, B, C and D, plus the percentage buttons (Tighten 25/50%, Lock 50% profit). Built the same day.

**How it runs:**
- The `trail` supervisor job is the only writer of `logs/trail.json`. The listener only appends to `logs/trail_requests.jsonl`.
- `trail/styles.py` is shared by the replay and the live job.
- Moves only tighten, on closed candles. The SL always stays on CoinDCX.
- The trail follows the `close_mode` switch, which is DRY at build.

**Replay findings (doc 64):**
- With 1R targets kept, B and C change nothing.
- D is the worst on every rule.
- EMA buy's own trail (A) is the steadiest.
- Crude FVG with C and no target beat the rule in both halves.
- No rule settings were changed.

**Why:** the owner wants the trade protected while on a weak network or away.

**How to apply:** keep one style implementation, used by both the replay and the live job. Never let a trail widen the SL or move without a PIN-armed trail. Related: [[close-from-telegram]], [[place-sl-pin]].

2026-11-07 night: 💰 book 50% at target + trail C/B built. Live netting test: buy 0.002 on a 0.004 short left a 0.002 short (same id, same SL). CoinDCX minimum order is 612 INR (0.001 gold was refused). The owner approved plain orders for booking only (reverses doc 61 for this one use); `orders.book_body` allows only the opposite side and at most half. A backstop target at max(3R, target+1R) sits on CoinDCX until the booking, then is removed.

2026-11-08: the "position's own TP / SL closes ALL lots" and per-lot "no SL" warnings are now skipped while `trail.live.active()` has the pair (`lots.view(managed=...)`). account-sync was restarted and the gold view showed no warnings. Not yet committed.

2026-11-08 21:15 IST: the first live book trail (ta80aa8d6) had not booked. The best price was 4063.69 against a booking level of 4063.52, missing by 0.17. The trail is still active.
