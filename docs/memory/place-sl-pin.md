---
name: place-sl-pin
description: "Place SL with PIN (doc 61, protect/): LIVE since 2026-11-06 21:16 IST, PIN set, trade key = copy of the read key; first live SL placed on natgas"
metadata:
  node_type: memory
  type: project
  originSessionId: 73a2e0b3-c505-4e27-b285-00e924a45355
  modified: 2026-11-06T09:01:10.493Z
---

Owner 2026-11-06 asked Sentinel to place the SL after their hand entry, with a PIN, and "mobile is slave, nothing can be done from here if stolen". Built in `bots/tradegenome_sentinel/protect/` (doc 61), run inside the decisions listener. Only CoinDCX `create_tpsl` stop_loss stop_market (position SL, close-only); plain stop orders are never used (no reduce-only on CoinDCX). Single-lot positions only, matched to a setup Sentinel sent.

**Why:** a real-money action that reverses the binding read-only rule of docs 36/38, so every safeguard in doc 38's Step 2 list applies.

**How to apply:** the phone can only approve or `/lock`; set-pin, dry/live, unlock exist only as the machine CLI `python -m bots.tradegenome_sentinel.protect`. Never add a phone or web path that turns it on. State at build: OFF, no PIN, no trade key (`COINDCX_TRADE_KEY/_SECRET`, owner must create, no withdrawal, IP-bound to home), decisions job not yet restarted. Rollout: dry for some days, then live at the smallest size. Related: [[trade-decisions]], [[sentinel-power-cut-2026-11-02]].

2026-11-06 evening: owner skipped the dry stage and asked to use the same CoinDCX key; COINDCX_TRADE_KEY/_SECRET copied from COINDCX_API_* (backup .env.bak-20261106, gitignored). PIN set on machine 21:15, switched LIVE 21:16. Gold offer refused correctly (owner had placed SL by hand). Natgas short 100 @ 3.012: SL 3.067 placed live 21:28:45 IST and read back. Recommend later: a separate IP-bound trade key.
