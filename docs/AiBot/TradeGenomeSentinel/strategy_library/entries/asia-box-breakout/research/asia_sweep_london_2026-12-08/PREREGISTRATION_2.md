# Step 2 · London breakout of the Asia box — pre-registration (2026-12-08)

Written and committed **before any breakout result was read**. Same branch, folder and data rules as
`PREREGISTRATION.md`. Research only; nothing touches Sentinel.

Owner, 8 Dec 2026, after step 1 failed and the daily map (`results/daymap.html`): "why hurry to delete … make a
strategy we can relate to every day"; "yes, now we are data analyst and tester; data has all the answers."

**Honesty note.** The daily map was drawn on gold's **development** data with hindsight (44 of 90 days were breakout
runs, median ~4.7 ATR beyond the box; dips back inside before the run ~0.6 ATR; 6 fake-outs). This rule is shaped by
that map, so **gold development results are in-sample** and cannot prove anything alone. The deciding evidence is
gold **validation** (24 Jun → 17 Aug, never looked at for this idea) and the **other markets**, then the sealed holdout.

## 1 · The rule family (buy; sell is the mirror)

Same box, ATR, EMA, days and costs as step 1. Times on the London clock.

1. **Asia box:** 00:00 → **B** ∈ {06:00, 07:00}. Break level = box high + 0.1 × ATR (buy), box low − 0.1 × ATR (sell).
2. **Window:** entries from B to 10:00 (K3 fills to 11:00). One trade a day: the first side to give an entry.
3. **Entry K:**
   - **K1 · stop order:** buy when a minute's high reaches the break level; fill at the level (or the minute's open if
     it opened above) + slippage.
   - **K2 · 5M close:** the first 5M close above the break level; buy at the next minute's open.
   - **K3 · retest:** after the K1 trigger, a buy limit at the box high; fills at the first minute whose low reaches it
     (at the box high or the open if lower). Cancelled at 11:00 or if the box low's break level trades first.
4. **Stop S** (from the box edge, inside the box): **S1** box high − 1.0 × ATR · **S2** − 1.5 × ATR · **S3** − 2.0 × ATR.
   R = entry − stop. No trade if R > 3 × ATR.
5. **Exit X:** **X1** 2R · **X2** 3R · **X3** one box width beyond the box high · **X4** no target (time exit only).
6. **Time exit:** 16:00 London, whatever is left.
7. **Filter F:** F0 none · F1 with the 15M EMA200 at entry · F2 with yesterday's London day.
8. Fills, same-minute rule and costs as step 1 §1.9 (stop entries and stops pay slippage; limit entries and targets do
   not).

**Grid:** 2 × 3 × 3 × 4 × 3 = **216 variants**. **Primary (named now):** 07:00 · K1 · S1 · X2 (3R) · F1.

## 2 · Measures and random control

As step 1 §3–4 (same-entry coin-flip side, same stop and target distances, 500 seeds; plain and selection-adjusted
bars over the 216).

## 3 · Pass line

**A · Gold development (in-sample; a gate, not proof),** the primary or the best variant: ≥ 40 trades; profit factor
≥ 1.30; beats the random bar (plain for the primary, selection-adjusted otherwise); both halves positive; net > 0
without the best 3; not an island (the other box end and the neighbouring stop sizes have profit factor > 1.0).

**B · Gold validation (one look, at most 3 finalists from A):** profit factor > 1.1 and net positive.

**C · Replication (development periods, sealed never read):** profit factor > 1.0 and average R > 0 on at least **3 of
the 5** other markets with ≥ 20 trades (stricter than step 1: a breakout rule can ride any trending period).

**D · Holdout** one-shot with the owner's yes → paper. Anything less = no edge on this idea; the owner decides what
next (no deletion without the owner's word).

## 4 · Not done

No search beyond the 216. Any new idea is step 3 with its own pre-registration.
