We have now identified another legacy identity problem that must be fixed before we build further features.

IMPORTANT:
Do not start coding immediately.
First inspect the actual current schema, models, migrations, writers, readers, tests, and production data relationships.
Do not redesign the Market Domain Model again unless you find a genuine contradiction.
The canonical domain model we just agreed is the foundation.

THE PROBLEM

`option_chain_captures` predates the new Identity Plane.

Today it is identified mainly by legacy strings such as:

- underlying = 'NIFTY'
- exchange = 'nse_fo'
- expiry_date
- provider/source
- captured_at

It has no proper canonical relationship into the new:

- assets
- products
- instruments
- provider_instrument_map / provider_instruments
- observations

This means we have the same class of problem we found with `market_candles`:

OLD:
broker/string-oriented storage

NEW:
TradeGenome canonical market identity

I want this corrected carefully.

==================================================
1. FIRST VERIFY THE DOMAIN OWNERSHIP
==================================================

Do NOT blindly add `instrument_id` to `option_chain_captures`.

An Option Chain is NOT one instrument.

Example:

NIFTY
  ├── NIFTY index instrument
  ├── NIFTY AUG FUT instrument
  └── NIFTY option product
        └── expiry 2026-08-27
              ├── NIFTY 23900 CE instrument
              ├── NIFTY 23900 PE instrument
              ├── NIFTY 24000 CE instrument
              ├── NIFTY 24000 PE instrument
              └── ...

The chain capture is a cross-sectional observation/read model of many option instruments at:

- one product/underlying
- one expiry
- one observation instant

Therefore determine the correct canonical ownership.

My current expectation is approximately:

option_chain_captures
    id
    product_id / appropriate canonical parent FK
    expiry_date
    observation_id
    captured_at / ts_utc
    provider provenance
    ...

and its strike/leg rows should eventually resolve to actual option instruments:

option_chain_strikes
    capture_id
    call_instrument_id
    put_instrument_id
    strike
    call facts...
    put facts...

But DO NOT implement this exact shape just because I wrote it.

Inspect our final domain model and current schema and tell me what the correct relationship is.

Specifically answer:

A. Should the capture belong to asset_id, product_id, or another canonical entity?
B. Should expiry remain on the capture?
C. Should CE and PE strike rows reference their canonical instrument_id?
D. How should provider provenance be represented?
E. How should observation_id relate all legs captured atomically?
F. Which existing columns become legacy compatibility fields after migration?

==================================================
2. DO NOT CONFUSE OPTION CHAIN WITH MARKET FACT OWNERSHIP
==================================================

This is critical.

Facts belonging to another instrument must NOT become canonical facts of the option-chain capture merely because the broker returned them in the same API response.

For example:

NIFTY Index price
    → belongs to NIFTY INDEX instrument

NIFTY AUG FUT price
    → belongs to NIFTY AUG FUT instrument

NIFTY AUG FUT OI
    → belongs to NIFTY AUG FUT instrument

NIFTY AUG FUT depth
    → belongs to NIFTY AUG FUT instrument

24000 CE OI
    → belongs to 24000 CE instrument

24000 PE OI
    → belongs to 24000 PE instrument

The option chain is allowed to provide a convenient simultaneous READ MODEL.

It must not become the canonical owner of facts belonging to other instruments.

Review existing fields such as:

- spot_ref
- future_ref
- future_oi
- future_depth
- future_circuit
- strike OI
- strike prices
- greeks

Classify every important field as one of:

1. Canonical instrument fact
2. Chain-level fact
3. Derived/read-model value
4. Provider/acquisition metadata
5. Legacy compatibility field

Give me this classification before changing storage.

==================================================
3. PRESERVE THE EXISTING HISTORICAL CHAIN DATA
==================================================

We have a very large historical option-chain dataset.

DO NOT:

- delete it
- rewrite millions of rows destructively
- truncate anything
- rename/drop legacy columns immediately
- change healthy option-chain capture behavior without necessity
- create a migration that cannot be rolled back safely

This must be an ADDITIVE migration.

Expected approach:

Phase A
Add canonical nullable relationships.

Phase B
Deterministically backfill historical relationships where possible.

