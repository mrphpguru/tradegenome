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
