---
name: t40-main-server-decision
description: "Owner decision 22 Nov 2026 — the T40 is the main server, everything runs there; the Hetzner server exists only for the brokers' fixed-IP rule and is deleted once broker feeds work from the T40"
metadata:
  node_type: memory
  type: project
  originSessionId: 7644c9bc-a25e-52b0-9e59-426418090049
  modified: 2026-11-21T19:25:05.945Z
---

22 Nov 2026 the owner decided (to-do S6): **the T40 is the main server; everything runs on the T40** (Laravel platform, collection, Sentinel, feeds, Redis bus). The Hetzner server (157.90.244.59) was bought only because Kotak / Angel / Fyers accept API calls only from a registered fixed IP and the home line's IP changes. Once the broker feeds work from the T40, the server is deleted (after a final copy).

**Why:** one machine, one product (ONE_PRODUCT_PLAN); the server only exists for the IP rule.

**How to apply:** plan feed work for the T40. Fixed-IP options: A static IP from the home ISP (owner asking) or B a small relay with a fixed IP for broker API calls only (Tailscale/WireGuard). Design for home power/internet cuts (UPS, backup line, history refill). Order after this: C1 on T40, then doc 14 P1 → P2 → P3. Related: [[t40-server]], [[mcx-collection-stopped]], [[feedback-t40-data-never-deleted]].
