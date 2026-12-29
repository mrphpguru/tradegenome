# 81 · Strategy creation, going live, retirement and deletion (standing rule)

Status: **rule from 18 Nov 2026 (owner: "please update the rule of strategy creation and deletion and must follow").**
It applies to every strategy we have and every one we add. It works with doc 48 (strategy library), doc 49 (strategy
tracking) and doc 76 (session analysis).

**Which way does a strategy go (29 Dec 2026)?** This page is for hand-written strategies. A strategy made in the builder follows doc
[116](116_BUILDER_AND_SENTINEL.md): builder → Start paper → Sentinel → Stop.

Owner, 18 Nov 2026:
- When an experiment shows no edge and we do not plan to go live or archive, we delete it. So an experiment must have
  no relation with Sentinel: deleting its folder and branch removes it from the system completely.
- Once a strategy is live, its research and backtest come under the live strategy, not under Experiments.
- A live strategy may be retired.

## 1 · The states

```
plan ──► EXPERIMENT ──► LIVE ──► RETIRED
             │            │
             ├─► ARCHIVED  └─► (deleted)
             └─► DELETED
```

| State | Where it lives | Home page | Sentinel |
|---|---|---|---|
| **Experiment** | `exp/<name>` branch + `../tg-<name>` worktree, folder `research_<topic>_<date>` | Experiments | nothing |
| **Archived** | the same branch and worktree, untouched | Experiments | nothing |
| **Live** | engine in Sentinel; research under `strategy_library/entries/<id>/research/<name>` on main | Strategies page (with a research link) | engine, alerts, registry, baseline |
| **Retired** | research, baselines and record kept in the library entry; registry status `retired` | Strategies page, marked retired | no engine, no alerts |
| **Deleted** | gone; one line in §7 | — | — |

A state belongs to one **strategy × market**. EMA5 can be live on gold and retired on silver.

## 2 · Creating a strategy (plan → experiment)

1. **Plan first, no code.** The rule in plain words, with a name and one worked example. The owner reads it (doc 80
   is an example).
2. **Experiment in isolation.**
   - All code, data and pages go in the research folder on its own branch and worktree.
   - On the T40, the worktree belongs to the live repo (`~/sentinel/tradegenome`), sparse, so it lists itself on the home
     page.
   - The pre-registration (pass line, data, periods) is committed before any result is read.
   - A random-direction control is part of every test.
3. **The experiment never touches Sentinel.**
   - It may **read** Sentinel's code and data.
   - Sentinel never imports, runs, schedules, shows, alerts or stores anything from it: no tracker jobs, viewer
     switches, alert flags, trade-tag choices, registry rows or Laravel enums.
4. **Neutral building blocks.**
   - If the experiment needs a new reusable piece (a bias reader, a liquidity check, a structure fact), it goes into
     Sentinel as a shared module with a **neutral name**, never named after the strategy.
   - Deleting the strategy must never touch it. Lesson: `stage_a_bias.py` outlived Stage A and still carries its name.
   - **Sessions and time windows (thumb rule, owner 17 Dec 2026):** every session, range or market-hours window the
     strategy uses comes from the global session catalog (`config/sessions.json`, doc 75); one it needs that is missing
     is added there first (SC-1 R17).

## 3 · The end of an experiment (the owner chooses)

| Choice | What I do |
|---|---|
| **Go live** | §4 |
| **Archive** | Nothing moves. The branch and worktree stay, and it stays under Experiments to research more later (Sweep + shift, 18 Nov 2026). |
| **Delete** | §6 |

## 4 · Going live

1. **Live engine in Sentinel**, written fresh, with **parity** to the research. Example: the EMA5 silver baseline gave
   536 = 536 trades.
2. **Registry and baseline:**
   - `strategies/registry.json` with `since`, per-market settings and evidence;
   - the baseline built from the live engine's own code;
   - the session table (doc 76).
3. **The research moves under the live strategy:**
   - copy the research folder to `docs/AiBot/TradeGenomeSentinel/strategy_library/entries/<id>/research/<name>` on
     main (the folder loses its `research_` prefix, so it is no longer listed as an experiment);
   - set `markets.<key>.research` in the registry, so the Strategies page links to it;
   - point the strategy's doc at the new place.
