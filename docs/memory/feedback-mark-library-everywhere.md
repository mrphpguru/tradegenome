---
name: feedback-mark-library-everywhere
description: THUMB RULE 19 Dec 2026 (owner): every indicator / structure level / zone comes from the one Mark Library (config/marks.json + marks/ calculators); add missing ones there first
metadata:
  type: feedback
---
Owner 19 Dec 2026: "As we have universal session, similarly we must have a library of indicators, structure etc so that
when required we will add and everywhere use the library … make project thumb rule, update memory and START_HERE so
every agent follows it." Every line a strategy marks (indicators, structure levels, zones, volume profile, measured
levels such as fib / pivots, options / event levels) used by a strategy, engine, chart, alert, the strategy builder or
an AI draft comes from the Mark Library (SB-4 §7d): catalog `config/marks.json`, ONE Python calculator per mark in
`bots/tradegenome_sentinel/marks/` (closed candles only), JS copy only where the chart computes live (cross-language
test), Laravel `MarkCatalog.php` reads only. Sessions stay in config/sessions.json, earlier levels in config/levels.json.
A missing mark is added to the library first. Live engines' private copies move only with trade-for-trade parity + the
owner's yes. Each mark is versioned.

Owner 28 Dec 2026: "any new pieces required, all must be in the library so that everywhere we can use it in tradegenome
or sentinel. Do not do the work for builder only; work must be for project (all TradeGenome, Sentinel, bots etc)." Same
day: "it does not mean we have to put it in the Sentinel chart; if in future we need that feature, Sentinel can use that
lab work" — build in the library, connect to charts / alerts / engines only when the owner asks.

**Why:** on 19 Dec EMA was computed in ~25 files, ATR ~12, swings 3; the sessions catalog showed one owner stops drift.
**How to apply:** SC-1 R18 + Definition of done; START_HERE thumb rules + map row; SB-4 §7d (structure + P1 pending
list, build order: open lines + round numbers first, the rest when a video needs it or P4 fidelity shows it matters).
Related: [[feedback-global-sessions-everywhere]], [[feedback-builder-reuse-catalogs]], [[feedback-check-existing-first]].

20 Dec 2026: RSI is built in the library (`marks/indicators.rsi`, Wilder, marks.json rsi-1); RSI 52/32 now uses it (no private copy). Next: an RSI step in the builder for the RSI 52/32 v2 parity rule.

- 23 Dec 2026 (owner, on the EMA warm-up bug: "put in library as our thumb rule, not build temp to fix this only — everything must be in library for all and everywhere"): EMA is now ONE library calculator (config/marks.json › ema + marks/indicators.py) read by the chart, builder, backtests and paper. A fix to any shared piece goes into its library, never a one-off patch in one engine. Live strategies move onto a library piece only after a trade-for-trade check and his yes.
- 23 Dec 2026 (T40 check): a library piece must also share the INPUT set, not only the maths. The builder EMA used every CoinDCX candle while the chart's default line uses market hours only (OANDA style rule), 1.78 pts apart on gold 15M EMA 200. The candle mode is now part of the Mark Library EMA (ema.hours) and the parity test checks each mode against the viewer's own functions.
- 23 Dec: `engine_diff hours <version_id>` explains why a rule's trades moved between EMA candle modes (every candle vs the chart's market hours), trade by trade.
- 24 Dec (owner: 'rsi … must use lab' everywhere in TradeGenome, Sentinel and the public site): RSI is library end to end (marks.json › rsi settings, feed 'ema'). Remaining private copies listed in START_HERE's Mark Library row (ATR ×6, EMA in state/ + chart JS, Laravel IndicatorEngine); RSI 52/32 warm-up and live EMA strategies move only after a trade-for-trade check + owner yes.
- 24 Dec (owner "I go with you": Wilder is the ONE ATR; add the most important indicators): ATR (Wilder RMA seeded by the mean of the first n true ranges), SMA, session VWAP, MACD 12/26/9, Bollinger 20/2 (population sd), Supertrend 10/3, ADX/DMI 14 are built (`marks/indicators.py` + Laravel `Blocks/MarkMath.php`, compared by `test_sentinel_mark_math.py`). Builder ATR moved (engine 6); the old Lab IndicatorEngine delegates with the library warm-up. Live ATR copies still wait for trade-for-trade + yes.
- 24 Dec 2026: live strategies move to the library one at a time; read-only harness `python -m bots.tradegenome_sentinel.strategies.live_diff emabuy --days N` (own vs library EMA vs library EMA+ATR, trade for trade) runs first, then the owner's yes.
- 24 Dec 2026: EMA buy on the library EMA (owner chose "EMA only"); its ATR stays mean high−low (library Wilder ATR swapped 16 of 45 trades, +20 pts = noise). Next live ones: EMA5, EMA200 trendline, each with live_diff + yes.
- 24 Dec 2026: EMA buy library EMA LIVE (7fb1613c). EMA5 + EMA200 trendline library EMA moved (owner "Yes move" 24 Dec), deploy after EMA5 gold's open short closes; trendline keeps its own ATR (library Wilder: 44 trades, +217 vs +444).
