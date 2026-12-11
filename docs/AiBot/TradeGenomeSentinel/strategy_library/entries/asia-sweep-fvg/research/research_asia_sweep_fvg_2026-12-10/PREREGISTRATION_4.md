# Asia sweep FVG · pre-registration 4: the MTF bias as a filter or a confirmation (owner 11 Dec 2026)

Owner, 11 Dec 2026 12:23 IST: "Add bias as filter or confirmation." Written before any bias result was read.

## The bias

Sentinel's own **bias-0.1** (`setups/stage_a_bias.py` DEFAULT: 4H, 1H, 30M, 15M regime-0.3 labels, strict majority →
long / short / WAIT), at the open of the fill minute (rows closed at or before it). The regime rows are rebuilt with
Sentinel's own code (`observer_mtf.all_series` + `facts/regime.py`, REGIME_03) from the repo's CoinDCX 1M archive.
Parity with the stored chart cache (`storage/bot-sentinel/observer/0c6c9a4616ea`, to 9 Oct): 15M 100 %, 30M 99.9 %,
1H 99.5 %, 4H 99.0 % of rows have the same label.

## Two uses (applied to each setup BEFORE the day's one trade is chosen, so a skipped setup lets a later one trade)

- **Filter:** skip a setup whose side is **against** the bias (WAIT and with are kept).
- **Confirmation:** take a setup only when the bias is **with** its side (WAIT and against are skipped).

## Rules tested (15 cells: 5 rules × none / filter / confirmation)

0.1 as written · 0.2 (FVG middle, no BE) · grid candidates 1, 2, 3 (RESULTS_3.md).

## Pass line (all must hold for a cell)

1. Gold development 19 Feb – 24 Jun: net R > 0, PF ≥ 1.2.
2. Gold 24 Jun – 10 Nov: net R > 0, PF ≥ 1.2, at least 20 trades.
3. Gold all: beats ≥ 90 % of same-risk coin flips.
4. Silver 19 Feb – 10 Nov (its own bias, rule unchanged): net R > 0.

Note: gold 24 Jun – 10 Nov has been read by earlier steps of this study (never with the bias), so a pass here is weaker
than a sealed pass; the T40's 11 Nov – 10 Dec stays the forward check. A pass → owner decides paper (doc 81, doc 106:
a bias filter is a new version, never added silently).
