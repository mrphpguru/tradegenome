---
name: feedback-no-vendor-mixing
description: "RULE 27 Nov 2026 — never fill one vendor's bar series with another vendor's numbers; a minute the primary never published stays empty (accuracy rule beats completeness)"
metadata:
  type: feedback
---

A bar series stays one vendor's numbers. Minutes SmartAPI never publishes are NOT filled from Fyers (or anyone else);
they stay empty and show as "gap".

**Why:** owner, 27 Nov 2026: "if mixing Fyers would mix two vendors and break the accuracy rule, then we cannot break
it". Checked that day: Fyers and SmartAPI 1-minute bars differ on 141 of 659 crude minutes (OHLC) and 335 (volume).

**How to apply:** "100% feed" ([[feedback-feed-100-every-session]]) means 100% of what the vendor publishes, collected —
not invented. A second source may only stand in where it was first PROVEN identical field by field (as Kotak for futures
OI/depth/circuit, stored under its own provider name). Never overwrite or interleave. Related: SC-1 accuracy-first
(docs/SYSTEM_CODING.md), [[feedback-fix-every-error]].

**Confirmed 4 Dec 2026 (owner asked whether live fallback lowers quality; agreed to keep doc 18):** live failover is
fine and expected — when SmartAPI stops, Fyers fills the LIVE series (chart, Feed Guard, alerts), every bar keeping its
provider label. Backtests and strategy research read only the CANONICAL series (docs/api-work/18 D1-D3): the primary's
values, a backup only where proven IDENTICAL for that market and field; any other minute is a gap there ("not
testable"). So "no matter where the data comes from" is true for live display, never for research. MEASURED 4 Dec: NIFTY Fyers
is NOT equivalent (98.1 % identical OHLC; at 15:29 Fyers misses the closing-auction close, up to 179 points) — doc 103 §4b.
