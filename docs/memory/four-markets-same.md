---
name: four-markets-same
description: "Owner rule 2026-11-03 - gold, natgas, silver, crude behave the same; silver and crude live on main, ports, what stays gold only"
metadata:
  node_type: memory
  type: project
  originSessionId: 53146504-999b-424e-8a65-817fb77718aa
  modified: 2026-11-03T10:58:41.310Z
---

Owner, 2026-11-03: "Gold natgas sliver and crude must behave like same", and any fix must reach silver, crude and future instruments.

Live on main: gold 8766, natgas 8768, silver `xag` 8772, crude `cl` 8774, all struct-0.1. Each has a viewer, Stage A tracker, alerts, account sync, journal strategy, feed watch and Tailscale port. Silver and crude values are still status "proposed".

**Why:** the earlier silver decision (naming-0.1 bias) is overridden on main by this rule; naming-0.1 stays on feat/silver and feat/crude.

**How to apply:** make fixes in shared code. A new market fails `test_every_market_is_wired_the_same` until wired. EMA buy is gold only. EMA5 runs on gold and, since 17 Nov 2026, silver ([[ema5-silver]]). Each market's engines are set by `store.Market.engines`. Extending a strategy to another market is an owner decision; do not assume it. Office still needs the two journal strategies and Tailscale ports (HANDOVER top). Home has about 3 GB free of 16 GB with all four running. Related: [[sentinel-owner-decisions]], [[ema5-status]], [[feedback-urls-machine-and-mobile]].
