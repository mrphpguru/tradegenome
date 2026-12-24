---
name: truth-lab
description: RULE 11 Dec 2026 (owner) — public Strategy Truth Lab is education only; read before any public page, video tooling or alerts for others
metadata:
  type: feedback
---
Owner 11 Dec 2026: build a public site that tests strategies from YouTube/social media on real data, shows results,
paper and replay (doc 111, mockup 111). "I do not want to go any legal issue so no recommendation."

- No recommendations, no buy/sell calls, no live signals to the public (public paper shown delayed / after close).
- No paid alerts, no automation or copy-trading for other people.
- Verdicts are past facts about a test ("held up / did not hold up"); disclaimer visible on every page.
- Test published rules, never judge creators; link sources, no logos/thumbnails without permission.
- Visitors never reach the T40: published snapshots on a separate host (doc 110 §7).

- Domain decided 11 Dec 2026: tradegenome.in (lab under it). Owner checks availability/trademark himself.
- Host decided 11 Dec 2026: Hetzner now, later a small India-based server; host only from the app map.
- Public delay decided 11 Dec 2026: global/CoinDCX markets one day after close; Indian markets (NSE, MCX) only data ≥ 30 days old (SEBI 8 May 2026 circular; see next line) — no live watch / recent replay for NIFTY; publisher enforces by market.

- Public delay (owner 11 Dec): paper trades one day later; **Indian markets (NSE, MCX) only with price data ≥ 30 days
  old** (SEBI circular 8 May 2026, in force 1 Jul 2026, replaced the Jan 2025 3-month rule; owner may keep 3 months as
  margin). CoinDCX perps: one day. Lawyer to confirm before launch.

- Publisher BUILT 11 Dec (doc 111 §8): `publiclab/` writes index / strategy / replay JSON per contract
  `contracts/public_lab.schema.json`; lags, labels, words in `config/public_lab.json`; owner: no minimum paper trades.

**Why:** owner wants viewers and to save people money without legal exposure.
**How to apply:** check every public feature against doc 111 §6 before building; anything that looks like advice or a
signal needs the owner's explicit decision.
- 11 Dec 2026 (owner): Indian lag = 30 days, and every public Indian item shows a tag "shown 30 days late (SEBI rule)" + newest bar date.
- Laravel public section BUILT 11 Dec (doc 111 §9): `/lab`, `app/Domain/PublicLab` (NOT `app/Livewire/Lab`, which is the old admin Strategy Lab), route names `publiclab.*`. Owner wants short pages: drawers / pop-ups, minimum scroll. Contract v2 (verdict, random %, grids, versions) still to add on the publisher side.
- 24 Dec 2026: builder rules are private by default on the lab. publish.build publishes an ir rule only if its export has a request_id (a visitor's request) or "public": true, and withdraw() deletes earlier files of private ones (rsync --delete-after then removes them from the server).
