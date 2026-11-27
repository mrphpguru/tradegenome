---
name: oanda-style-default
description: "Owner rule (16 Nov 2026): OANDA-style market hours are the default for every Sentinel chart/indicator; CoinDCX weekend candles only as an opt-in option"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 5b493cd6-7efb-4f6e-beae-d44c11ee51d0
  modified: 2026-11-16T09:34:03.254Z
---

**OANDA style is the house rule.** Every chart, candle and indicator uses market hours by default. That means no
weekend, no daily break and no holiday candles, like TradingView OANDA XAUUSD.

The owner trades on CoinDCX, which runs 24/7, so there are two **options**, both off by default:
- **Include Sat & Sun**: adds the weekend candles only. The daily break and holidays stay out.
- **Include holidays & daily break**: every CoinDCX candle, 24/7.

**Why:** the owner follows OANDA for analysis but executes on CoinDCX. The two disagree after a weekend: on 16 Nov the
15M EMA200 was 3910 on market hours vs 3864 on CoinDCX.

**How to apply:**
- Any new chart feature, indicator or market view starts with OANDA-style market hours.
- Where weekend candles could matter, offer the include/exclude choice as a setting, never as the default.
- Alerts, facts and labels stay on market hours. Changing that is an owner decision.

Related: [[live-chart-history]]
