TradeGenome Sentinel — Master To-Do List
Product roadmap · CoinDCX XAU-USDT first · Strategy-discovery architecture · Read-only until separately authorized
The objective is to build a working AI scalping analyst, not spend months writing specifications and not build a bot locked to liquidity, EMA, or any other single strategy.
This checklist separates what we have already built, what is blocked, what comes next, and what is required for a usable product. It also preserves the most important architectural boundary: the existing Senior EMA Coach stays frozen and independent.
Status update — 2026-10-26 (added by Claude): CoinDCX lots (`38_COINDCX_LOTS.md`). Owner trades several entries
into one netted CoinDCX position and wants each managed separately.
- [x] Step 1 (read-only): each entry order its own lot / journal trade (from 2026-10-26), its own SL / TP orders
  matched by quantity, closes to the linked lot else oldest first, checks (left-over order, over-covering, no stop,
  position TP / SL over several lots) on the page and Windows / Telegram, per-lot P&L and "if hit" amounts.
- [ ] Verify Step 1 on the first real two-lot position.
- [ ] **Step 2 — LATER, owner go-ahead required:** 2a Sentinel auto-cancels a closed lot's left-over order (OCO);
  2b places a lot's SL / TP. Reverses the read-only rule; separate trade key, one-action allow-list, kill switch
  (default off), dry-run first, audit + Telegram per action. Full plan in doc 38 "Step 2".

Status update — 2026-10-21 (added by Claude): trader decision view. Owner goal: "a valid FVG / OB and a valid
rejection, so that in one view the trader can decide to enter or not". Design, problems found (ref.png … ref4.png),
decisions Q1–Q8 (delegated to Claude by the owner) and the full to-do list: `32_TRADER_DECISION_VIEW.md`.
Implemented 2026-10-21, uncommitted.
- [x] A · Readability: every chart object named, plain-language hover tips, marker words, one colour per meaning.
- [x] B · Zones as boxes from the candle that made them; lifecycle; distance / expiry filter.
- [x] C · Trading view (default) / Analysis view; "On this chart" list; rejection marks to Analysis view only.
- [x] D · `ez-0.2` valid rejection (left and came back, wick ≥ 25 % in, rejection shape, first return) beside ez-0.1;
  Stage A `stagea-0.2`; development backtest on both markets: it cleans the chart (≈ 95 % fewer marks) but does **not**
  improve outcomes (doc 32 §6). [ ] D5 owner chart review open.
- [x] E · Decision card (setup / wait / nothing to do), setup lines, near misses, trackers record both chain rules.
Also (2026-10-20, doc 31): natural gas profile, data, viewer (:8768), no-trade / closed-window fill (D-NG6/7/8) and
its Stage A chain retest (21 trades, inconclusive); Stage A forward trackers on both markets.

Status update — 2026-10-17 (added by Claude): P4 oracle remediation. sr-0.3 was implemented and run on
2026-10-16, uncommitted. The CTO then accepted D1, revised D2 to option (b) (sr-0.4: seed-instant rank, frozen)
and kept the 265 cases UNEVALUABLE.
- [x] sr-0.2 regression: byte-identical replay.
- [x] sr-0.4 implemented and validated: oracle 0 discrepancies, P6 trades identical.
- [x] S4-8 expectation amendment: CTO-approved 2026-10-17, recorded post-run and re-checked (`22_…` §6.6).
- [ ] PO-1 … PO-5: CTO provisional decisions taken (PO-1, PO-2 = D, PO-3). The draft specification and acceptance
  criteria are in `26_…`, awaiting approval. Proposal and quantified alternatives are in `25_…`
  (2026-10-17), awaiting CTO / product owner; open items PO-1 … PO-5.
- [ ] S-10: which run is authoritative. The decision package is in `27_…` (2026-10-17). Recommendation C: base =
  sr-0.4; authority stays sr-0.2 until sr-0.5 is accepted; awaiting CTO.
- [ ] ST-3 / BT-3 owner decision.
Record: `22_PRE_P7_GATE_RECORDS.md` §6. P6 is not accepted and P7 is not authorised.

