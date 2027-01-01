---
name: in-sample-out-of-sample-rule
description: "Standing owner rule (1 Jan 2027): every strategy build keeps a strict In-Sample / Out-of-Sample split; OOS unseen during development, one final evaluation, no rule changes from its result"
metadata:
  type: feedback
---

Owner's words (1 Jan 2027, 21:55 IST): "For all future strategy builds, strictly partition the historical data into
In-Sample and Out-of-Sample datasets. The Out-of-Sample data must remain completely unseen during rule development and
parameter tuning, used strictly for one final evaluation without allowing rule modifications based on its results."

**Why:** v2 (draft 89) could not be called out-of-sample: Nov–Dec had been seen in a full-year loss split and scored by the
v1 search before v2 was made (oos-1, docs/TODO.md 1 Jan 2027).

**How it is enforced (split-rule-1, on top of split-guard-1):**
- The OOS = the sealed days (config/strategy_search.json sealed_days, 61 now, about 17 % of the data); Python
  `exam_guard.window()` = Laravel `ExamWindow::window()`.
- Pages: `ExamWindow::hidden($run)` hides the OOS days from every backtest number and chart; once a strategy's exam was
  used (a finished search's exam), only those days show; the days after them stay sealed. On paper everything shows.
- One evaluation: the search's exam takes only days after any earlier exam (SearchDesk::days). A version made after its
  strategy's exam was used gets "No clean exam for this version" (`ExamWindow::madeAfter`, component tg.exam-hidden): its
  next clean test is paper or fresh days.
- Agents / R&D scripts: read candles through `exam_guard.learning_minutes(minutes, who)` and trades through
  `exam_guard.learning_only`; never load the OOS days for analysis or tuning. A final evaluation is the search's exam or
  paper, logged in storage/bot-sentinel/logs/exam-access.jsonl. Saying "never used" needs checking that log + the
  searches first.
- The builder's chart preview of a chart rule shows the 30 days BEFORE the sealed days (option-leg rules: newest days,
  an exception, their chain prices are recent only). The bench's "Last 2 months" figure is blanked while hidden.
- After a failed exam (owner asked 1 Jan 2027): the failed version stays as it is (a stored version is never changed,
  StrategyVersion::booted); a search never brings back a rule that failed an exam (SearchDesk::failed); a new version made
  after it shows "No clean exam"; its exam needs at least exam_days (20) fresh weekdays after the used exam, which the
  search waits for; paper counts as a fresh test from its first day.
- Not enforceable in code: the chart viewers show every day. Don't draw rule ideas from the OOS days on the charts.
