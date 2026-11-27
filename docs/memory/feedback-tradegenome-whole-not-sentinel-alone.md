---
name: feedback-tradegenome-whole-not-sentinel-alone
description: "Never treat Sentinel as standalone — server/setup work must cover the whole TradeGenome app (Laravel/PHP, composer, node, full DB, scheduler, queue, sidecar)"
metadata:
  node_type: memory
  type: feedback
  originSessionId: a0128058-9057-4a99-891d-2fae28175a96
  modified: 2026-11-11T09:45:53.480Z
---

Sentinel is part of TradeGenome, never a separate system. Any setup, migration or server work (e.g. the T40) must include the whole TradeGenome stack:
- Laravel 13 with PHP 8.3 and its extensions, Composer, Node/npm with a Vite build
- the full `tradegenome` MySQL database, not only the `sentinel_*` tables
- the Laravel scheduler and queue worker
- the Kotak sidecar
- Sentinel jobs

**Why:** on 2026-11-11 the owner corrected me ("Never think sentinel alone without tradegenome") during the T40 setup, when I had installed only Python and Sentinel tables.

**How to apply:** when planning installs, copies or checks, start from composer.json, package.json and .env for the whole app. Then add the Sentinel parts. Related: [[t40-server]], [[mcx-collection-stopped]].