4. **Then delete the experiment branch and worktree** (§6 steps 1–3). The research now lives on main.
5. **Grade study (THUMB RULE, owner 10 Dec 2026: "for every strategy we have and every new one we deploy").** Each
   strategy × market going live gets a grade study the same day (doc 106 §6, method in
   `strategy_library/GRADE_STUDY_2026-12-14.md`): the facts that held in both backtest halves (and on paper once it has
   10 a side) become its recipe in `config/setup_grades.json`; when none holds, a dated `studied` line says why. The
   registry's `conditions` carry `grade`. The grade table, drift check, daily Lens alert and ⭐ Full / Half follow by
   themselves. A test (`test_every_live_strategy_market_has_a_grade_study`) fails a live cell without either.

## 5 · Retiring a live strategy (strategy × market)

1. **The owner decides**, with the reason (for example: the paper record after 30 trades is below the backtest).
2. **Planned code removal.**
   - List every file that serves only this strategy on this market: engine, alerts pass, viewer panel, trade-tag
     choice, jobs. The owner approves the list before anything is removed.
   - Shared pieces stay.
   - Run the tests, then deploy and restart the jobs involved.
3. **Keep the record:**
   - the registry status becomes `retired`, with `retired` (date) and `reason`;
   - the baseline, the paper / live / real record and the research stay in the library entry;
   - the Strategies page shows it as retired.
4. **Retired, and later delete?** That is the owner's choice. Then the library entry and registry rows are removed too,
   and one line goes into §7.

## 6 · Deleting

1. Check the worktree is clean and every commit is pushed (`git status`, `git log origin/<branch>..HEAD`).
2. `git worktree remove ../tg-<name>` and `git branch -D exp/<name>` in **every** clone on the T40: the live repo
   `~/sentinel/tradegenome` and the working copy `~/work/tradegenome`.
3. `git push origin --delete exp/<name>`. Other machines (home PC, office) drop it on their next
   `git fetch --prune` + `git branch -D`.
4. If it ever reached Sentinel (it should not, §2.3), do the planned code removal of §5.2 first.
5. Add **one line** to §7: name, dates, result in one sentence, why it was dropped. No code and no branch. This line
   stops us testing the same idea again.

## 7 · The register

### Live

| Strategy | Markets | Research (under `strategy_library/entries/`) |
|---|---|---|
| EMA5 snap-back 0.6 | gold, silver | `ema5-snapback/research/gold_2026-10-30` · `ema5-snapback/research/silver_2026-11-17` |
| EMA buy 15M 1.0 | gold | `ema-buy-15m/research/ema_buy_reverse_2026-11-01` |
| EMA200 trendline F1 | gold | `exp/gold-trendline`, only on the home PC (to push and move, §8) |
| FVG after CHoCH A | natural gas, crude | `ng-fvg-choch/research/natgas_choch_2026-11-04` (the daily paper records run from its `scripts/`) |
| Asia box breakout 1.0 | gold | `asia-box-breakout/research/asia_sweep_london_2026-12-08` (live 9 Dec 2026, doc 105; `exp/asia-sweep-london` deleted) |
| Asia sweep FVG 5M 1.0 | gold | `asia-sweep-fvg/research/research_asia_sweep_fvg_2026-12-10` (live 11 Dec 2026, doc 112; `exp/asia-sweep-fvg` deleted 11 Dec, owner "Sure"; last tip 906c41d3) |
| News bracket 1.0 | gold, silver | `news-bracket/research/news_event_2026-12-10` (live 10 Dec 2026, doc 107; `exp/news-event` deleted) |

### Archived (Experiments)

- **EMA 5/9 cross hammer 0.1** (all six markets, 1M/3M/5M scalp): no edge on development (596 configurations, none passes; before fees a coin flip). Archived 29 Nov 2026 (owner: "we will come back to test again"). Branch `exp/ema-5-9-hammer`, worktree `~/sentinel/tg-ema-5-9-hammer`, folder `research_ema_5_9_hammer_2026-11-29`.

### Finished, waiting on the owner (archive or delete)

- **SMC sweep → CHoCH → order block + fib zone 0.1** (15M; NIFTY 5 years + crude, gold, silver, natgas): FAIL. NIFTY 229 trades, PF 0.60, −52.5R, below the same-risk random median, lost every year; the order block made it worse than the plain 50 % fib. Branch `exp/smc-ob-ote`, worktree `~/sentinel/tg-smc-ob-ote`, folder `research_smc_ob_ote_2026-12-05` (REPORT.md). 5 Dec 2026.

