---
name: margin-library
description: The one margin calculator (NSE, MCX, crypto), where it lives, how close it is to Fyers, and what still needs the owner's yes
metadata:
  type: project
---
Owner, 26 Dec 2026: "make a way to automate minimum margin for any strategy", then "make calculator in a way to reuse everywhere not only for this page".
Built the same day: `config/margin_rules.json` + `bots/tradegenome_sentinel/options/margin.py`; crypto = `perp_rules.margin_of` / `PerpRules::marginOf`.
- `of()` answers for today: Fyers' basket calculator (hedge counted, buys first, open positions ignored), else our estimate. `estimate()` works for any day: a backtest uses it, because a broker only knows today.
- Checked on Fyers' own answers of 26 Dec (NIFTY straddle Rs 2,12,465; with 500-point hedges Rs 94,854; one call Rs 1,78,465): our estimate is 4 to 5 % above. One future per market matches Zerodha's page of 24 Dec.
- `broker.enabled` is false: asked on 26 Dec, the owner chose "Not now, use our estimate". Do not switch it on or ask again unless he raises it.
- An expired Fyers login answers code -8 (seen on a Saturday): the sidecar logs in once more, else the last answer shows with its own time.
**Why:** the return % rows need a capital, and a private formula per page would drift.
**How to apply:** never compute margin in a page or engine; call the library. Refresh the rates and `as_of` together. See [[feedback-library-first]], [[rule-drafts-list]].
