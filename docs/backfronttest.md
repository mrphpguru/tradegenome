V4 approved.

Do NOT start V5.

Create a Validation Reporting layer first.

Objective:

Prove that Mode B produces useful outputs before investing in Mode A.

Implement:

1. ValidationReport DTO
2. ValidationReportBuilder
3. validation:report command

Inputs:

* influencer
* date range
* scoring horizon

Outputs:

* ValidationScore
* regime breakdown
* confidence tier
* sample statistics

Requirements:

* Use existing V2-V4 components only.
* No new scoring logic.
* No new metrics logic.
* No new persistence.
* No UI.
* No Blade.
* No Livewire.

The report must answer:

"Does this influencer appear to have an edge?"

using only existing Validation components.

Provide:

* report example
* tests
* risks discovered

Stop after report generation.
Why I Want This

Because before building:

Replay
Backtest
Strategy Evaluator

I want to see something like:

ABC Trader

Calls: 127

Win Rate: 54%

Profit Factor: 1.21

Confidence: High

Trending Up:
66%

Range Bound:
41%

Volatile:
58%

generated from actual code.

Not architecture.

Not design.

Actual output.