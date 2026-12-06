# RSI 52/32 NIFTY · stop when the sold option doubles + "no trade after 3:15 PM" (6 Dec 2026)

Owner 6 Dec 2026 20:33 IST. Pre-registration: `PREREGISTRATION.md` (committed before any result). Script:
`scripts/sl.py` (the 0.1 backtest + the owner's real Kotak charges; 0.1 reproduces +685.2, 173 trades). Run log:
`results/run.log`. Points per lot after charges and slippage; ₹ = × 65.

| variant | trades | all | ₹ all | 2021–24 | 2025–26 | 2026 alone | win % | deepest fall | without best 3 | stops hit |
|---|---|---|---|---|---|---|---|---|---|---|
| 0.1 (on paper) | 173 | +685.2 | +44,538 | +846.8 | −161.6 | −574.2 | 48.0 | −1,240 | −12.9 | — |
| V1 stop 2× | 173 | +685.2 | +44,538 | +846.8 | −161.6 | −574.2 | 48.0 | −1,240 | −12.9 | **0** |
| stop 1.5× (neighbour) | 175 | +639.0 | +41,535 | +765.2 | −126.1 | −538.7 | 47.4 | −1,240 | −59.0 | 3 |
| stop 2.5× (neighbour) | 173 | +685.2 | +44,538 | +846.8 | −161.6 | −574.2 | 48.0 | −1,240 | −12.9 | 0 |
| V2 no 3:15 PM, 2025–26 | 171 | +735.7 | +47,821 | +846.8 | −111.1 | −476.1 | 48.5 | −1,240 | +37.6 | — |
| V2 in every year (comparison) | 171 | +687.5 | +44,688 | +798.6 | −111.1 | −476.1 | 48.5 | −1,240 | −10.6 | — |
| V3 = stop 2× + no 3:15 | 171 | +735.7 | +47,821 | +846.8 | −111.1 | −476.1 | 48.5 | −1,240 | +37.6 | 0 |

## What it says
1. **The 2× stop never triggers at a day's close.** In 5 years the sold option closed at ≥ 2× its entry 7 times (trades
   17, 34, 78, 79, 83, 112, 142 — e.g. 4 Jun 2024, election result: 454.75 → 1,116.80), and every one of those days was
   also the RSI exit day: the trade was closed at that close anyway. With closing prices, V1 = 0.1 exactly.
2. **A real (intraday) stop would act earlier on those 7 crash days.** Best case, filled exactly at 2×: +434 pts
   (₹28,236) saved, 207 of it on 4 Jun 2024. This is an upper bound: the hedge would also be sold earlier (it gains on
   those days), a gap can fill worse than 2×, and intraday spikes to 2× that recover by the close (not visible in
   closing prices) would stop trades that 0.1 kept. Quarterly options have no intraday price history here, so the real
   effect cannot be measured — only forward paper / a live stop can show it.
3. **1.5× is worse** (3 stops, −46 pts): it cuts trades that recover.
4. **"No trade after 3:15 PM" in 2025–26 changes 2 trades and adds +50 pts** (2025–26 −162 → −111; 2026 −574 → −476).
   Applied to every year it costs −48 pts in 2021–24 — so the 2025–26 gain is 2 trades of chance, not an edge. It is
   still the right *practical* rule for 2025–26 (NSE options closed at 15:30 then); from 7 Dec 2026 they trade to 15:45.

## Honest limits
Closing prices only (no intraday quarterly prices); all of 2021–26 already seen; 2 trades are not a sample.

## Recommendation
- The stop changes nothing in the backtest; as **risk protection** a real 2× stop is reasonable on paper/live (it would
  have cut the 4 Jun 2024 loss), but its benefit cannot be proven from history.
- "No trade after 3:15" is how the paper engine already works in practice (it acts only 09:15–15:45 from 7 Dec 2026).
- 0.1 stays on paper unchanged unless the owner says otherwise.
