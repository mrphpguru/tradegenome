# 109 · Take a missed setup late (plan, no code)

**Status:** plan written 10 Dec 2026 (owner: "I got an entry message in crude and natural gas that I did not take.
After seeing the crude story I want to take that trade. How to reactivate and take the trade as it is still live
according to the strategy? Plan, tell me how"). **Nothing here is built. No order, live code or config was changed.**
Builds on doc 61 (Place SL), 63 (Close), 64 (Trailing SL), 98 (panel), 99 (execution, §15 One-click Place), 101 (rule).

---

## 1 · Why the card is gone

A ready signal becomes a One-click **offer** (`auto/run.py offer`, `auto/offers.json`). A market-entry offer stays open
**5 min** (`offers.MARKET_EXPIRE_MS`, owner 8 Dec; it was 2 min before), a resting-limit (FVG) offer 30 min. After that
the auto job marks it `expired` and `auto/execute.place` refuses it ("too late: the offer had expired"). By design one
setup key is one chance, forever (doc 99 §3 step 1, §4). **Took it** on the card only records the decision; it never trades.

## 2 · What "still live according to the strategy" means

The strategy itself already answers this: every engine keeps its own paper trade per setup key in the alerts state
(`storage/bot-sentinel/alerts/<market>/state.json`, read by `protect.core.setups`), with a status
`waiting → open → win / loss / void / skip`. A late entry is "as tested" only while **all** of these hold:

| Check | Market-entry rules (EMA5, EMA buy 15M, EMA200 trendline F1, Asia box) | Limit rule (FVG after CHoCH) |
|---|---|---|
| The strategy's own trade | status `open` (entered on paper, not closed) | setup placed, limit **not yet filled**, not VOID (target touched first) |
| SL | price still on the right side of the **current** SL (after any move to entry or trail, not the card's first SL) | price has not reached the SL side |
| Target | price not at / past the fixed target (EMA5, trendline, FVG); for trailing rules no target | same |
| Price vs entry (chasing) | price ≤ entry + `chase_r` × R (panel, default 0.3 R) in the trade's favour | n/a: the order waits at the strategy's own price, never worse |
| Reward : risk at the late price | (target − late price) ÷ (late price − current SL) ≥ the panel's min R:R; trailing rules n/a | unchanged from the setup |
| Time | before the strategy's own exit time (Asia box 16:00 London, news bracket +15 min), inside its tested window / session, same CoinDCX day | inside its window (crude 18:00–23:00 IST), before the 05:30 IST cancel |
| Every other doc 98 §3 gate | fresh at the moment of the PIN (feed, spread, news, daily loss, one idea one risk, book flat …) | same |

Size is recomputed from the **late price to the current SL** with the same money risk (never raised). If the SL moved
to entry already (EMA buy at 1R), the paper trade is risk-free but a late entry is not: R is measured from the new SL.

## 3 · What you can do today (no build)

1. Open the setup's story / chart and check §2 by eye: the strategy's trade is still open, the SL has not been hit,
   price is within about 0.3 R of the entry (not past the target).
2. Enter by hand in the CoinDCX app, same side, the size the card showed or smaller.
3. Within about 15 s the account sync sees the lot and matches it to the setup (same side, setup sent ≤ 4 h before,
   your entry within 1 R of the rule's entry, rule SL on the right side): Telegram offers **Place SL** or **SL + TP**
   with your PIN (doc 61). Your entry being late is fine for the match up to 1 R; past that no match, no offer.
4. For trailing rules (EMA buy, trendline), choose **A · Rule trail** in the trade's ✖ Close / trail menu (doc 63 / 64)
   so the strategy's own trail follows it. 💰 Book 50 % and ✖ Close stay available with the PIN.

Limits of this path: the price check is by eye; the 1 R match window is wider than the 0.3 R chase limit; the record
says hand trade, not a late One-click, so the auto track cannot tell it apart (doc 101 §5 reason codes).

## 4 · What would be built: "↻ Take it late"

| # | Part | Where (extend, no copy) |
|---|---|---|
| 1 | **Still-live check**: one function returning yes/no + the reason, from §2, reading the engine's paper trade (status, current SL, target, exit time). One owner; the card, the button and the PIN all call it | `protect.core.setups` gains `status` + current stop; new gate `setup still live` in `auto/gates.evaluate` |
| 2 | **The trigger** (owner 10 Dec: "if I reply take trade now … it will take trade with same SL and TP, recorded and logged against that signal"): a **reply** "take" / "take now" on the setup card (the doc 60 reply-note listener), or the `↻ Take it late` button on an expired card (shown only while the check passes, removed when the strategy's trade closes). Either one only **opens** the late offer: Sentinel answers with the exact order at the live price + the still-live check, then the PIN keypad. Text alone never places | `decisions` reply notes, `auto/card.py`, `alerts/cards.auto_buttons` |
| 3 | **A new offer, not the old one**: id = hash(setup key + "late"), one late offer per setup key, 5 min, the same PIN keypad and 3-wrong lock | `auto/run.py offer`, `auto/offers.py` |
| 4 | **Place** uses the existing path unchanged: STOP file, panel valid, cell One-click, book lock, fresh CoinDCX read (flat, no order), **every gate again at the live price** plus the still-live gate, intent `sending` fsynced before the order, read-back, SL at the **current** SL, else exit at once | `auto/execute.place` (only `SKIP_ON_PLACE` handling changes) |
| 5 | **Size** from the late price to the signal's SL (the current SL for trailing rules), same money risk, so the quantity is smaller; the signal's own TP; R:R below the panel minimum → refused; quantity ≤ max qty | `auto/gates.plan` |
| 6 | **Hand-over**: trailing rules arm the rule trail (`arm_rule_trail`), fixed-target rules get the TP | existing |
| 7 | **Record**: journal `opened_by: one_click`, reason code `late_entry` + minutes late + R late; compared as its own track so it never mixes with on-time One-click (doc 101 §5) | `decisions`, tracker |
| 8 | **FVG**: a missed limit offer can be re-placed as the same resting limit at the strategy's price (nothing worse than tested) | `auto/execute` limit path |
| 9 | **Tests** with the fake exchange: offer expired → late offer → each §2 check failing → refused; double tap → one order; restart after `sending` → no resend | `tests/test_sentinel_auto_*.py` |

Safety that stays as it is: `/stop`, panel Stop and the T40 STOP file block a late Place too; master OFF blocks it;
Place works with master DRY only because the PIN is the approval (doc 99 §15); Auto modes stay locked.

## 5 · Owner decisions before a build

- **D1** Allow one late chance per setup key (changes the "one key one chance" rule of doc 99 §3)?
- **D2** The late chase limit: the panel's `chase_r` (0.3 R) or a separate, tighter late limit? (alert-threshold
  change: owner's call)
- **D3** Show `↻ Take it late` automatically on every expired card, or only on request (a Telegram `/late` list of
  setups still live)?
- **D4** For the hand path today: tighten the Place SL match from 1 R to the chase limit?
