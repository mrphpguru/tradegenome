---
name: sbr-removed
description: "SBR (Stage A) fully deleted 18 Nov 2026 — code, tracker jobs, alerts, tag, AND the exp/sbr research branch; doc 74 is the only record"
metadata:
  node_type: memory
  type: project
  originSessionId: 134b77c5-3f17-4c9d-b5b3-c9dd0460ccaa
  modified: 2026-11-18T05:38:54.820Z
---

On 13 Nov 2026 SBR (Stage A, Sweep · Break · Retest) was parked after its gold backtest found no edge (sbr-0.1: 37 trades, −37R).

On 18 Nov 2026 the owner said "SBR I do not want". Then: "No, remove from branch too".

**Deleted:**
- The chain (stage_a_chain.py, chain.js) and the forward tracker (stagea_forward.mjs, the tracker-* jobs in the ps1 and Linux scripts).
- Setup alerts, Market.tracker and Market.setup_tfs, and the alerts-panel "Setups" row.
- The hidden Trading-view SBR card and markers, the deck's SBR line, and the journal "System at your entry".
- The "stagea" trade tag, in both Telegram and the Laravel SentinelSetup enum. No rows ever used it.
- Profile Storage.stagea_forward.
- The exp/sbr branch on local, T40 and GitHub, and the tg-sbr worktrees.

**Kept, because they are shared:**
- setups/stage_a_bias.py + bias.js: the bias panel, which the coach uses.
- setups/stage_a_liquidity.py + liquidity.js: the Liquidity taken panel.
- Structure events and entry zones (EZ.qualityReason moved into entryzones.js).

The file names still say stage_a; only the user-facing wording was changed.

**Why:** the owner does not want SBR anywhere, not even as a listed experiment.
**How to apply:** never bring SBR or Stage A back. Doc 74 and the library entry `sbr` (status rejected) are the record. Related: [[decision-coach-plan]], [[strategy-lifecycle]].
