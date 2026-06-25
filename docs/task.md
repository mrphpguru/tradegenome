Proceed with option 1.

Create two commits.

Commit A

feat(cockpit): add liquidity chart modal

Include only:

* liquidity-on-chart modal
* related controller/actions/routes/views/tests

Exclude:

* MarketClock
* live header
* futures curve

Run tests.
Provide:

* commit hash
* files changed
* tests executed
* tests passed

---

Commit B

feat(cockpit): add live market header and market-closed evaluation

Include:

* LE-1C MarketClock
* latest-candle evaluation logic
* As Of timestamp
* live spot/future header
* futures curve
* composer/blade changes that depend on the same evaluation timestamp

Run full cockpit and MarketData tests.

Provide:

* commit hash
* files changed
* tests executed
* tests passed

---

After Commit B:

git status

Must be clean.

Then provide a final cockpit architecture report showing:

MSE

* status
* commit hash

OE

* status
* commit hash

LE-1A

* status
* commit hash

LE-1B

* status
* commit hash

LE-1C

* status
* commit hash

Card 1 ownership table:

Environment -> MSE
Opportunity -> OE
Liquidity -> LE

and explicitly list which Card 1 fields are still placeholders (if any).

Stop after report.
Do not begin Card 2.
Do not begin Other Opportunities.
Do not begin Position Coach.
Do not begin Setup Journey.
