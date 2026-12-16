# 109 · Take a missed setup late (plan, no code)

**Status:** plan written 10 Dec 2026 (owner: "I got an entry message in crude and natural gas that I did not take.
After seeing the crude story I want to take that trade. How to reactivate and take the trade as it is still live
according to the strategy? Plan, tell me how"). **BUILT 10 Dec 2026 on branch `claude/project-thread-001g91` (owner: D1–D4 "ok"), deployed 10 Dec 20:07 IST (merge 4640001c), late take without chase limit + size cut at the PIN deployed 20:17 IST (50e81efb): §6.**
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

## 5 · Owner decisions (answered 10 Dec 2026)

- **D1 yes:** one late chance per setup and wallet (decision key `<setup key>|late`), beside doc 99's one on-time chance.
- **D2 yes, then reversed 10 Dec 20:13 IST (owner):** no chase limit on a late take; the trader decides from the card's numbers.
- **D3 yes:** `↻ Take it late` shows by itself on a card whose market ▶ Place expired unused; a reply "take" works too.
- **D4 yes:** Place SL (hand entry) no longer matches a setup when the entry is more than 0.3 R worse than the rule's
  (`protect.core.HAND_CHASE_R`); a better entry within 1 R still matches.
- Reward : risk at the late price is **not** checked: automation runs as tested and R:R is one of the as-tested-off
  gates (doc 99 §16); the card shows the SL loss and TP gain at the late size.

## 6 · Built (10 Dec 2026, not deployed)

| Part | Where |
|---|---|
| `protect.core.setups` carries the strategy trade's `status` and current SL `stop_now` (trail / moved SL) | `protect/core.py` |
| Gate `setup still live` (status open, price short of SL / target, before its time exit) + `late_facts` (min, R late) | `auto/gates.py` |
| The ask: `lt|<ready row id>` button or a reply matching `approve.TAKE_RE` ("take", "take now", "take trade now" …) drops `storage/bot-sentinel/auto/late/<…>.json`; the trade bot never decides | `auto/approve.py`, `auto/offers.py`, `decisions/__main__.py` |
| The auto job (after a clean reconcile): STOP / OFF / not automated / limit entry / setup gone → a short reply under the card; per One-click wallet: Place still open, already taken, already late → said; else `decide(late=True)`: every gate except "signal fresh", plus still-live; size, margin and IOC cap from the live price; the record keeps the strategy's entry + `late` {price, min, r} | `auto/run.py late_all / late_one / decide` |
| At your PIN: the setup again (gone, SL moved, trade closed, past SL/target → refused), then the normal Place path | `auto/run.py late_gone`, `auto/execute.place` |
| Card: `↻ LATE n min · x R past the entry · 💰 …`, `▶ Full late …` buttons, `↻ Take it late` button | `auto/card.py` |
| Decision record: Took with `source: one_click_late` | `auto/run.py _took` |
| **Owner 10 Dec 20:13 IST ("fully trader decision … no too much restriction … just give what we lose and profit now, how much the market moved from the entry")**: a late offer skips the **chasing** gate (`run.LATE_SKIPS`, also at the PIN); the card and the PIN box show price, points + R from the entry, SL loss and TP gain at the late size (`card.late_note`). Never refused for price at the PIN: if price ran further from the SL since sizing, the quantity is **cut** so a hit SL still loses what the card showed, never raised (`execute.late_resize`; replaces the 10 % refusal of 17884d8d, codex P1 on PR 2) | `auto/run.py`, `auto/card.py`, `auto/approve.py`, `auto/execute.py` |
| Tests (10) | `tests/test_sentinel_auto_late.py` |

Not built: FVG (limit) late re-place; the journal / tracker split of late trades as their own track (doc 101 §5 reason
code `late_entry` is in the decision log and the Took record only). Deploy = restart `auto` and `decisions` (memory
`deploy-procedure`); owner's yes first.
