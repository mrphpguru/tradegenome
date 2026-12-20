---
name: feedback-library-first
description: THUMB RULE 20 Dec 2026 — one builder, one engine; every reusable piece is built in its library first, then used
metadata:
  type: feedback
---
Owner, 20 Dec 2026 (multi-leg builder thread): "one builder and one engine but code must be library based … anything
made can be universal like session, indicator; if anything is required for a strategy then first build in library and
then use, not like previously. Follow our thumb rule and doc."

**Why:** hand-coded engines (RSI 52/32 strikes, each strategy's own EMA / sessions) drifted into private copies; the
session catalog (R17) and Mark Library (R18) fixed that for two kinds of piece — the owner wants it for everything.

**How to apply:** SC-1 R19. Before building any piece (an option strike rule, an expiry / roll rule, a position
template, a fill / Greeks / payoff calculator, a new exit block), find its library (catalog in `config/` or
`contracts/`, one Sentinel calculator, a Laravel reader that never calculates); add it there with a test, then use it
from the one builder / one engine (`ir_eval`). Multi-leg plan + library table: Claude Doc "Multi-leg strategy builder
plan"; screen: mockup 119. Related [[feedback-global-sessions-everywhere]], [[feedback-mark-library-everywhere]].
