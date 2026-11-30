# Deep grid — 380 entries (A 219, B 161), 2004 exits × 7 filters = 14028 combinations (each entry scored on its own)

## Do results on A predict B? (rank correlation over all combinations, by net R per trade)
- none: exits ranked on A vs B, Spearman = +0.78
- prior_run>=1ATR: exits ranked on A vs B, Spearman = +0.59
- prior_run>=0.5ATR: exits ranked on A vs B, Spearman = +0.65
- ema_gap>=0.5ATR: exits ranked on A vs B, Spearman = +0.55
- prior>=0.5 & gap>=0.5: exits ranked on A vs B, Spearman = +0.63
- risk>=4xcost: exits ranked on A vs B, Spearman = +0.71
- IST 05-15h: exits ranked on A vs B, Spearman = +0.56
- everything together: Spearman = +0.18

## Pick the best on one half, test it on the other (min 40 trades in each half)

**Top 10 by net R/trade on A → their result on B**

| filter | exit | n A | R/tr A | PF A | n B | R/tr B | PF B | net B |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| IST 05-15h | tgt=4 be=- trail=- half=- tstop=- | 100 | +0.435 | 1.625 | 69 | +0.196 | 1.433 | +7.60 |
| prior>=0.5 & gap>=0.5 | tgt=5 be=- trail=- half=- tstop=- | 79 | +0.424 | 1.859 | 68 | +0.341 | 1.159 | +3.05 |
| ema_gap>=0.5ATR | tgt=4 be=- trail=- half=- tstop=- | 111 | +0.416 | 1.719 | 99 | +0.139 | 1.039 | +1.02 |
| ema_gap>=0.5ATR | tgt=5 be=- trail=- half=- tstop=- | 111 | +0.398 | 1.749 | 99 | +0.042 | 0.914 | -2.41 |
| IST 05-15h | tgt=4 be=- trail=- half=- tstop=240 | 100 | +0.391 | 1.787 | 69 | +0.135 | 1.113 | +1.76 |
| ema_gap>=0.5ATR | tgt=5 be=2 trail=- half=- tstop=- | 111 | +0.386 | 1.856 | 99 | +0.068 | 0.988 | -0.27 |
| ema_gap>=0.5ATR | tgt=none be=- trail=best-1.5R@3 half=- tstop=- | 111 | +0.385 | 1.807 | 99 | +0.124 | 1.041 | +1.00 |
| IST 05-15h | tgt=3 be=- trail=- half=- tstop=- | 100 | +0.381 | 1.867 | 69 | +0.046 | 1.25 | +4.21 |
| ema_gap>=0.5ATR | tgt=5 be=- trail=best-1.5R@3 half=- tstop=- | 111 | +0.366 | 1.858 | 99 | +0.146 | 1.059 | +1.45 |
| prior>=0.5 & gap>=0.5 | tgt=4 be=- trail=- half=- tstop=- | 79 | +0.360 | 1.642 | 68 | +0.380 | 1.26 | +4.76 |

**Top 10 by net R/trade on B → their result on A**

