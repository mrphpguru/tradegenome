# Asia sweep FVG · pre-registration 3: every variant (owner 11 Dec 2026)

Owner, 11 Dec 2026 11:37 IST: "Do research on different variants… try all different possibilities… end to end, avoid
redo." Written before any variant below was run. 0.1 and 0.2 results stand (REPORT.md).

## The grid (7,776 cells, all on gold development 19 Feb – 24 Jun 2026 only)

| Part | Choices |
|---|---|
| Box | A 16:00–20:00 NY without the 17–18 break (as written) · B the last 4 open hours, 15:00–20:00 without the break · C 18:00–20:00 (Globex open to Asia) |
| Window | 20:00–24:00 (as written) · 20:00–02:00. Time exit = window end + 4 h |
| Swing size | fractal 2 · 3 candles each side |
| FVG | leg: any gap from the sweep extreme to the candle after the shift (as written) · shift: the gap's middle candle is the shift candle itself (the FVG is made by the MSS move) |
| Trend filter | none · sell only below / buy only above the 15M EMA 200 (last closed 15M candle at the fill) |
| Entry | near edge · middle · far edge of the FVG |
| Fill window | 3 · 5 · 10 min |
| Minimum stop | none · 3 × round-trip cost · 6 × round-trip cost |
| Target | 2R · 3R · 4R |
| Break-even at 1R | on · off |

Everything else as rule 0.1 (SL sweep extreme + 0.10, fees 0.01 % a fill, 0.10 slippage on stops/time exits, one trade
a day, conservative same-candle order).

## Choosing (development only)

A cell is a **candidate** when all hold: ≥ 40 trades, net R > 0 after costs, PF ≥ 1.3, both halves of development
positive, positive without its best 3 days, beats ≥ 90 % of same-risk coin flips (2,000 runs), and **not an island**:
at least 70 % of its one-step neighbours (each part changed by one choice) are net positive.
At most the **3 best candidates** by development net R, from different families (box × FVG × trend), go forward.

## Confirming (one look each, after the candidates are written into RESULTS_3.md)

- Gold out-of-sample 24 Jun – 10 Nov 2026 (validation + holdout; note: seen once before by rule 0.2, never by these cells): net R > 0 and PF ≥ 1.1.
- Silver all data 19 Feb – 10 Nov (rule unchanged, silver ticks): net R > 0.
- The T40's newest month (11 Nov – 10 Dec, not in this session's archive) stays unseen: it is the forward check on the T40.

Pass both → build it into Sentinel on paper (doc 81 §4, owner said "paper and live", 11 Dec). Fail → report; owner
chooses archive or delete. No more grids after this one (lesson 5: each extra search makes a pass more likely luck).
