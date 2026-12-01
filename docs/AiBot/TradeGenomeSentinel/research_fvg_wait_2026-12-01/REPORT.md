# FVG after CHoCH: how long should a pending limit wait? — result (1 Dec 2026, EXPLORATORY)

Live engine `book()` (all-session, every signal its own trade), crude + natural gas, 1 Apr → 30 Nov 2026: 750 closed
fills. Scripts `wait_study.py`, `void_rules.py`; `results/fills.json`, `void_rules.md`.

Median wait from limit placed to fill: 11 min (quartiles 3 / 38 min). In 117 of 750 fills (16 %) price had already
touched the 1R target before coming back to fill the limit.

| Extra void rule | Removed fills: net R (crude A / B · natgas A / B) | Same sign in all 4? | Result after (crude · natgas, all) |
|---|---|---|---|
| none (live rule) | — | — | −23.2R · +0.2R |
| **1R target touched before the fill** | **−8.5 / −3.3 · −1.8 / −1.6** | **yes, all losing** | −11.4R · +3.5R |
| price went ≥ 0.5R away before the fill | −15.2 / −4.6 · −2.8 / −2.2 | yes, all losing | −3.4R · +5.2R |
| price went ≥ 0.75R away before the fill | −13.2 / −6.5 · −6.3 / +3.7 | no | −3.5R · +2.8R |
| not filled within 15 / 30 / 60 / 120 / 240 min | natgas removes winners (+5.8, +2.9, +5.9) | no | mixed |

**Read:** the owner's price-action rule is right and holds in every cell: once price has run to the target (or even
half a risk away) without coming back, the setup is finished — a later fill is a losing trade on average. Waiting by
time is not the answer (it removes good natural-gas fills). Note: crude all-session rule A still loses overall
(−11.4R after the void) — the card's warning about trading outside 18:00–23:00 IST stands.

## Owner, 1 Dec: "what if it moves towards the SL — should we continue to wait?"

A buy limit sits between price and the SL, so a move toward the SL **fills the limit first**; there is no "waiting"
case. Two checks on the 750 fills (`scripts/toward_sl.py`, `results/toward_sl.json`):

1. **Speed of the fall into the limit** (15 min before the fill, in thirds): no pattern that holds in both halves
   and both markets (e.g. crude "fast" −8.6R / −8.4R, but natgas "fast" +0.9R / +0.7R; "medium" best in 3 of 4).
2. **Exit early on a 3M close beyond the FVG's far edge** (within 1, 2 or 3 3M candles of the fill) instead of
   holding to the SL: **worse in all 12 cells** (e.g. N = 1: −5.9, −0.9, −6.6, −24.6R). Many of those trades still
   go on to win (natgas Aug–Nov: 38 of 69).

**Read:** once filled, hold to the structure SL — cutting early loses more than it saves (same lesson as the
crude management study). The only void that helps is before the fill: **target touched first**.
