---
name: trade-decisions
description: "Telegram Left/Took buttons, reply notes and weekly/monthly/quarterly reviews (doc 60); live since the 2026-11-05 restart, owner used buttons and a reply note on Telegram 2026-11-06, works"
metadata:
  node_type: memory
  type: project
  originSessionId: 73a2e0b3-c505-4e27-b285-00e924a45355
  modified: 2026-11-05T18:20:13.667Z
---

Owner asked on 2026-11-05 to record every left or taken trade against the paper trade and review the effect weekly, monthly and quarterly. Built in `bots/tradegenome_sentinel/decisions/`, doc `docs/AiBot/TradeGenomeSentinel/60_TRADE_DECISIONS.md`, page `/decisions` on 8760.

First entry: gold EMA5 SELL 05-11-2026, left because the SL looked too far (25.43 points), reached target (+0.97R, +24.61 points on paper).

**Why:** the owner wants to see how their own decisions affect results, with the paper record staying untouched.

**How to apply:** live since the owner's restart at 21:38 IST on 2026-11-05 (supervisor job `decisions` running, `/decisions` returns 200). The Telegram side has only been tested with fakes until the owner tries `/review` or a button, so check the log before saying it works on Telegram. Committed and pushed in e8fb8a96 on 2026-11-06 with the nine review fixes (no-trade, breakeven, asked-only, missed vs avoided, retry); those fixes need a restart of decisions, alerts and home to go live. Same day's EMA5 SL width test on 494 past trades: wide SLs did better, not worse, so no SL cap was added; a paper record of "EMA5 with SL 15 or more" was offered and not yet answered. See [[ema5-status]].

Confirmed 2026-11-06 13:42Z: owner pressed Left (twice, harmless, latest wins) and replied a note on the gold EMA5 SELL; all three recorded.
