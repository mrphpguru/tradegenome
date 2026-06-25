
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
=======
Continue monitoring today's MCX session.

Objective:

Validate real-world capture continuity and data quality.

Do not write new architecture docs.
Do not start Events, Salience, Mirror, or UI work.

Monitor until market close and produce a session report.

Track:

1. Capture cadence

   * Expected every 5 minutes
   * Missing intervals
   * Late intervals

2. Capture quality

   * Status
   * Leg counts
   * Sudden drops in strike depth
   * Failed captures

3. NATURALGAS

   * Capture count
   * Average leg count
   * Outliers

4. CRUDEOIL

   * Capture count
   * Average leg count
   * Outliers

5. Completeness scoring

   * Current score
   * Projected EOD score

6. Failure events

   * Scheduler failures
   * Sidecar disconnects
   * Session interruptions

7. Day-1 soak status

At session close provide:

* Total captures
* Completeness %
* Failures observed
* Lessons learned
* Recommended fixes
* Go / No-Go for Day 2

Treat today as the first real MSC-0 soak day.