Phase C
Measure mapping coverage.

Phase D
Dual-write legacy + canonical identity for new captures.

Phase E
Validate for at least one full session.

Phase F
Cut readers to canonical identity.

Phase G
Only much later consider retiring redundant legacy identity columns.

Historical data that cannot be mapped deterministically must remain intact and explicitly marked/unmapped.

Never guess an instrument mapping.

==================================================
4. IDENTITY MUST BE PROVIDER-INDEPENDENT
==================================================

The final chain identity must never depend on:

- SmartAPI token
- Kotak/Neo token
- Fyers symbol
- broker-specific exchange strings
- broker trading symbol formatting

Those belong in the provider mapping/acquisition plane.

The desired direction is:

Provider response
        ↓
provider instrument mapping
        ↓
TradeGenome canonical instrument
        ↓
canonical facts / option-chain observation

For example all of these:

SmartAPI NIFTY option token X
Neo NIFTY option token Y
Fyers NIFTY option symbol Z

must resolve to ONE canonical TradeGenome option instrument.

Provider identity is provenance, not market identity.

==================================================
5. EXAMINE OPTION STRIKE STORAGE VERY CAREFULLY
==================================================

Do not automatically explode/rewrite our existing chain storage just because per-leg instrument identity is cleaner.

We have millions of historical strike rows.

We need BOTH:

A. Efficient chain reads:
   "Show NIFTY 27 AUG option chain at 10:15"

B. Efficient instrument-history reads:
   "Show 24000 CE OI/price through the entire session"

Determine whether we can preserve the existing cross-sectional write shape while adding:

call_instrument_id
put_instrument_id

or equivalent canonical references.

If that gives us both query shapes without duplicating hundreds of millions of rows, prefer it.

Do NOT create a 750M–1B row/year architecture merely for theoretical purity if canonical references on the existing strike rows solve the business requirement.

Give me estimated row/storage/query consequences before proposing any major physical-storage change.

==================================================
6. OBSERVATION / SIMULTANEITY
==================================================

One valuable property of an option chain is simultaneity.

If 500 option legs came from the same broker response at 10:15:03, the system must know they belong to the same observation.

Review whether our existing `observations` model should be used.

Desired semantic:

Observation
    provider
    requested_at
    observed_at
    received_at
    completeness
    status

        ↓

OptionChainCapture
        ↓
all strike legs

This lets us distinguish:

market time
provider time
ingestion time
database time

Do not invent unnecessary timestamps if existing provenance already handles them.

==================================================
7. EXPIRY AND PRODUCT RELATIONSHIP
==================================================

Be precise here.

`expiry_date` on the chain may still be valid because:

"Option Chain for NIFTY options expiring 2026-08-27"

is a legitimate domain query.

But expiry must correspond to actual canonical option instruments.

We should be able to prove:

capture.product_id
+
capture.expiry_date

resolves only to option instruments belonging to that product and expiry.

No free-form expiry disconnected from instruments.

Determine whether expiry should:

- remain directly on capture for efficient read-model access,
- be derived from the legs,
- or both with an invariant.

Prefer practical query performance without sacrificing canonical integrity.

==================================================
8. RELATIONSHIP TO `instrument_bars`
==================================================

We have already agreed on the direction:

`instrument_bars` is the canonical bar store.

Every bar belongs to exactly one canonical instrument.

Examples:

NIFTY INDEX
NIFTY AUG FUT
NIFTY SEP FUT
NATGAS AUG FUT
RELIANCE
RELIANCE AUG FUT

Expiry belongs to the instrument, not the bar.

Likewise, option-chain identity must align with the SAME canonical instrument universe.

I do NOT want:

market_candles using one identity system
instrument_bars using another
option chains using strings
quotes using another
depth using another

There must be ONE TradeGenome identity plane.

==================================================
9. COLLECTION POLICY IS SEPARATE FROM IDENTITY
==================================================

Do not confuse:

"this instrument exists"

with

"we collect this instrument."

Every valid canonical instrument may exist in `instruments`.

Collection Policy decides whether we collect:

- bars
- quotes
- depth
- OI
- option chain
- etc.