Status update — 2026-10-15, updated in the evening for P6 and the SIM-OW-1 closure (added by Claude; the checklist below is the owner's original list, left as written)
- Phase 0 (data gate): PASS on lq-0.2 … lq-0.5 (`02_3_STAGE2_GATE_PASS.md`).
- Phase 1 (Market Observer): exit PASS, owner-delegated, 2026-10-13 (`10_OBSERVER_REPLAY_REVIEW_LQ05.md`).
- Phase 2 (Opportunity Researcher) = architecture `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` P1–P11:
  - [x] P1 module specs (sweep_reclaim, breakout_retest) · [x] P2 instrument/context · [x] P3 engine core
  - [x] P4 both modules on gated data (current: sr-0.2 + bo-0.2 on eng-0.2)
  - [x] P5 candidate review — CLOSED 2026-10-15 by owner sign-off: authoritative run `p4_fbb36b5102a1`, 45 delegated
    verdicts accepted (all correct); O-2 kept as a documented limitation (`12_…` §18 "P5 close-out")
  - [~] P6 simulator + costs + plan + metrics (development only). **Built and run 2026-10-15. SIM-OW-1 closed; P6
    overall acceptance NOT yet decided by the owner.**
    - Spec: `15_P6_SIMULATION_SPEC_SIM_0_1.md`. Owner-approved (§17); implementation record §18.
    - Run: `p6_682c7a465b785170`, plan hash `682c7a465b785170`.
    - Automated: Sentinel Python 461 passed (incl. 75 P6 tests; the independent simulator oracle agrees record for
      record); PHP 13 passed.
    - [x] **SIM-OW-1, the owner chart spot-check: CLOSED 2026-10-15 by owner decision, with a documented
      limitation** (`15_…` §18.6). It is closed as an owner-reviewed mechanics check: 3 Pass, 2 Unable to verify,
      0 Discrepancy, 0 Missing.
      - The two stop exits (`77b7bf87`, `2ba8090b`) are corroborated by repeated CoinDCX data but not independently
        verified against a different provider. They **remain Unable to verify**; they were not converted to Pass.
      - The closure does not prove strategy profitability or independently validate the market feed, and it does not
        accept P6. All 8 append-only review records are preserved unchanged.
      - Reference: `17_P6_SIM_OW_1_REVIEW_SHEET.md`, 5 trades. Claude's data-level re-walk agrees, which is not a
        chart observation.
      - Tool: the viewer's **P6 Trade Review** panel (`11_LIVE_VIEWER.md` §11): search, open at the entry, Jump to
        exit, append-only Pass / Discrepancy / Unable to verify records. Built 2026-10-15; viewer-only; 497 Python
        tests pass.
    - Results are provisional ("development · provisional · not evidence"). 45 SETUPs (sr 7 / 6 trades, bo 38 / 32
      trades) is below lq-0.1 §5's 50-development-trade requirement, so under that rule both modules are inconclusive.
      **No promotion.**
  - [ ] **P6 overall acceptance:** an owner decision, pending. It is separate from the SIM-OW-1 closure.
  - [ ] **Mandatory before P7:** the O-2 scratch measurement; the full ST-3 / BT-3 independent module oracle. P7 is
    not authorised.
    - O-2 scratch measurement: **measured 2026-10-15, pending owner review** (`18_O2_SCRATCH_MEASUREMENT.md`). Under
      "absorb only into an open survivor", 0 of the 20 reach SETUP under both readings. The SETUP set is unchanged
      (45). O-2 itself is unchanged.
    - ST-3 / BT-3 oracle: **run 2026-10-16, pending owner review** (`19_ST3_BT3_MODULE_ORACLE.md`). It agrees on all 45
      SETUPs and all 40,412 decision classes. Two discrepancies were found for owner decision, neither changing a
      SETUP: D1 (10 sr candidates) and D2 (2 extra candidates).
  - [ ] Sweep-only (sr) and run-only (bo) baseline specification (P6 G-24): outstanding, before P7
  - Open, undesigned: module-level UNEVALUABLE channel (required before P8); version-independent rank tie-break;
    `eng-0.3` re-assessment before P8 (P6 G-1)
  - Unchanged: no live execution, no broker connection, no validation or holdout access, no commits without the owner

Current project status
Data foundation
Gate blocked

Research strategy
Not started

Senior Analyst UI
Concept defined

Live execution
Out of scope


Latest reported state: 82 liquidity-bot tests passed. The data-quality gate still requires a policy decision and a versioned re-run. Passing tests does not mean the gate has passed.

Phase 0 — Establish the trustworthy foundation
First priority
Data-quality checklist
0/6

[ ] Approve and document the session-aware lq-0.2 policy
Define treatment of weekend closures, daily breaks, mixed buckets and open-market gaps. Preserve lq-0.1 unchanged.


[ ] Apply the January history cut
Use 2026-01-19 12:00 UTC as the earliest permitted source history for new research; preserve original files and provenance.


[ ] Specify history-dependent behaviour
Define causal rules for structure state, swing confirmation, liquidity taken status, POI touch/invalidation, level age and expiry across closures and invalid gaps.


[ ] Re-run DQ-1 through DQ-9
Recalculate development, validation and holdout eligibility, including history-dependent exclusions against the unchanged 2% limit.


[ ] Verify reproducibility
Record dataset ID, file hashes, environment, tzdata version, commands, gate results and all exclusion reasons.


[ ] Review the gate before advancing
If any material check fails or remains unevaluable, keep the project blocked and fix the cause; do not relax thresholds.


Interactive checklist for planning; checking an item here does not alter your repository or certify that the work was completed.

Exit condition: the revised specification is reviewed, the reproducible gate passes, and you approve moving to the next phase.
Phase 1 — Build the Market Observer
The Observer establishes facts. It must not make trading decisions just because it detects a pattern.
Market Observer checklist
0/8

[ ] Time-aware market data
Validated OHLCV, completed-bar boundaries, missing-data handling, source timestamps and immutable provenance.


[ ] Trend and market regime
Measure trending, ranging, compression, expansion and transitions without assuming a single classifier works everywhere.


[ ] Swing and structure facts
Confirmed highs/lows, breaks, transitions and protected levels, with exact confirmation timestamps.


[ ] Liquidity facts
Potential liquidity levels, equal highs/lows, sweeps, reclaims and sustained runs. These are features, not mandatory trade rules.


[ ] Price-action features
FVGs, order blocks, retests, rejection candles, breakouts and failed breakouts, each with explicit definitions.


[ ] Momentum and volatility
EMA, candle ranges, ATR, volume and other candidate features with documented calculations.


[ ] Point-in-time verification
Every fact must be reproducible using only data available at its recorded time; test truncation invariance.


[ ] Visual fact review
Replay selected historical periods and compare detected facts with charts before measuring trading outcomes.



Exit condition: facts are tested, time-correct, reproducible and visually reviewed. No opportunity engine is allowed to hide data uncertainty.
Phase 2 — Build the Opportunity Researcher
This is where the bot begins discovering what might be worth trading.

2.1 — Create a candidate library
Candidate families to test, not assumptions of profitability.
- Trend pullback and continuation
- Breakout and breakout retest
- Liquidity sweep and reclaim
- Reversal after a structure change
- Momentum expansion
- Range rejection and mean-reversion hypotheses
- FVG/OB-based entries and combinations with other evidence
- No-trade and conflicting-evidence scenarios




2.2 — Give each candidate its own lifecycle
Detect → Developing → Awaiting confirmation → Actionable candidate → Triggered → Closed, invalidated or expired.
Every transition has a timestamp and reason code. A candidate cannot be entered retroactively after a favourable move.




2.3 — Compare candidates fairly
Evaluate competing approaches on comparable data, with the same cost assumptions and evaluation periods. Test features individually and in combinations; remove features that do not add reliable value.




2.4 — Create the opportunity-ranking engine
Rank candidates by current evidence, counter-evidence, historical performance in comparable conditions, execution feasibility, remaining target room and risk. Keep uncertainty visible. Do not equate a ranking score with a probability of success.



Exit condition: the system can generate multiple explainable candidates and a justified WAIT result, with no claim that a strategy has an edge until testing supports it.
Phase 3 — Build the Research and Validation Engine
This phase determines whether the bot's ideas deserve trust.
Research checklist
0/8

[ ] Historical replay
Replay candles in chronological order. Facts and decisions must become available only when they could have been known.


[ ] Execution simulation
Use eligible entry times, realistic stop/target handling, gaps, partial fills where modelled, and conservative ordering when intrabar sequence is unknown.


[ ] Cost model
Apply verified CoinDCX fee rules, spread and slippage assumptions. Keep uncertain contract multipliers and currency conversions explicitly unresolved.


[ ] Performance measurement
Report net expectancy, profit factor, win rate, average win/loss, drawdown, losing streaks, trade count and uncertainty.


[ ] Market-condition analysis
Break results down by trend/range, volatility, direction, session and other relevant regimes. Identify where an edge fails.


[ ] Out-of-sample validation
Freeze experiment definitions before validation. Use holdout once, preserve failed experiments and track every configuration version.


[ ] Sensitivity testing
Test whether results survive reasonable changes to parameters, costs, slippage and execution assumptions.


[ ] Candidate promotion
Promote only candidates that meet predefined criteria; otherwise label them rejected, inconclusive or requiring more evidence.



Exit condition: each promoted candidate has an auditable research record and evidence that survives the agreed tests. Profitability is not guaranteed.
Phase 4 — Build the TradeGenome Sentinel interface
The interface must tell you what matters now—not bury you under dozens of indicators.
Sentinel — Opportunity Brief
Illustrative UI specification

CURRENT ASSESSMENT
Potential opportunity / WAIT
CoinDCX · XAU-USDT · Assessment timestamp · Data freshness

Market context
Market regime
Trending / Ranging / Transition


Data quality
Valid / Degraded / Unavailable



Best-supported candidate
- Candidate type and direction
- Current entry condition and eligible price area
- Target(s), invalidation and potential net reward/risk
- Evidence supporting the idea
- Evidence against the idea
- Historical evidence for comparable conditions
- Confirmation, cancellation and expiry conditions
  What to watch next
- The next event that could improve or weaken the setup
- What would change the current assessment
- Why the bot is waiting, if no candidate qualifies
  Every price, score, confidence measure and performance statistic must be sourced from live data or clearly identified research results. No fabricated live values.

Implementation tasks:
- [ ] Create the market overview and multi-timeframe chart panels.
- [ ] Add an opportunity scanner that can show multiple candidate types.
- [ ] Add an evidence-for/evidence-against panel.
- [ ] Display entry, target, stop, costs and invalidation clearly.
- [ ] Distinguish live observations from historical research metrics.
- [ ] Explain WAIT with actionable reason codes.
- [ ] Display data freshness and degraded-data warnings prominently.
- [ ] Log the exact assessment presented to the user.
- [ ] Keep the interface responsive and useful without requiring every panel to be open.
- [ ] Validate the interface against real replay cases before connecting it to live monitoring.
Phase 5 — Forward shadow mode
No live orders.
- [ ] Connect the read-only CoinDCX data feed.
- [ ] Monitor data freshness, disconnects, gaps and clock alignment.
- [ ] Record each assessment, supporting facts, candidate state and timestamp.
- [ ] Record simulated entry eligibility and subsequent price path.
- [ ] Include costs in simulated outcomes.
- [ ] Compare shadow outcomes with historical expectations.
- [ ] Measure missed opportunities, false positives, invalidations and stale signals.
- [ ] Review the results at predefined intervals without silently changing parameters mid-test.
- [ ] Revalidate any material rule change as a new candidate version.
Exit condition: live behaviour is reproducible, useful, and consistent enough with research to justify a separate decision about any future execution integration.
Phase 6 — Add external market context
This is deliberately later, after CoinDCX analysis works.
- [ ] Investigate supported and permitted ways to obtain OANDA XAU/USD data.
- [ ] Evaluate whether your TradingView XAU/USD reference can be integrated through an authorised data source or a manual reference workflow.
- [ ] Record source, timestamp, price basis and freshness separately for each market.
- [ ] Compare CoinDCX XAU-USDT with global gold without assuming their prices or candles are interchangeable.
- [ ] Test whether external context adds useful predictive or risk-management value.
- [ ] Add other sources only when a measured need justifies the added complexity and cost.

Project-wide engineering checklist
These tasks apply throughout every phase.
- [ ] Keep the new bot isolated under bots/tradegenome_sentinel/ (Sentinel package name, chosen 2026-10-13).
- [ ] Keep the Senior EMA Coach and its frozen rulebook untouched.
- [ ] Version market-fact definitions, candidate hypotheses and research configurations independently.
- [ ] Preserve raw data and experiment outputs; never silently overwrite history.
- [ ] Require deterministic tests for time boundaries, state transitions and data-quality failures.
- [ ] Keep all secrets out of source control; initially use read-only data access.
- [ ] Log failures and provide a useful explanation rather than silently continuing with invalid data.
- [ ] Avoid building abstractions or documents that do not unlock the next implementation milestone.
- [ ] Review tests, diff and reports at each stage.
- [ ] No commits, pushes, live orders or execution credentials without explicit approval.
The immediate work order
1. Complete Stage 2.2
Review and explicitly approve the lq-0.2 policy and January history cut, then have Opus implement the versioned spec, tests and gate rerun.



2. Review the new gate report
Check the actual exclusion percentages, history-dependent state tests, January leakage and dataset fingerprints. Do not advance while a required check remains blocked.



3. Build the Market Observer
Start with reusable, verified facts and visual replay. Do not immediately implement a large strategy engine.



4. Start opportunity research only after fact review
Compare multiple candidate approaches with controlled experiments. Promote none unless the evidence supports it.



The full checklist is intentionally staged: it gives Opus clear implementation tasks and exit criteria without asking it to build the entire product in one pass.
My recommendation is to use this as the master delivery checklist for TradeGenome Sentinel, with the current gate as the only immediate priority. The first meaningful product milestone is not a BUY/SELL signal; it is a trustworthy Market Observer that can explain what it sees.



in E:\laragon\www\tradegenome\docs\AiBot\TradeGenomeSentinel\img

folder we have the refrence image of dashboard and logo or icon of bot