- **NIFTY edge scan** (72 fixed cells: gaps, time of day, weekday, expiry, after big days, opening range, overnight, trend; 1M 2021–26, half discovery / half confirmation): no confirmed edge. Only "hold overnight" was shortlisted (t 3.4) and it failed confirmation (t 1.2, faded in 2024–26). Branch `exp/nifty-edge-scan`, worktree `~/sentinel/tg-nifty-edge-scan`, folder `research_nifty_edge_scan_2026-12-05`. 5 Dec 2026.

- **RSI 52/32 NIFTY (developer's rule: sell quarterly option on 1h RSI, 500-point monthly hedge) — check of the developer's trade list**, not yet our backtest: list adds up (+5,321 pts, 141 trades, Dec 2021–Aug 2026, no costs); prices are real market prices (all in NSE bhavcopy, 155/158 big gaps follow NIFTY, live hedges match within 0.1); 120/141 entries on our signal candle; ~12 losing signals never traded (≈ −560 pts); one wrong price (5.38, ≈ +64); costs ≈ 1,040 pts. Closing-price estimate of every signal ≈ +2,400 before costs, ≈ +1,300 after. Branch `exp/nifty-rsi-5232`, worktree `~/sentinel/tg-nifty-rsi-5232`, folder `research_nifty_rsi_5232_2026-12-06` (README.md). 6 Dec 2026. Next on owner's choice: full backtest + paper-forward (needs quarterly/monthly NIFTY intraday capture).

### Deleted (one line each)

- **FCR Break and Retest 0.1** (gold): 121 trades, 24 % won, −29.6R, no edge. Branch `exp/fcr-break` and worktree deleted 21 Nov 2026 (owner: "yes remove").
- **Sweep + shift ss-0.1**: no candidate on six instruments. `exp/sweep-shift` deleted 21 Nov 2026 (owner).
- **Structure engine research** (trader-structure 0.1 → 0.2b, swing naming, the 15M labels, specs 41–45): never promoted. `exp/structure-15m` and worktree deleted 21 Nov 2026 (owner).
- **Crude EMA5 book 50 % + trail** (C / B / D vs 1R): no style passed. `exp/ema5-crude-trail` and worktree deleted 21 Nov 2026 (owner).
- **P4 opportunity modules sweep_reclaim sr-0.1 … 0.5 and breakout_retest bo-0.1 / 0.2**, their P4 ledgers, P6 simulation and review panels (Phase 1 research, docs 12–22): removed from main 21 Nov 2026 (owner); the zone layer keeps `research/zones01`, `research/simulate.py` and `research/metrics.py`.

Also deleted on 18 Nov 2026 (setup work, not strategies): `feat/silver` and `feat/crude`, the earlier silver and crude
market branches (naming-0.1 bias). Silver and crude run on main with struct-0.1, as gold and natural gas do (owner
rule, 3 Nov 2026).

### Retired

None yet.

### Deleted

| Strategy | Dates | Result | Why |
|---|---|---|---|
| SBR · Sweep · Break · Retest (formerly Stage A) | 20 Oct – 18 Nov 2026 | Gold backtest: sbr-0.1 37 trades, 4 won, −37R; sbr-0.2 5 trades, 0 won | No edge. The owner did not want it; code, jobs, alerts, tag and the `exp/sbr` branch were removed. Spec kept in doc 74. |
| Four Green Break 0.1 / 0.2 (gold 5M, doc 51 on its branch) | 2 Nov – 18 Nov 2026 | All gold data 9 Jan – 1 Nov: 1,131 trades, 29.1 % won, −232.9R, PF 0.73; every period and month negative | No edge (near flat before fees). Branch `exp/four-green-break` deleted 18 Nov 2026. |

## 8 · Still to bring in line

- **EMA200 trendline F1:** push `exp/gold-trendline` from the home PC, then move `research_gold_trendline_2026-11-09`
  to `strategy_library/entries/ema200-trendline/research/` (§4.3) and delete the branch.
- Done 18 Nov 2026:
  - EMA5 silver, EMA5 gold and EMA buy 15M (from `exp/ema5-silver` and `exp/ema5-snapback`, both branches deleted);
  - FVG after CHoCH (from `research_natgas_choch_2026-11-04` on main; the archive jobs and the Strategies-page links
    were updated).
