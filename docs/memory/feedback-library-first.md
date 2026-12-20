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
plan"; screen: mockup 119.

**Greeks / option maths are ONE calculator (owner 20 Dec 2026: "greek calculator must be universal … think like
project tradegenome and sentinel").** Settings live in `config/option_rules.json › pricing` (rate, volatility bounds).
One copy per language, proved equal by `test_sentinel_options_library.py`: Sentinel `options/pricing.py`, Laravel
`App\Domain\MarketData\Greeks\Black76` (chain page, structure read model, builder), pages `resources/js/option-payoff.js`.
The old second PHP copy (`MarketData\Support\Black76`, rate-free) and `ImpliedVolatilitySolver` were removed 20 Dec.
Never add Black-76 / IV / delta code anywhere else; option results are judged in rupees (₹) after charges. Related [[feedback-global-sessions-everywhere]], [[feedback-mark-library-everywhere]].
