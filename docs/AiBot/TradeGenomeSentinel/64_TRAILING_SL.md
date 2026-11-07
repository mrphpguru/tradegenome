# 64 · Trailing SL, run by Sentinel

**Status:** built 07-11-2026. The `trail` job is in the supervisor, and the **Close switch is DRY**, so the trail only
says what it would move. It goes live only when the owner runs `python -m bots.tradegenome_sentinel.protect close live`.

The owner asked for this on 07-11-2026: "I also want trailing system monitor by sentinel". They approved all four styles
A to D, and the percentage buttons "Tighten 25/50%" and "Lock 50% of profit" (doc 63).

## How it works

1. On Telegram, go to `/trades` → **🛡 SL GOLD** → **📈 Trail**, pick a style, and enter your PIN. Arming sends no order.
2. The `trail` job then watches every closed minute. When the style wants a tighter SL, the job moves the position's own
   SL on CoinDCX. This is the same `create_tpsl` call as Move SL: CoinDCX moves it in place, as tested live on 07-11.
3. One **trail card** message is edited in place, which suits a weak network:
   `📈 TRAIL ON · SHORT GOLD 0.002 @ 4079.74 · B · R-steps / SL 4100 → 4079.74 · 1 move / Best · R at best · locked R /
   ⚠ next tier-1 news within the hour / [⏹ Stop trailing]`.
   A separate message is sent only when the SL first reaches entry or locks profit, and when the trail ends.
4. `/trades` shows `📈 trailing · style · SL` under the position.

## The styles (trail/styles.py, one place for the replay and the live job)

R is the distance from the entry to the SL at arming. A trail therefore needs an SL on the loss side.

| Style | Rule |
|---|---|
| A · Rule trail | Follows the open EMA buy rule trade's own `trail_stop` (gold only). The trail ends when that rule trade ends. |
| B · R-steps | At +1R the SL goes to entry, at +2R it locks +1R, and so on. |
| C · 15M candle trail | From +1R, the SL sits 1 pt beyond each closed 15M candle (gold; silver and crude 0.05, natgas 0.005), never behind entry. |
| D · 1R behind best | The SL stays 1R behind the best price reached. |

The rules every style follows:
- Moves happen only on closed candles.
- The SL only ever tightens.
- The SL is never set at or past the last close or the live price.
- A move must be at least 1 pt for gold (0.05 for silver and crude, 0.005 for natgas).
- There is at most one move per minute.

## Safety

- **The SL is always on CoinDCX.** If the job, the machine or the internet stops, the SL stays where it last was.
  The worst case is "it stopped trailing", never "no SL".
- **Arming needs the PIN, and moves do not.** The moves can only tighten, so a fault can close a trade early but never adds risk.
- **The owner can always take over.** The trail ends, with a message, when:
  - the position closes or changes size or side
  - its SL was changed outside the trail, for example in the CoinDCX app
  - CoinDCX refuses 3 moves in a row
  - the EMA buy rule trade ends (style A)
  - ⏹ Stop trailing is pressed
  - the Close switch is turned off or locked (`/lock`, or 3 wrong PINs)
- **One process writes trail.json.** The trail job is the only writer of `logs/trail.json`. The listener only appends arm
  and stop requests to `logs/trail_requests.jsonl`. Every arm, move, would-move, failure and end is written to `logs/protect_audit.jsonl`.

## Replay evidence (07-11-2026)

Run: `python -m bots.tradegenome_sentinel.trail replay`, written to `storage/bot-sentinel/trail/replay.json`.

The replay uses every rule trade since 2026-01-09 with the live settings, and the same entries, first SLs and costs as each rule's own record.
- **Fills:** the stop fills at the SL, or at the open if a minute opens past it.
- **Stop and target in the same minute:** the stop is taken.
- **Check:** with a fixed SL and target, the replay **reproduces each rule's own record** (EMA5 +87.64, crude +31.87, natgas within $2.20).

| Rule (qty) | Rule's own | B, target kept | B, no target | C, no target | D, no target | Halves (USD h1 / h2) |
|---|---|---|---|---|---|---|
| EMA5 gold (0.4), n 640 | **+$87.64**, DD −160 | same as rule | +$109, DD −221 | −$63 | −$80 | rule −27 / +115 · B −84 / +193 |
| EMA buy gold (0.4), n 108 | **+$227.27** (A), DD −91 | +$17 | +$253, DD −108 | +$123 | +$139 | A +131 / +96 · B +199 / +54 |
| FVG natgas (100), n 79 | **+$44.19**, DD −15 | same as rule | +$21 | +$51, DD −18 | +$15 | rule +21 / +23 · C +44 / +7 |
| FVG crude (3), n 86 | +$31.87, DD −40 | same as rule | +$66, DD −42 | **+$59**, DD −42 | −$0.43 | rule +9 / +23 · C +12 / +48 |

What the replay shows:
- **With the target kept, B and C change nothing.** Every rule's target is 1R, so it is hit before a +1R step can trigger.
  A trail only matters if the target is removed, or on a hand trade without one.
