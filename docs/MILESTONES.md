# TradeGenome — Milestones

Short, dated notes marking meaningful checkpoints. Newest first.

## 2026-06-07 — Broker feed live + Market Data seam (MFE/MAE)

**The trading day can now flow from broker → execution, and the market-data
foundation has its first working consumer.**

- **Kotak Neo connection verified live end-to-end** (TOTP → MPIN, hands-off) via
  the FastAPI sidecar — Kotak is the primary broker, SmartAPI the alt. Account is
  empty, so live field-name confirmation against a real fill is the one open item.
- **Broker import is provider-correct**: the fetcher declares its own provenance
  (`source()`), the provider switch resolves lazily, and fetched fills materialize
  as native executions with the right environment + provenance + dedup. Sidebar now
  has a Broker section (Fetch / Import).
- **Market Data architecture chosen and seeded**: north-star documented; **Consumer
  #1 = MFE/MAE** built fake-tested — `MarketDataProvider` seam + `MfeMaeAnalyzer`
  (R on the existing planned-risk basis) + stored excursion columns + enrichment
  action/command, all outside the deterministic replay path. Lights up the moment a
  real **historical** candle source is wired (SmartAPI Historical Data key or a data
  vendor — Kotak has live quotes/websocket but no historical candle series).
- **Invariant captured**: execution-environment (how/regime) and import-provenance
  (where/source) are orthogonal — canonical in IMP-1 §15.
- **Health**: 477 tests passing (only the documented PHPUnit-12 baseline fails).

Committed on `feat/broker-feed-market-data`.

**Next**: a real **historical** candle source (SmartAPI Historical Data key or a data
vendor — Kotak has live data but no historical candle series) to activate MFE/MAE on
past trades; then
MFE-3/4/5 (review display → descriptive aggregates → coaching).
