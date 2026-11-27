---
name: struct-exp-15m-status
description: "Sentinel R&D branches/worktrees at home as of 2026-10-30 (structure-15m, silver, EMA5) — read HANDOVER §00000000000000 first"
metadata:
  node_type: memory
  type: project
  originSessionId: 419c229a-8ba3-4046-8471-79ad89174fa3
  modified: 2026-10-30T15:10:25.332Z
---

As of 2026-10-30 (office → home handover, main `8666ceb`, HANDOVER.md top section "00000000000000"):
- `exp/structure-15m` @ `546d7bc` — worktree `D:\laragon\www\tg-exp-hhll` (.env DB → 127.0.0.1:1). trader-structure-0.2
  (F-1/F-2) + swing-naming-0.1 + labeller (port 8791, all six TFs, live/replay). Owner labels on this branch.
- `feat/silver` @ `f8e50f4` — worktree `D:\laragon\www\tg-silver`. xag profile, regime-n0.1. NOT merged; needs owner go.
  Silver data not yet downloaded at home (HANDOVER §B.4); test viewer port 8770, run only ONE at a time (memory).
- `exp/ema5-snapback` @ `9e92c4a` — worktree `D:\laragon\www\tg-ema5`. Research only; result 41 trades, −$35.52.
- Engine map: docs/AiBot/TradeGenomeSentinel/46_ENGINE_MAP.md. Open owner items: HANDOVER §D.

**Why:** owner-approved isolated experiments; never merge to main or deploy without explicit go-ahead.
**How to apply:** experiment commits only on their branch; never commit tg-exp-hhll's rebuilt
`storage/bot-backtest/xau_usdt_1m.json`. Commit+push labels before switching machines. Related: [[struct-0-2-status]],
[[sentinel-open-items-2026-10-24]].

**21 Nov 2026: DELETED (owner "yes remove"):** branch, GitHub branch and T40 worktree removed; one line in doc 81 §7. Nothing of it is left to run.
