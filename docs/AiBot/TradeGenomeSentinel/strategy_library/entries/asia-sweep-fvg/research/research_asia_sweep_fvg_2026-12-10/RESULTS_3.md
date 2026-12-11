# Asia sweep FVG · grid results (PREREGISTRATION_3), written before the confirm look

Gold development 19 Feb – 24 Jun 2026, 7,776 cells (`results/grid_dev.json`, `scripts/grid.py choose`).

- 5,818 of 7,776 cells (75 %) are net positive in development, so development was a kind period for this idea (the rule
  as written was +4.3R there and −11.5R on all data). Expect most of this to fade.
- 626 cells pass the line before the random control; 327 also beat ≥ 90 % of coin flips.
- Average net R by part: FVG in the leg +7.2 vs made by the shift candle +2.9; entry middle +7.9 / edge +5.9 / far +1.3;
  target 4R +7.3 / 3R +6.1 / 2R +1.7; break-even off +6.4 vs on +3.7; trend filter +5.7 vs none +4.4; minimum stop 6× cost +2.5.

## Chosen for the one confirm look (best development net R, different box × FVG × trend families)

| # | Box | Window | Swing | FVG | Trend | Entry | Wait | Min stop | TP | BE | Dev trades | Dev net R | PF | Beats random |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | C 18–20 | 20–24 | 2 | leg | no | far | 3 | none | 4R | off | 67 | +41.9 | 1.93 | 99.7 % |
| 2 | C 18–20 | 20–24 | 2 | shift | no | far | 3 | none | 4R | off | 58 | +34.6 | 1.85 | 99.0 % |
| 3 | B 15–20 | 20–02 | 3 | leg | no | middle | 5 | none | 4R | off | 59 | +33.6 | 1.89 | 97.5 % |

## Confirm look (one look, `results/grid_confirm.json`): ALL 3 FAIL

| # | Gold 24 Jun – 10 Nov | Silver 19 Feb – 10 Nov |
|---|---|---|
| 1 | 82 trades · −14.2R · PF 0.82 · beats 17 % of random | 144 · −11.4R · PF 0.91 |
| 2 | 74 · −21.4R · PF 0.73 · 15 % | 117 · +4.1R · PF 1.04 |
| 3 | 73 · −21.7R · PF 0.69 · 6 % | 120 · −22.4R · PF 0.77 |

## Descriptive, after the fail (`results/grid_oos_descriptive.json`, `scripts/oos_all.py`)

All 7,776 cells on the unseen gold months: only **840 (11 %)** are net positive (75 % were in development), and the
rank agreement between development and the unseen months is **−0.06** (zero: a cell's development result says
nothing about its future). The best unseen-month cells were mediocre or negative in development. This is noise, not a
variant waiting to be found (lesson 6). Verdict: **no variant of sweep → 1M shift → FVG has an edge on gold here.**