- **D (1R behind best) is the weakest on every rule.** It is kept because the owner asked for all four, but it is listed last.
- **EMA buy's own trail (A) is the steadiest.** Both halves are positive and it has the smallest drawdown. B without the target made more, mostly in the first half.
- **Crude FVG:** C without the target beat the rule in **both** halves, by about +$28. This is the one clear gain, but the sample is small (86 trades).
- **EMA5:** B without the target added about $21 overall, but with a larger drawdown and a worse first half. This is not a clear gain.
- Seven variants were tried on four rules, so some differences are luck. **No rule's settings are changed by this.** The trail is a tool the owner arms on a live trade.

## Code

- `bots/tradegenome_sentinel/trail/styles.py`: the styles.
- `bots/tradegenome_sentinel/trail/replay.py`: the replay.
- `bots/tradegenome_sentinel/trail/live.py`: the job, the card and the requests.
- `bots/tradegenome_sentinel/trail/__main__.py`: `replay`, `run`.
- `bots/tradegenome_sentinel/protect/close.py`: the 📈 Trail button, style menu, PIN and arm request; ⏹ (`trs|`).
- `bots/tradegenome_sentinel/status/now.py`: the trailing line under `/trades`.
- `bots/tradegenome_sentinel/ops/start_sentinel.ps1`: the `trail` job.
- Tests: `tests/test_sentinel_trail.py` and the trail part of `tests/test_sentinel_close.py`.

## At target, trail instead (doc 63 🎯)

Style C can start at any R, not only 1R (`start_r`). 🎯 → "At target, trail instead" removes the target and arms C with
`start_r` set to the old target's distance from entry, in R. For the rules' 1R targets, this is exactly the
"C, no target" column above. It is better for crude FVG in both halves, mixed for EMA5 and natgas, and below EMA buy's own trail.
The trail card says "Starts when price reaches X (the old target)" until the first move.

## Book 50% at target, trail the rest: replay (07-11-2026, later run)

This is `simulate_book`:
- Half the position closes at +1R, the rules' target.
- The other half's SL goes to entry, and C or B trails it with no target.
- Costs per unit are the same as in the rule's own record.

| Rule | Rule's own | Book 50% + C | Book 50% + B | Halves (USD h1 / h2): rule · book+C · book+B |
|---|---|---|---|---|
| EMA5 gold | **+$87.64** | +$24.94 | +$98.07 (DD −188 vs −160) | −27 / +115 · −65 / +90 · −55 / +153 |
| EMA buy gold | **+$227.27** (own trail) | +$61.55 | +$134.99 | +131 / +96 · +8 / +54 · +86 / +49 |
| FVG natgas | +$44.19 | +$47.34 | +$30.82 | +21 / +23 · +32 / +15 · +38 / −7 |
| FVG crude | +$31.87 | **+$45.68** | +$49.01 | +9 / +23 · **+10 / +35** · +29 / +20 |

What the replay shows:
- Booking half and trailing the rest is a **middle path**. It is never the worst and seldom the best.
- **Crude FVG + C** beats the rule in **both** halves. It agrees with the earlier "C, no target" result.
- **EMA buy:** its own trail stays clearly best.
- **EMA5 and natgas:** about the same as the rule, within noise.

**Live reduce test, 07-11-2026:** "buy 0.001 at market" on a 0.002 short was refused by CoinDCX with "Minimum order value
should be 612.0 INR". Nothing changed. So a booking is possible only when half the position is worth at least 612 INR
(about 0.0015 gold). The netting test, which checks that an opposite order reduces rather than opens a new position, still needs
a position of at least 0.004 gold.

## 💰 Book 50% at target, trail the rest (built 07-11-2026)

**Live netting test, 07-11-2026:**
- Before: SHORT GOLD **0.004** @ 4079.31, SL 4095.
- Order: `orders/create` buy **0.002** at market.
- After: **SHORT 0.002**, the **same position id**, the same average price, and **the same single SL order at 4095**.

CoinDCX keeps one net position per pair, so an opposite order reduces it. The owner approved this use of a plain order
on 07-11-2026. **It reverses doc 61's "no plain orders" for this single purpose only.** `orders.book_body` refuses
anything but the opposite side, a market order, and at most half of the position.

**On the phone:** 🎯 Target → **💰 At target: book 50% + trail C** (or **+ trail B**) → PIN. It needs a target and an SL on the loss side.

**At arming:**
- The part must be worth at least **612 INR**, CoinDCX's minimum order. If it isn't, it is refused: use 📈 trail instead.
- Your CoinDCX target moves to a **backstop** at max(3R, target + 1R). This is in case Sentinel is down at the target.
- Nothing is armed unless CoinDCX shows the backstop.

**The trail job checks the live price every 10 s.** When the price reaches the target:
1. It reads the position fresh. It must be the same side and size.
2. It computes the part, half rounded down to the size's step, and checks it against 612 INR.
3. It saves `sending` (so the order is sent only once), then sends the opposite market order.
4. It reads back.
   - **If the position flipped:** it **exits at once** and sends 🔴🔴.
   - **If the size didn't change:** it says so and ends the trail.
5. If the read-back confirms half is gone:
   - **The SL of the rest → entry.**
   - **The backstop is removed.**
   - The rest is trailed (C or B, with `start_r` = the target's R).

If anything fails, it is told plainly and never retried by itself.

**If Sentinel is down at the target,** CoinDCX still holds the SL, and the backstop closes everything at about 3R if the price gets there.