| filter | exit | n B | R/tr B | PF B | n A | R/tr A | PF A | net A |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| prior_run>=1ATR | tgt=none be=- trail=- half=- tstop=- | 82 | +0.512 | 0.822 | 117 | -0.018 | 1.613 | +23.42 |
| prior_run>=1ATR | tgt=5 be=- trail=- half=- tstop=- | 82 | +0.457 | 1.282 | 117 | +0.278 | 1.917 | +30.44 |
| prior_run>=1ATR | tgt=4 be=- trail=- half=- tstop=- | 82 | +0.419 | 1.303 | 117 | +0.317 | 1.833 | +26.23 |
| prior_run>=0.5ATR | tgt=4 be=- trail=- half=- tstop=- | 99 | +0.404 | 1.385 | 149 | +0.332 | 1.753 | +29.83 |
| prior>=0.5 & gap>=0.5 | tgt=4 be=- trail=- half=- tstop=- | 68 | +0.380 | 1.26 | 79 | +0.360 | 1.642 | +12.49 |
| prior_run>=0.5ATR | tgt=none be=- trail=- half=- tstop=- | 99 | +0.371 | 0.826 | 149 | -0.319 | 1.23 | +11.76 |
| prior_run>=1ATR | tgt=5 be=2 trail=- half=- tstop=- | 82 | +0.370 | 1.207 | 117 | +0.296 | 2.081 | +29.74 |
| prior_run>=0.5ATR | tgt=5 be=- trail=- half=- tstop=- | 99 | +0.367 | 1.26 | 149 | +0.208 | 1.704 | +30.06 |
| prior_run>=0.5ATR | tgt=5 be=- trail=- half=- tstop=240 | 99 | +0.352 | 1.303 | 149 | +0.113 | 1.532 | +18.87 |
| prior>=0.5 & gap>=0.5 | tgt=5 be=- trail=- half=- tstop=- | 68 | +0.341 | 1.159 | 79 | +0.424 | 1.859 | +17.23 |

## Positive on both halves and without the best 3: 1447 of 14028 combinations
- none: 291 of 2004 exits positive on both halves; median R/trade A -0.059, B -0.018
- prior_run>=1ATR: 416 of 2004 exits positive on both halves; median R/trade A -0.030, B -0.024
- prior_run>=0.5ATR: 743 of 2004 exits positive on both halves; median R/trade A -0.009, B +0.013
- ema_gap>=0.5ATR: 338 of 2004 exits positive on both halves; median R/trade A +0.077, B -0.056
- prior>=0.5 & gap>=0.5: 437 of 2004 exits positive on both halves; median R/trade A -0.011, B -0.037
- risk>=4xcost: 247 of 2004 exits positive on both halves; median R/trade A -0.060, B -0.022
- IST 05-15h: 151 of 2004 exits positive on both halves; median R/trade A +0.071, B -0.107

**Best 15 by the weaker half (min of R/trade on A and B)**

| filter | exit | n A | R/tr A | PF A | n B | R/tr B | PF B | net all | without best 3 |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| prior>=0.5 & gap>=0.5 | tgt=4 be=- trail=- half=- tstop=- | 79 | +0.360 | 1.642 | 68 | +0.380 | 1.26 | +17.25 | +7.19 |
| prior>=0.5 & gap>=0.5 | tgt=5 be=- trail=- half=- tstop=- | 79 | +0.424 | 1.859 | 68 | +0.341 | 1.159 | +20.28 | +8.55 |
| prior_run>=0.5ATR | tgt=4 be=- trail=- half=- tstop=- | 149 | +0.332 | 1.753 | 99 | +0.404 | 1.385 | +40.36 | +26.05 |
| prior>=0.5 & gap>=0.5 | tgt=5 be=2 trail=- half=- tstop=- | 79 | +0.355 | 1.85 | 68 | +0.321 | 1.219 | +18.42 | +6.69 |
| prior_run>=1ATR | tgt=4 be=- trail=- half=- tstop=- | 117 | +0.317 | 1.833 | 82 | +0.419 | 1.303 | +33.26 | +18.94 |
| prior_run>=1ATR | tgt=5 be=2 trail=- half=- tstop=- | 117 | +0.296 | 2.081 | 82 | +0.370 | 1.207 | +34.13 | +16.21 |
| prior>=0.5 & gap>=0.5 | tgt=none be=- trail=best-1.5R@3 half=- tstop=- | 79 | +0.285 | 1.72 | 68 | +0.290 | 1.169 | +16.08 | +5.45 |
| prior_run>=1ATR | tgt=5 be=- trail=- half=- tstop=- | 117 | +0.278 | 1.917 | 82 | +0.457 | 1.282 | +37.22 | +19.29 |
| prior_run>=1ATR | tgt=4 be=2 trail=- half=- tstop=- | 117 | +0.270 | 1.86 | 82 | +0.297 | 1.22 | +28.14 | +13.82 |
| prior>=0.5 & gap>=0.5 | tgt=4 be=- trail=- half=- tstop=240 | 79 | +0.264 | 1.338 | 68 | +0.263 | 1.06 | +7.17 | +1.97 |
| prior>=0.5 & gap>=0.5 | tgt=5 be=- trail=best-1.5R@3 half=- tstop=- | 79 | +0.262 | 1.723 | 68 | +0.322 | 1.194 | +16.58 | +4.85 |
| prior_run>=0.5ATR | tgt=4 be=2 trail=- half=- tstop=- | 149 | +0.256 | 1.757 | 99 | +0.333 | 1.394 | +35.41 | +21.10 |
| prior_run>=1ATR | tgt=5 be=2 trail=best-1.5R@3 half=- tstop=- | 117 | +0.254 | 1.904 | 82 | +0.269 | 1.16 | +27.68 | +13.10 |
| prior_run>=0.5ATR | tgt=4 be=- trail=- half=- tstop=240 | 149 | +0.254 | 1.582 | 99 | +0.308 | 1.27 | +26.16 | +13.09 |
| prior>=0.5 & gap>=0.5 | tgt=4 be=2 trail=- half=- tstop=- | 79 | +0.241 | 1.551 | 68 | +0.291 | 1.256 | +13.73 | +3.67 |

