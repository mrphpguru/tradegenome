# Deep paths — 380 v0.2 entries (every setup, overlaps included), crude 1 Apr → 27 Nov
2R target: 151 won, 228 lost, 1 open at 24 h.
Losers: **49 had been ≥ +1R** (21 %), 53 reached +0.5…1R, 126 never reached +0.5R (clean losers).

## How far trades go before the stop (all entries)
| Level | Reached before stop | Expected R if this were the target (before fees) |
|---|---:|---:|
| +0.5R | 66.8 % | +0.003 |
| +1.0R | 52.9 % | +0.058 |
| +1.5R | 43.9 % | +0.099 |
| +2.0R | 39.7 % | +0.192 |
| +2.5R | 35.5 % | +0.243 |
| +3.0R | 32.4 % | +0.295 |
| +4.0R | 26.8 % | +0.342 |
| +5.0R | 19.7 % | +0.184 |

Median round-trip cost = 0.138 R a trade.

## Converted losers (≥ +1R, then stopped) vs clean losers vs winners — medians
| | Winners | Converted ≥ +1R | +0.5…1R then stopped | Clean losers |
|---|---:|---:|---:|---:|
| Trades | 151 | 49 | 53 | 126 |
| mfe_r | 4.96 | 1.38 | 0.67 | 0.18 |
| t_mfe_min | 230.00 | 31.00 | 7.00 | 1.00 |
| stopped_after_min | 325.50 | 74.00 | 27.00 | 14.00 |
| t_1.0 | 23.00 | 25.00 | – | – |
| mae_before_mfe_r | -0.46 | -0.40 | -0.39 | -0.28 |
| risk_atr | 1.48 | 1.61 | 1.22 | 1.30 |
| risk_r_cost | 7.48 | 7.54 | 7.25 | 6.69 |
| c0_body_atr | 0.88 | 0.87 | 0.74 | 0.75 |
| c0_close_e20_atr | 0.56 | 0.53 | 0.45 | 0.48 |
| c0_close_e50_atr | 1.32 | 1.16 | 1.20 | 1.13 |
| e50_slope_atr | 0.09 | 0.07 | 0.09 | 0.07 |
| e20_e50_gap_atr | 0.66 | 0.47 | 0.64 | 0.52 |
| prior_run_atr | 1.31 | 0.79 | 1.24 | 0.84 |
| atr_pct | 0.23 | 0.22 | 0.28 | 0.23 |
| bars_c0_to_entry | 2.00 | 3.00 | 3.00 | 3.00 |
| hour_ist | 11.00 | 14.00 | 12.00 | 14.00 |

## Converted losers: how high they went before turning
| Best move before the stop | Losers |
|---|---:|
| +1…1.25R | 14 |
| +1.25…1.5R | 19 |
| +1.5…1.75R | 6 |
| +1.75…2.0R | 9 |

## Time: when does the move come?
| Minutes to +1R | Winners (2R) | Converted losers |
|---|---:|---:|
| 0–15 | 54 | 16 |
| 15–30 | 33 | 12 |
| 30–60 | 34 | 9 |
| 60–120 | 17 | 8 |
| 120–1440 | 13 | 4 |

## Session and fold
| | Winners | Converted | Clean losers | Win share |
|---|---:|---:|---:|---:|
| asia | 55 | 14 | 36 | 46 % |
| ldn_ny | 25 | 11 | 26 | 35 % |
| london | 29 | 12 | 31 | 34 % |
| newyork | 30 | 9 | 27 | 38 % |
| off | 12 | 3 | 6 | 50 % |
| A | 87 | 25 | 71 | 40 % |
| B | 64 | 24 | 55 | 40 % |