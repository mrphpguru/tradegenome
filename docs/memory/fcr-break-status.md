---
name: fcr-break-status
description: "FCR Break and Retest 0.1 (doc 52) backtested on gold 2026-11-02, no edge; branch exp/fcr-break, worktree tg-fcr. Four Green Break dropped by owner."
metadata:
  node_type: memory
  type: project
  originSessionId: 53146504-999b-424e-8a65-817fb77718aa
  modified: 2026-11-02T18:16:50.047Z
---

2026-11-02: owner dropped Four Green Break ("this is not good one leave this"). New rule from one frame of a YouTube Short (first candle range, FVG, engulfing, 3R), frozen as doc 52 at 92a765df on branch exp/fcr-break, worktree ..\tg-fcr. Backtest: 121 trades, 24.0 % won, -29.6R, -0.244R avg, -$13.17 at fixed 0.40 lots (dollars flattered by 13 wide-stop trades). Jan-Feb +19.4R, Mar-Oct -49.0R. Chart results/chart_all.html, write-up research_fcr_2026-11-02/README.md.

Branch pushed to origin 2026-11-03 (429cf4aa); owner will analyse it in detail at the office.

Chart also served 2026-11-03 at https://desktop-eulmnmo.taila10275.ts.net:8770/chart_all.html (local http://127.0.0.1:8770/chart_all.html); plain http.server, gone after a reboot.

**Why:** it tests our reading of one frame, not the video author's full rule; all gold data has been seen, so only forward data is clean.
**How to apply:** do not tune on this data and call it evidence. Check on the owner's verdict before any v0.2. Related: [[ema5-status]], [[ema-buy-reverse-status]]
2026-11-03 exploration (uncommitted scripts/explore_filters.py, results/explore_filters.json): 42 filters, none held on Jul-Nov after choosing on Jan-Jun; a 2R target lifts win rate to 39.7% by arithmetic, -1.6R. Not a new rule.
Owner 2026-11-03: stay on gold for this research, no silver or crude tests. Second exploration scripts/explore_more.py and explore_combo.py, also uncommitted.

2026-11-03 best combinations on gold, seen data, about 120 ideas tried, scripts uncommitted (explore_combo.py, check_combo.py): A first candle closes with the break + pullback stop + 2R: 72 trades, 51.4%, +24.6R, +$97.45, sells carry it. B first candle + stop behind the broken level + 3R: 44 trades, 47.7%, +27.1R, +$21.23, buys and sells both positive. May-Jul weak in both. Not frozen; owner decides. Clean test = gold after 1 Nov only.

2026-11-03 later: A and B frozen as doc 53 (5ca4a9e4, not pushed). Level and VWAP study after the freeze (explore_levels.py, check_levels.py, chart_versions.py, uncommitted). Best new idea: entry beyond VWAP since 18:00 New York. A + VWAP 51 trades, 58.8%, +29.6R. B + 1R room 23 trades, 60.9%, +23.8R. Not frozen. Charts chart_A, chart_B, chart_A_vwap, chart_B_room on port 8770. Owner's goal is 60%+ wins.

2026-11-03 end: 0.2-C (A + VWAP, retest label only) frozen as doc 54. Branch pushed at d5dbe90. scripts/forward.py is the paper record, run by hand; judge each version at its 30th trade. Do not retune. Charts: chart_A, chart_B, chart_C, chart_B_room on 8770.

Automated 2026-11-03: run_archive.cmd runs forward_daily.py after the 06:00 archive on home; one Telegram per new candle day; record in storage/bot-sentinel/fcr_paper; page forward.html on 8770 kept up by supervisor job fcr-pages. First scheduled run is 4 Nov 06:00 IST, check fcr_paper.log after it. Editing forward_daily.py on the branch changes what runs without touching main.

2026-11-04 start time study on 0.2-A (46 half-hour starts, after costs): nothing passed the pre-set checks, 09:30 alone made money (+16.4R), all starts lose with the first candle filter off. Owner: "if not fruit full then delete it", so all its files and the plan commit are gone. Do not rebuild it.

2026-11-04 failure review of the 72 0.2-A trades (scratch scripts only, nothing kept). Stronger engulfing did not help (about +7R vs +16.4R). Entry distance from the broken level looked strong inside the 72 (near +0.83R avg, far -0.37R) but did not replicate on the 49 refused trades or the other 45 start times, so it was retracted; do not build on it. Real causes: costs take 58% of gross (+39R to +16.4R, break-even win rate about 43%, slippage assumed); 19 of 35 losers stopped within 5 min; 5 point stop against about 23 points typical half-hour range; 41 entry facts gave no reliable predictor; exit and wider-stop what-ifs all worse. Owner agreed to a blind take/skip review of the 72 ("Yes we will") after this analysis; not built yet. Labels on the paper test dropped.

2026-11-04 blind take/skip review built: scripts/review.py and review.html on exp/fcr-break worktree (uncommitted), port 8771, tailscale serve added, hidden process started by hand and not supervised, so it needs restarting after a reboot (TG_REPO=main checkout). Marks in storage/bot-sentinel/fcr_paper/review/marks.json. Result locks marks. Owner is marking; score and reasons then decide whether a new frozen version is worth defining.

2026-11-04 review result (locked): owner took 52 (46.2%, +4.5R), skipped 20 (65%, +11.9R), rule +16.4R; random picks of 52 did at least as well 90% of the time. Skips removed 7 losses (-9.2R) and 13 wins (+21.1R). 17 of 20 skips were "Against the trend" (64.7%, +9.6R); "With the trend" takes 40.9%, -1.7R. No new version comes from this. Awaiting owner on whether to delete the review tool.

**18 Nov 2026:** the owner chose to keep FCR as an experiment only. Its daily paper record, Telegram message, 8770 page server and home tile were removed from Sentinel (aa5ce572, doc 81). The record has stopped; it had not run on the T40 since 11 Nov (missing worktree). It is listed under Experiments via ~/sentinel/tg-fcr.

**21 Nov 2026: DELETED (owner "yes remove"):** branch, GitHub branch and T40 worktree removed; one line in doc 81 §7. Nothing of it is left to run.
