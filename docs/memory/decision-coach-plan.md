---
name: decision-coach-plan
description: "18 Nov 2026: Decision Coach (doc 79, tool for every strategy) and Sweep + shift (doc 80, a strategy) planned; clickable mockup; no code yet"
metadata:
  node_type: memory
  type: project
  originSessionId: 134b77c5-3f17-4c9d-b5b3-c9dd0460ccaa
  modified: 2026-11-18T03:12:29.747Z
---

On 18 Nov 2026 the owner asked for Trading view to become a "self decision coach". It was split in two:
- **Doc 79, Decision Coach:** not a strategy; it covers every live strategy.
  - Five beats Day→Focus→Trust→Trigger→Self and a READY / WAIT / STAND ASIDE verdict.
  - The three numbers (stop, target, R:R) and size from the wallet + risk % per instrument, with a Default row for new instruments.
  - Hard limits; allowed strategies per instrument; Take/Skip; decision log; weekly /coach.
  - A 🧭 coach line added to the strategies' Telegram READY messages.
  - Phases C1–C4.
- **Doc 80, Sweep + shift (`sweep-shift`, ss-0.1):** a new strategy at lifecycle step 1.
  - 8 variants: CHoCH/MSS × close/FVG retest × 15M/15M+1H.
  - Pre-registered: the best development variant per instrument (≥30 trades) is the only one tested on sealed data; the random control must be ≤5 %.
  - Differs from SBR, which was parked with no edge.
- **Mockup:** docs/AiBot/TradeGenomeSentinel/mockups/79_coach_cockpit_mockup.html, served on the home page via /doc/TradeGenomeSentinel/…; the #tab hash opens a screen. Committed at df0f2459.

Owner answers: everything common to all instruments; counter-trend is an option; Telegram READY yes; the R:R ≥ 1.5 rule stays.

**Risk management, 18 Nov (owner: "most important"), doc 79 §4, f1d54cde:** every READY carries a trade plan, taken from the strategy's tested plan first and your default plan otherwise.
- Stop: the strategy's structure stop, never tightened.
- Exit plans: Full / Partial + trail / Trail only, picked only from measured options (trail/replay.json; EMA5 gold n=640 is about flat on every plan).
- R:R minimum: liquidity-target plans only. Option (a) was agreed, so this is no longer open.
- Size = fixed risk ÷ stop, then capped by total open risk 2 %, same-direction group 1.5 % (metals / energy / crypto), margin and the exchange minimum (never raise risk), and halves for a partial plan.
- Brakes: daily −3R; 3 losses → half risk; week −6R → half; month −10 % → stand aside; flag averaging down.

**Sweep + shift research done, 18 Nov:** the owner's answers were Asia high/low yes, windows kept, 3M only, crypto included. Branch exp/sweep-shift, worktree ~/sentinel/tg-sweep-shift (sparse), results 112333ad.
- NO CANDIDATE on all 6 instruments; too rare (gold: 1 trade in 10 months).
- Metals/energy: 24 of 24 trades lost. BTC lost on every variant.
- Causes: the 15M trend filter, rare 3M CHoCH/MSS, far liquidity targets.
- The owner suggested retiring SBR into Sweep + shift. I recommended keeping the research record and removing SBR's dead code only with the owner's OK (the file list is to come; SBR is spread across the alerts engine, the viewer chain/Stage A, the tracker jobs and ops scripts; keep stage_a_bias, liquidity facts, structure events).

**C1 plan written 18 Nov (doc 82, a15f6c91):** a neutral coach/ package (rules, size, setups adapters over each engine's past/scan, beats, plan, verdict), /api/coach in the viewer, rules.json written by home with /rules, coach.js card in Trading view, then a shadow week. Owner decided 18 Nov (§8): 1b live wallet BALANCE through a new read-only signed call in account/client READ_ONLY → logs/account_wallets.json, with a 15-min staleness fallback; rules page /rules on home 8760; ATR band 0.6×–2×; the day from 05:30 IST with R + money daily stop; default plan 50 % at 1R → SL to entry → trail 3M swings. Step 1 is DONE (18 Nov, b14cb67e): account/balances.py (CoinDCX GET /exchange/v1/derivatives/futures/wallets, read once a minute in the account sync loop → logs/account_wallets.json, gitignored), coach/rules.py (versioned rules.json, one writer: home /api/coach/rules; /rules page). Default plan: owner chose B · R-steps (rules version 2, code default). Step 2 is DONE (coach/size.py, pure; it mirrors TV.size; 12 tests). Step 3 is DONE (coach/setups.py: ready/open from the alert-loop state trades, forming from the engines' scan(); the live check matched Telegram to the tick). Step 4 is DONE (d6fcbf00: coach/plan.py, beats.py, answer.py; 8 tests incl. vocabulary guard; 36 coach tests). Step 5 is DONE (2ee6c843 + ee7fd0f3): coach/inputs.py, viewer/coach_api.py (/api/coach, once a minute), viewer/static/coach.js (Trading view Live only: side panel card, deck verdict, chart lines, position-card plan steps); deployed to all viewers 18 Nov 14:07 IST. First live answer: daily stop reached, month −23.7 % (stand aside). Owner add 18 Nov: other markets' setups show on every Live page (/api/coach/others; answers computed in the background). Step 6 shadow week STARTED 18 Nov 15:40 IST (a96949af): viewers append storage/bot-sentinel/coach/shadow/<mk>/<date>.jsonl (start row + changes only); report = `python -m bots.tradegenome_sentinel.coach.shadow report --days 7` on the T40 (live repo). REPORT DUE 25 Nov: run it, explain each mismatch, commit the shadow data, then C2. Open with owner: rules v1 (18 Nov) set news_min, against_15m, rr_min to SOFT, not hard as agreed — confirm.

**Open:** park Sweep + shift vs an ss-0.2 judged on forward data only; the SBR code removal list.

**Why:** the owner wants to see before coding, and to plan before building (strategy lifecycle).
**How to apply:** next is the detailed C1 plan (after the owner's mockup feedback), and in parallel the doc 80 research in exp/sweep-shift with a sparse worktree on the T40. Related: [[strategy-lifecycle]], [[session-analysis-rule]], [[feedback-research-pattern]].

20 Nov 2026 (owner yes): the month brake now measures from the account record (coach/inputs.month_ledger): month
trading result ÷ (balance on the 1st + brought in this month, less taken out), USDT at the live rate; falls back to the
old base only when the record can't be read. November base ₹33,443 → −24.6 % (still past −10 %).
