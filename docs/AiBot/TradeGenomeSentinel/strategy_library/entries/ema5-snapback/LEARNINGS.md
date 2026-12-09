# ema5-snapback · learning log (doc 101 §7)

Append-only, dated, never rewritten. One entry per observation: what was seen, the evidence (n), the reason codes, the decision.
- 2026-12-09 · Gold, 618 rule trades (baseline Feb–Oct + paper Oct–Dec), owner "read between the lines". Sells-only
  result follows gold's month direction: Mar −$635 → +$102, Jun −$509 → +$92, Aug +$376 → −$26, Dec +$133 → −$19
  (0.40 lots). Entries 18:00–22:00 IST ≈ +$300; other hours ≈ flat/negative (12:00–18:00 worst). Stop < 9.2 pts
  −$68, > 13.4 pts +$256. Edge ≈ +1.3 pts a trade on 12 pts risk; fees ≈ 0.8 pts. Real: 15 of 124 paper signals taken,
  −1.83 pts a trade vs rule (hand −0.21R, One-click +0.06R). Asia box breakout's profit is also gold sells → same bet
  twice. All in-sample: candidates (EMA200 side, evening window, stop size, combined gold risk cap) for a
  pre-declared test on new paper data; no rule change.
- 2026-12-09 · Bias engine (bias-0.1 default 4H/1H/30M/15M MAJORITY, regime-0.3 rows dataset 5, stored to 10 Oct) at
  each of the 494 gold baseline entries: bias SHORT 68 trades 65 % won +$124 (both halves +: $85 / $39); WAIT 341,
  53 %, +$66; LONG (against the sell) 85, 52 %, −$25. 4H trending/transition down +$146 vs up ≈ $0. Bear-vote count is
  not monotonic (2 votes −$104): noisy below the full bias. Paper trades after 10 Oct have no stored bias → proposed:
  record the bias as a condition on every EMA5 signal (tag only, no rule change).