And provider mapping decides which provider can supply it.

Therefore the final admin UI should eventually be able to represent:

TradeGenome instrument/product
    ↓
available providers
    ↓
provider instrument mapping
    ↓
capabilities
    ↓
collection policy
    ↓
enabled/disabled

But do NOT build the UI as part of this task.

Just make sure this migration does not prevent that architecture.

==================================================
10. AUDIT ALL CURRENT OPTION-CHAIN CONSUMERS
==================================================

Before changing anything, find every reader of:

option_chain_captures
option_chain_strikes / equivalent tables
underlying
exchange
expiry_date
future_ref
future_oi
spot_ref
etc.

Classify them:

- capture/writer
- API
- admin page
- MSC
- option structure
- certification
- health checks
- replay
- backtests
- jobs/commands
- tests
- reports

I want to know exactly what will break if identity changes.

No blind schema migration.

==================================================
11. MIGRATION ACCEPTANCE GATES
==================================================

Do not call this complete merely because migrations and unit tests pass.

I want measurable gates.

At minimum:

G1. Existing historical chain row count unchanged.

G2. No existing option-chain capture/strike data lost.

G3. New captures continue at the existing cadence.

G4. New captures resolve to canonical product identity.

G5. Every mappable CE/PE leg resolves to the correct canonical instrument.

G6. Provider symbols/tokens resolve through provider mapping, never domain string matching.

G7. Historical backfill reports:
    total rows
    mapped rows
    unmapped rows
    ambiguous rows

G8. Ambiguous mappings = 0 before automatic backfill is accepted.

G9. One live-session validation proves canonical identity is being written correctly.

G10. Existing option-chain pages/engines produce equivalent results before and after canonical cutover.

G11. We can query one option contract's OI/price history by instrument_id without string matching.

G12. We can reconstruct an entire chain for:
     product + expiry + as_of/observation
     efficiently.

G13. No new market fact is written with only broker/string identity when a canonical instrument exists.

==================================================
12. WHAT I WANT FROM YOU FIRST
==================================================

DO NOT CODE YET.

First produce:

1. Current-state schema diagram for option-chain storage.

2. Every identity defect in the current chain schema.

3. Proposed target relationship to:
   - assets
   - products
   - instruments
   - provider mappings
   - observations

4. Field-by-field ownership classification.

5. Historical migration/backfill strategy.

6. Exact mapping algorithm for:
   legacy underlying + exchange + expiry + strike + CE/PE
       →
   canonical instrument_id.

7. How ambiguous/unmapped rows are handled.

8. Reader/writer impact analysis.

9. Storage/row-count implications.

10. Rollback strategy.

11. Test plan.

12. Live-session acceptance plan.

13. Exact migration sequence.

Then STOP and show me the review.

Do not implement until I approve the target schema.

==================================================
NON-NEGOTIABLE ARCHITECTURAL INVARIANTS
==================================================

A. TradeGenome canonical identity is the source of truth.

B. Provider IDs/tokens/symbols are mappings/provenance, never domain identity.

C. Every ordinary market fact belongs to the instrument that actually owns that fact.

D. An Option Chain is a first-class domain read model/cross-section, not a fake instrument.

E. Option legs themselves ARE canonical instruments.

F. Current/front/next future are roles resolved as-of a time, not permanent instrument identities.

G. Expiry belongs to dated instruments. A chain may denormalize expiry as part of its read-model identity, but it must agree with its legs.

H. Preserve historical data. Migration is additive first.

I. No guessed canonical mappings.

J. Do not touch the healthy option-chain capture cadence unless required for canonical dual-write.

K. Do not build another spot/future/provider-specific resolver as a patch. Provider fallback belongs in acquisition/provider abstraction.

L. Do not rebuild the Market Domain Model. This task is to bring legacy option-chain storage INTO the frozen model.

M. Do not retire legacy columns/tables until canonical reads have passed equivalence testing.

The objective is not "make option_chain_captures have an instrument_id."

The objective is:

ONE canonical TradeGenome market identity plane used consistently by bars, quotes, depth, futures, options and option-chain observations, while preserving our existing historical option-chain dataset and healthy live capture.