Proceed with Option A.

Goal:

Increase the volume of real influencer calls that can be scored by the existing Mode B pipeline.

Implement:

1. influencer:import-calls command
2. CSV schema
3. Import validation
4. Duplicate detection
5. Dry-run mode
6. Import report

Requirements:

CSV columns:

influencer_handle
instrument
direction
called_at
timeframe
source_url

Optional:

entry_zone
target
stop
call_type
confidence_note

Import behavior:

* Create influencer automatically if missing.
* Skip duplicates.
* Validate required fields.
* Produce import summary.

Example output:

Imported: 120
Skipped duplicates: 14
Invalid rows: 3

Additional requirements:

1. Generate a sample CSV template.
2. Add influencer:export-template command.
3. Add tests.
4. No scoring changes.
5. No dashboard work.
6. No Mode A work.

Stop after import pipeline and present:

* CSV format
* import examples
* duplicate logic
* tests
* risks discovered
One Additional Feature I Would Sneak In


to support:

video_title
video_url

in metadata.

Example:

video_title,video_url
"Nifty Setup June 10","https://youtube..."

Why?

Because later TradeGenome can show:

Claim
↓
Source Video
↓
Outcome

which is extremely powerful.

Why CSV First?

Because your current bottleneck is:

Confidence = Low

not:

Scoring Logic

The system works.

You need data.

Example:

8 Calls
↓
Low Confidence

120 Calls
↓
Medium

250 Calls
↓
High

That is where the real value starts.

What I Would Do Personally

After CSV import is finished:

I would manually collect:

3 Influencers
×
50 Calls Each
=
150 Calls

for:

NIFTY
BANKNIFTY
CRUDEOIL
NATURALGAS

and run:

php artisan validation:report influencerA
php artisan validation:report influencerB
php artisan validation:report influencerC

before building any dashboard.

If the reports are interesting, then build the dashboard.

If the reports are boring, improve the scoring before building UI.