---
name: strategy-lifecycle
description: "The one path every Sentinel strategy follows, current and new — research → backtest → paper → live → real, each judged by session (owner 13 Nov 2026)"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 7644c9bc-a25e-52b0-9e59-426418090049
  modified: 2026-11-13T16:33:13.786Z
---

Every strategy, current (EMA5, EMA buy 15M, FVG after CHoCH, EMA200 trendline F1) and every new one, goes the same path:

1. **Plan first, no code** — define the rule in plain words with a clear name (what it trades on), and show the owner
   the plan. One worked example (one entry, one exit) if the logic is unclear. Keep it simple, no extra pages.
2. **Research** — exp/<name> branch + ../tg-<name> worktree, research_* folder, both URLs ([[feedback-research-pattern]]).
   Development / validation / holdout periods; holdout stays sealed (doc 48). Random-direction runs as the edge test.
3. **Library** — entry + frozen version under `strategy_library/entries/<id>`, run `library/build.py` (doc 48).
4. **Owner decides** to go live → live engine (`past()`, alerts pass), `strategies/registry.json` with `since` +
   baseline (`tracker build <id> <market>`), doc in docs/AiBot/TradeGenomeSentinel/NN_*.md ([[bot-docs-location]]).
5. **Session analysis, always** ([[session-analysis-rule]], doc 76): one by-session table backtest / paper / since
   live / your trades on the session catalog (doc 75); rules with a time window also need `HAS_WINDOW`,
   `past_all()` and `tracker build-sessions` (run from the live copy, it needs the DB). Alerts carry the session.
6. **Paper and real** — paper record judged after ~30 closed trades; real trades link through the Telegram setup
   tag and Left/Took buttons ([[trade-setup-tag]], [[trade-decisions]]). Sentinel never places entry orders.
7. **Changes** — a rule change or a dropped session is the owner's decision and a **new version** with its own
   baseline and record; the old record stays. Flags and verdicts only describe.
7b. **Grade, always** (THUMB RULE 10 Dec 2026, [[feedback-grade-every-strategy]]): going live = a grade study the
   same day; a recipe of the facts that held, or a dated "studied" line; the page table + drift alert follow.
8. **End / changes → follow doc 81** (owner rule 18 Nov 2026, [[feedback-experiment-isolation-deletion]]): go live = research moves to the strategy's library entry and the exp branch is deleted; no edge = archive (stays in Experiments) or delete (worktree + branches + one line in doc 81 §7); a live strategy may be retired (planned code removal, record kept).

**Why:** owner, 13 Nov 2026: "when we add any strategy we will follow same: backtest, paper, live, all will have
session analysis comparison so that we can avoid sessions which are not good for any instrument".

**How to apply:** for any new strategy or change to an existing one, walk these steps in order and say which step
it is at; markets behave alike, so a live strategy is normally checked on all four ([[four-markets-same]]).