## Each exit factor on its own (filter none; average over all other settings), R per trade A / B
- **target** — 1: -0.146 / -0.094 · 1.5: -0.122 / -0.062 · 2: -0.091 / -0.060 · 2.5: -0.061 / -0.037 · 3: -0.040 / -0.018 · 4: -0.022 / +0.013 · 5: -0.057 / +0.010 · 0: -0.056 / -0.008
- **break-even** — 0: -0.042 / -0.007 · 1: -0.064 / -0.023 · 1.5: -0.061 / -0.015 · 2: -0.038 / +0.000
- **trail** — -: -0.068 / -0.036 · 5M@1: -0.061 / -0.015 · 5M@1.5: -0.050 / -0.010 · best-1@1.5: -0.077 / -0.012 · 5M@2: -0.031 / -0.004 · best-1@2: -0.050 / +0.004 · best-1.5@2: -0.035 / -0.017 · best-1.5@3: -0.016 / +0.011
- **half booking** — 0: -0.013 / +0.018 · 1: -0.079 / -0.038 · 1.5: -0.063 / -0.016
- **time stop** — 0: -0.018 / +0.019 · 60: -0.076 / -0.059 · 120: -0.073 / -0.026 · 240: -0.040 / +0.019

## Filters at fixed exits (R per trade, n) A / B
| filter | 2R: A | 2R: B | 3R: A | 3R: B | 4R: A | 4R: B |
|---|---|---|---|---|---|---|
| none | +0.042 (219) | +0.023 (161) | +0.164 (219) | +0.123 (161) | +0.243 (219) | +0.162 (161) |
| prior_run>=1ATR | +0.145 (117) | +0.012 (82) | +0.262 (117) | +0.207 (82) | +0.317 (117) | +0.419 (82) |
| prior_run>=0.5ATR | +0.103 (149) | +0.057 (99) | +0.222 (149) | +0.178 (99) | +0.332 (149) | +0.404 (99) |
| ema_gap>=0.5ATR | +0.163 (111) | +0.014 (99) | +0.350 (111) | +0.126 (99) | +0.416 (111) | +0.139 (99) |
| prior>=0.5 & gap>=0.5 | +0.056 (79) | +0.037 (68) | +0.254 (79) | +0.198 (68) | +0.360 (79) | +0.380 (68) |
| risk>=4xcost | +0.076 (186) | +0.020 (135) | +0.214 (186) | +0.079 (135) | +0.280 (186) | +0.118 (135) |
| IST 05-15h | +0.171 (100) | -0.085 (69) | +0.381 (100) | +0.046 (69) | +0.435 (100) | +0.196 (69) |