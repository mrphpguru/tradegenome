# Senior EMA Coach — Phase 7: Personal Learning Profile

**Status:** COMPLETE (2026-10-10). Built from `storage/bot-coach/attempts.jsonl` only (read-only).

## Rules (from the roadmap)

- Every number comes from logged attempts; nothing is invented or estimated.
- Minimum **20 graded attempts**; below it the profile shows only "Not enough data yet (n=X, need 20)".
- Deterministic and append-only: the profile reads the log and never writes it.

## What it shows

| Section | Source in the log | Rule |
|---|---|---|
| Overall rule-question accuracy | `score` 100 / 0 of `live@` records | k/n with percentage |
| By question type | `question` (WAIT "blocking" vs BUY/SELL "invalidate") | k/n |
| By the correct rule | `context.accepted_rules` (records without it are counted overall only, and the count is stated) | a record counts for every accepted rule |
| Highest / lowest accuracy | the rule groups above | only groups with ≥ 5 attempts, and only when two such groups exist |
| By Market State | `context.market_state` | k/n |
| Most frequent wrong answers | answered `answers.rule` vs `context.accepted_rules` on score-0 records | top 3, counts |
| Earlier vs recent | first 10 vs last 10 graded answers (chronological by `timestamp`) | needs ≥ 20 graded |
| Contest scenarios | contest records' `mistakes` per category | k/n |
| Ungraded decisions | `user_decision` (enter / skip_location / skip_other) | counts only, never graded |
| Reasoning | `answers.text`, `decision_reasoning`, `bias`, `decision_bias` | counts; prediction-style phrases listed as found |

Any group with fewer than 5 attempts shows its count and "not enough data yet (n=X, need 5)" instead of a percentage.
Unreadable log lines are skipped and counted. Wording is factual (highest / lowest accuracy, most frequent wrong
answer, earlier vs recent); there are no judgments about the trader (tested against a forbidden-word list).

## Where

- Desktop: **Profile** button in the cockpit title bar → separate read-only window (Refresh re-reads the log).
- Console: `python -m bots.xau_screenshot.coach profile`.

## Files and tests

`coach/profile.py` (build + text), `coach/profile_view.py` (window), `coach/cli.py` (`profile` command),
`coach/desktop.py` (button). Tests: `tests/test_xau_profile.py` (11) — the 20-attempt gate, exact counts with
denominators, small-group handling, earlier vs recent, ungraded/malformed/contest records, every historical log shape,
read-only, no judgment words, the real log's consistency, CLI, window and the cockpit button.

## First real profile (2026-10-10, 30 graded attempts)

Overall 83% (25/30); by correct rule: Rule 1 67% (4/6), Rules 3, 4, 5 100%; Rules 2 and 6 below the group minimum;
earlier vs recent: first 10 60% (6/10), last 10 100% (10/10). Four early records predate rule context.
