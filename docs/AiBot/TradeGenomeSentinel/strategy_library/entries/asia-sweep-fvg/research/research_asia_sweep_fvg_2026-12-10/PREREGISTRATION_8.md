# Asia sweep FVG · pre-registration 8: a level worth sweeping (idea from the data, 11 Dec 2026)

Data map (`scripts/daymap.py`, `results/daymap.json`): the 16–20 NY box is broken in 98 % of Asia sessions, price comes
back inside it 93–96 % of the time, and the other side is reached on 40–60 % of days — on gold and silver, in both
periods. Breaking that box is the session's normal range, not a liquidity grab, so a "sweep" of it carries no
information. The prior New York day's high or low (18:00 → 17:00 NY) is taken in 20–24 NY on only 38 % (learning) /
51 % (later) of sessions: a rarer level, where a sweep can mean something.

## Rule P: rule 0.1 with the prior NY day's high / low as the level (sell above the high, buy below the low)
Cells (8): entry edge / middle × BE lock +0.1R / none × window 20–24 / 20–02 NY. TP 3R. Everything else as 0.1.
Candidate line as PREREGISTRATION_7 (≥ 25 dev trades, PF ≥ 1.3, both halves, without best 3, ≥ 90 % random, ≥ 70 %
neighbours). Up to 2 chosen, then one look: gold 24 Jun – 10 Nov net > 0 & PF ≥ 1.1; silver net > 0.

## Result
Development: all 8 cells positive in both halves (best: middle + BE lock + window to 02:00, 23 trades +18.7R PF 3.34,
beats 97 % of random) but every cell had < 25 trades, so by the line above none was chosen. Exploratory look at all 8
cells afterwards (not a pass/fail): gold 24 Jun – 10 Nov −4.8R to −14.6R (beats 4–26 % of random), silver −7.1R to
−12.6R. The same flip as every reading: works Feb–Jun, fails Jul–Nov.
