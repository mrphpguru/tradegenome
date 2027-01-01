# SB-4 · The strategy factory: any video in, a verdict out, with almost no human in between

Status (27 Dec 2026): **P1 to P4 BUILT and live** (§7a to §7f); what is left is in §7d. The builder today: SB-5.
First written as a **PLAN, 18 Dec 2026** (owner: "think of the universe of strategy; how to build a base for all in few steps;
minimum human intervention; engine builds all with AI; fit TradeGenome / Sentinel for backtest, paper, live; go deep,
surprise me; don't just agree"). No code until the owner says so. Builds on SB-1 (the frozen universal grammar), SB-3
(rule blocks, builder, IR v1), doc 110 (strategy factory, speed rule), doc 113 (bench), doc 81 (lifecycle), doc 75
(sessions), doc 106 (bias + grades), the News Risk Engine (doc 62) and the Option Strategy Lab design.

**Mockups:** [119 factory](../AiBot/TradeGenomeSentinel/mockups/119_strategy_factory_mockup.html) strategy factory: video in, verdict out (partly). Owner's words: [mockup list](../AiBot/TradeGenomeSentinel/mockups/README.md).

## 0 · Where I disagree (so this is not just agreeing)

1. **The 5 blocks (Universe · Trigger · Execution · Exit · Filter) are a good SCREEN, not the base.** A screen is for
   people. The base must be something a machine can write, check, test and run without a person. We already froze
   that base in July: SB-1's grammar (Objects → Signals → Expressions → Conditions → Actions, plus AGGREGATE and SET).
   Our IR v1 "blocks" are not that grammar; they are 15 ready-made shortcuts. Keep adding shortcuts per video and we
   are back to "one block per video", which the owner already rejected on 14 Dec.
2. **Categories are labels, not structure.** Breakout, SMC, mean reversion … are useful for templates and for telling
   the AI what to look for, but the engine must not have a "breakout engine" and an "SMC engine". One engine; families
   are just starting points.
3. **The AI must not give ONE reading.** A video is vague (draft 11: which box, which side, which times). One guess
   then a person fixing dropdowns is the slow path we just lived through. The AI gives a SET of readings (2–8) and the
   machine tests all of them; the person only looks at the result.
4. **"Minimum human" must not mean "no human for money".** The machine may go from a link to a verdict, and from a
   verdict to paper, alone. Money (one-click / auto) stays a person's yes, always (doc 101, SEBI).
5. **Some of the table should be NO for now:** arbitrage / funding-rate spreads need tick data and two-venue
   execution we don't have (1-minute bars, CoinDCX only); IV-rank options backtests have only ~6 months of chain
   history (captures from Jun 2026); volume on CoinDCX gold is one exchange's volume, weak. The plan says so up front
   instead of building things that can't be tested honestly.
6. **The edge is not in building strategies faster. It is in learning ACROSS strategies.** That is the surprise (§6).

## 1 · The base: three layers, one engine

```
  Video / text / idea                    (input, any)
        │  AI (Gemini / Claude), constrained to our catalogs
        ▼
  READING SET  = 2–8 rule graphs (SB-1 grammar, JSON), each with a fidelity score
        │  compiler (deterministic): macros → grammar nodes; catalogs resolve names
        ▼
  ONE ENGINE   = feature store (shared series per market) + incremental evaluator (state machine per rule)
        │  same code path for:  backtest (history replay) · paper (live candles) · live (orders)
        ▼
  VERDICT CARD + paper record + live trades  (Laravel = record; Sentinel = engine)
```

**Layer A, the language (SB-1, already frozen).** Strategy = graph of Condition → Action over Objects. Everything in
the owner's table fits: breakout (Condition on a Level object), trend (Signal EMA, SEQUENCE), SMC (SEQUENCE of sweep →
shift → FVG), options (Action with legs over OptionLeg objects), events (Condition over Time = News object), filters
(AND with context Signals). Our 15 IR v1 blocks become **macros** that compile into grammar nodes (the Box macro =
AGGREGATE(max/min of High/Low over a Session); Sweep = SEQUENCE(cross beyond Level, close back inside)). New videos
add **macros or Signals**, never engine code.

**Layer B, the catalogs (the "universe", owned once):** sessions (doc 75, done), markets + calendars (done), charges
(done), news events (News Risk Engine, done), and two still missing: a **Signal registry** (every indicator / level /
pattern the engine can compute, with type and unit: EMA(n), ATR, RSI, VWAP±band, session high/low, previous-day /
week high/low, value area, swing points, FVG list, structure state, option chain fields, spread / ratio of two
instruments) and a **Level registry** (named levels: "previous NY session high", "Globex range low" … built from
Signals + sessions). The AI may only use names from these catalogs; anything else becomes an "ask for this piece" row.

**Layer C, the engine (one, shared, speed rule).**
- **Feature store per market** (doc 110's shared runner + doc 96's compute worker): computes each registry Signal
  ONCE per candle close for all strategies, and for history in one vectorised pass, cached by (market, signal, params,
  data hash). 200 strategies reading EMA(20) cost one EMA(20).
- **Incremental evaluator:** each rule is a small state machine (SB-1 §5.1, halting per bar) fed candle by candle.
  Backtest = feed history; paper = feed live candles; live = same, plus orders through Auto trade. **Parity by
  construction:** there is no second backtest implementation to drift from (today ir_eval is day-based and
  re-scans; it becomes the reference the new evaluator must match trade-for-trade).

## 2 · The AI pipeline (link in, verdict out)

| Step | Machine does | Human |
|---|---|---|
| 1 Ingest | Gemini video → timed transcript + key frames (the creator's own chart examples, with time stamps) | – |
| 2 Claims | Every rule sentence as a claim ("box = Globex range", "only after a sweep", "SL beyond the wick") with its time | – |
| 3 Family + template | Names the family (breakout, level reaction, trend-pullback, mean reversion, SMC, indicator, pattern, event, options) and starts from that template | – |
| 4 Reading set | 2–8 rule graphs covering the vague points (which box, which side, which confirmation), each a full rule | – |
| 5 Self-repair | Compile + validate + IrDoctor; errors go back to the AI until clean (max 3 rounds); unfixable → "ask for this piece" | – |
| 6 Fidelity check | Draws each reading on the creator's own example dates (from the frames) and asks a second model "does our trade match the video's example?"; scores 0–100 | – |
| 7 Dedupe | Genome lookup (§6): "92 % the same as Asia sweep FVG, already tested" → reuse the result | – |
| 8 Research | Bench (doc 113) on every reading: fees, sealed months, random control, second market, walk-forward; multiple-testing control across the readings | – |
| 9 Verdict card | Failed / Promising / Passed, best reading, fidelity, the picture, 3 example trades with Play | **reads it** |
| 10 Paper | Passed → paper automatically (grade card + daily drift alert per the 10 Dec rule); DECIDED 18 Dec (owner: "you are product owner, take call"): only Passed, at most 5 on auto-paper at once (queue), one daily Telegram note with a one-tap Stop; Promising waits for the owner | can stop it |
| 11 Live | Paper gate met (e.g. 30 trades within the backtest range) → asks | **yes / no** (money) |

Human touch: two looks (verdict, live) instead of today's ~20 dropdown edits per video.
The builder screen (5 blocks, picture, chart) stays, but becomes the **inspector**: open any reading, see why, change
one thing, re-run. Not the main road.

## 3 · Honest research by default (so automation does not fool us)

Testing 8 readings × parameter grids × many videos is exactly how people find fake edges. Built in, not optional:
pre-registration of the reading set before any result; sealed last 2 months looked at once; same-risk random control;
a **multiple-testing haircut** (count every reading and variant ever tried for that video; the bar rises with it);
second market and walk-forward; fees first (Zerodha / CoinDCX tables we own). The verdict says how many things were
tried. This is our existing strategy-research lessons, made automatic.

## 4 · Fit to TradeGenome and Sentinel (no parallel copies)

- Laravel: drafts, reading sets, verdicts, approvals, stages (paper / one-click / auto) = the record (SB-3 §4c–4d).
- Sentinel: feature store + evaluator + bench + paper + Auto trade = the engine (R16: compute per market, one alerts
  job, thin pages). The builder job (Redis) stays the quick door for the screen.
- Live engines (Asia box, Asia sweep FVG, EMA5, …) move onto the engine one by one: rebuilt as rules, trade-for-trade
  parity, owner's yes (they keep their frozen windows until then).
- Public lab: shows fidelity + verdict + Play for every video tested (education only, doc 111).

## 5 · What we have today vs what this needs

| Piece | Today | Needs |
|---|---|---|
| Language | SB-1 frozen (July), IR v1 blocks (Dec) | compiler v1 blocks → SB-1 graph; v1 rules give identical trades |
| Catalogs | sessions, markets, calendars, charges, news | Signal registry, Level registry (previous day / week, value area, swings) |
| Engine | ir_eval (day-based), bench, irpaper, builder job | feature store per market + incremental evaluator, parity with ir_eval |
| AI | one Gemini draft, transcript, self-mend of a missing step | claims, family, reading set, repair loop, fidelity check on frames, genome dedupe |
| Research | bench with fees, sealed, random, second market | reading-set testing + multiple-testing haircut, auto verdict card |
| Lifecycle | approve → test → paper (manual taps) | auto paper on pass; live stays a person's yes |

## 6 · The surprise: the strategy genome (the product's name, used literally)

Every rule compiles to a graph; graphs break into **genes**: "Globex-range level", "sweep then close back inside",
"engulfing confirmation", "target = opposite level", "Asia session", "EMA trend filter". Store every tested rule with
its genes and its results (per market, per session, per period). Then:

1. **Dedupe:** most YouTube strategies are the same 10–20 genes reshuffled. A new video that is 90 % an old one costs
   seconds, not a day.
2. **Gene scores across all tests:** "sweep-of-session-range on gold in Asia: positive in 7 of 9 strategies that used
   it; engulfing confirmation: adds nothing in 11 of 12". The lab learns which PARTS carry edge, not just which videos.
3. **Better than the video:** the factory proposes a variant built only from genes with evidence (clearly labelled as
   ours, tested on the sealed months, with the multiple-testing haircut). Most creators' strategies fail; the genome
   finds the 1 piece in them that works.
4. **The trader's own genome:** the same genes tag the owner's real trades (journal, Your decisions). "Your winners
   share 3 genes: Asia session, level sweep, 2R target. Your losers: no confirmation, NY afternoon." That is
   "your trading DNA, decoded", the product's promise, finally computed from the same engine.

## 7 · Phases (each ends with something the owner can see)

| Phase | Builds | Done when |
|---|---|---|
| P1 | Signal + Level registry (start: previous day / week high-low, previous-session high-low, swings), compiler v1 blocks → SB-1 graph | every approved v1 rule gives identical trades through the compiler |
| P2 | Feature store + incremental evaluator (gold first) | trade-for-trade parity with ir_eval on all drafts; paper uses it |
| P3 | AI pipeline v2: claims, family, reading set, repair loop | 10 owner videos → verdict with zero dropdown edits in ≥ 7 |
| P4 | Fidelity check on the creator's own example frames | fidelity score on every verdict; low fidelity → one question to the owner |
| P5 | Genome store, dedupe, gene scores page | first "this video = 90 % of X" and first gene table |
| P6 | Options legs (Option Strategy Lab design) + event triggers (News engine) | a straddle-at-news and a 09:20 short straddle tested on our chain data, honestly labelled by history length |
| P7 | Trader genome on the owner's own trades | "your DNA" card on the journal |

Not planned: arbitrage / funding spreads (data and execution we lack), grid / DCA bots (not strategies with an edge
test), HFT anything.

## 7a · Built (P1 part 1, 18 Dec 2026, owner "Ok build now")

- **Level registry** `config/levels.json` (lvl-1): previous trading day (the market's day window: CME day / NSE day /
  MCX session), previous week (trading days by the date they END), previous instance of ANY named session window
  (windows only from `config/sessions.json`). Refs `lvl:prev_day`, `lvl:prev_week`, `lvl:prev:<session>` + `.high`
  `.low` `.mid` `.range` `.far` `.near`. "Previous" = the latest instance that ENDED by the moment the step that uses
  it starts looking (`ir_eval._step_start`); a window under 50 % of its candles is skipped (holiday, gap).
- Python `strategies/levels.py` (prices; `Day.level()` cached per day) — break / sweep / stop / target / entry read
  them like a step's output; the Story draws them as named lines. Laravel `LevelRegistry.php` (parse, check per market
  set, words, builder options "Level · …"); IrValidator, IrRenderer, RulePicture (named band; a sweep of a range pokes
  the side opposite the trade), IrDoctor (plain text for an unknown level). Gemini prompt: previous-day / week /
  session levels are refs, not steps.
- Example (draft 11 reading D, real gold data, 30 days): sweep of the previous NY cash session in the Asian session +
  engulfing, target its middle → 15 setups, 2 won, −12.35 R (the mockup's +3.8 R was made-up example data).
- Next in P1: the compiler v1 blocks → SB-1 graph (lands with the P2 evaluator so nothing is built unused).

### 7a.2 · Mark levels (P1 part 2, 18 Dec 2026, owner "it must mark Globex and Tokyo IB … I want this properly")

- **Why:** part 1 let a rule point at ONE earlier level; draft 11 still used clock times (box 18:00–19:00, labelled
  "Box high") and could not say "the Globex range AND the Tokyo IB, trade a sweep of either".
- **Block `marks` ("Mark levels", vocabulary, additive):** `params.items` = 1–6 ticks from the global lists: today's
  named sessions `session:<id>` (config/sessions.json; usable once that session has ENDED) and earlier levels
  `lvl:<kind>[:<session>]` without an output (config/levels.json). No window (each item keeps its own time).
- **Any marked level:** a later sweep / break with `level: "<marks id>"` (or `.high` / `.low`) checks every ready level
  on each candle; the one it used becomes the marks step's `.high .low .mid .range .far .near`, so stop / target /
  entry follow the swept level (e.g. target `m.far` = the other side of the range that was swept).
- **Python** `ir_eval.b_marks`, `_hl_ref(…, t)` + `_used`; Story lines carry each name ("Tokyo initial balance high
  3706.44", "Pre-Tokyo range (Globex range) low …") and the step text gives times in the rule's city AND IST; session
  window steps are labelled by the session's name too. **Laravel** `LevelRegistry::validMark / markName /
  markOptions`, IrValidator (type `marks`, no window), IrRenderer ("Mark levels: today's Pre-Tokyo range (Globex
  range) (now 18:00–19:00 New York = 04:30–05:30 IST) and …", "any level marked in step 1", "the far side of the marked
  level that step used"), RulePicture (a box per session at its own time with its name, a dashed band per earlier
  level), builder tick list (today's sessions open, earlier levels folded), ref options "Step 1 · Mark levels · any
  marked level". Gemini prompt: several marked levels → ONE marks step.
- **On the chart while the market moves** (owner 18 Dec 2026 "in chart we can see those marks when market moves"):
  every marked session (and every session-window box) is a named box that appears only once the session has ENDED
  (`boxes[].show_ms`, story.js; Play never shows a range before it is known), then its high and low are named dashed
  lines from there through the trade and an hour after it, growing with each candle in Play (`ir_eval._mark`).
- **P1 checked on real data:** gold 10 Feb (winter), 14 Jul (summer), 15 Dec 2026: the Globex range (18:00 NY =
  04:30 IST winter / 03:30 IST summer, to Tokyo 09:00 = 05:30 IST) and the Tokyo IB (05:30–06:30 IST) equal the raw
  1-minute highs / lows of the same UTC spans on all three days.
- **Draft 11 rebuilt** (Globex range + Tokyo IB, sweep of either in the Asian session, either side, target the swept
  range's far side, stop the sweep candle): development months, gold 697 trades (326 buys, 371 sells), +108 R before
  costs, −324 R after, median stop 2.3 pts vs cost ≈ 1 pt; Globex range only +119 R before; Tokyo IB only +4 R before;
  silver +39 R before, −173 R after. Same finding as before: costs decide it (next: verification steps 2–4).

## 7b · P2 (18 Dec 2026, owner "Go P2"): what was found, what was built

- **Found:** block rules already run ONE evaluator for backtest (bench, Test now), the builder chart and paper
  (`alerts/irpaper.py` replays today with `past_ir(live=True)` every pass). So "same code for backtest / paper / live"
  already holds; the P2 gain is sharing work between rules, which the factory's reading sets need.
- **Built:** `strategies/features.py` Store (one market's minutes converted once; candles memoised; per-day EMA rows,
  true ranges and global levels shared by every rule, keyed by day + zone) and `ir_eval.past_irs(irs, minutes)` (many
  rules in one pass; a rule that cannot run reports an error without stopping the others). `past_ir(store=…)` keeps
  its answers.
- **Parity (real data, 180 days, every approved rule + 3 reading variants, gold and silver):** 8 / 8 rules give
  identical trades (1,057 and 1,068 trades) against the code before P2; one by one 4.5 s, in one pass 2.2 s.
- **Not done, on purpose:** a candle-by-candle rewrite of the evaluator. Paper replays one day at a time in well under a
  second, and a rewrite would risk parity for no visible gain; it waits until one live engine moves onto the rules
  (then its per-minute cost matters). A global EMA series (faster still) would change the EMA's warm-up seed and so
  borderline trades: not taken.

## 7c · P3 built (18 Dec 2026, owner "go P3"): reading sets, self-repair, verdict

- **One Gemini call per video** (owner asked about quota): the answer now also carries `family` and up to 4
  `alternatives` ({label, changes {ir path: value}}) beside the existing `choices`. Laravel `BuildReadingSet` makes the
  reading set by code: A = the AI's reading, then one reading per other option of each choice and per alternative, max 8,
  identical rules merged, each mended (IrDoctor add / move) and checked; stored on `lab_rule_drafts.readings` with
  `family` (migration 2026_12_18_160000). The market may vary when the AI itself is unsure (draft 11: NIFTY or gold).
- **Self-repair before import:** `draft.repair()` — Laravel mends (`lab:factory check`), then at most 2 short text-only
  Gemini calls fix what is left; `repairs` count kept on the draft file.
- **Factory** `publiclab/factory.py` (started by `draft.make` after every import, own nice-19 process; CLI
  `publiclab factory <draft id>`): screens every valid reading per market in one pass (`past_irs`) on the development
  months with fees + 300 random runs; the best goes through the full bench once (sealed months, 1,000 random runs,
  second market) with `bench.bench(engine_obj=…)`; verdict passed / promising / failed with the random bar raised to
  100 × (1 − 0.05 / tries) %; stored via `lab:factory verdict` (`lab_rule_drafts.verdict`), file
  `storage/bot-sentinel/factory/draft-<id>.json`, one Telegram note.
- **First run (draft 11, real data, 21 s):** A (AI: NIFTY) no trades; B (gold) 523 trades −388.9 R, ahead of 87.8 % of
  random, sealed −4.6 R, silver −214 R → **Failed**. C (range from 19:00 to 19:00) refused by the checker, reported.
- **Standard variations (18 Dec, owner: "this strategy is for both sides, why engine not able to identify it"):**
  BuildReadingSet::standard() adds, whatever the AI noticed: both sides for a sweep / break watching one side of a range
  (and the trade's own high / low refs turned into far / near), both directions for a one-way rule, target 2 R for a
  level target, stop 1 ATR for a one-candle stop. A draft from before the factory gets its saved rule + these.
  Draft 11 re-run (gold, all data): saved rule (sells only) 523 trades −389 R; both sides 823 trades (399 buys −253 R,
  424 sells −393 R); target 2 R −492 R (dev); stop 1 ATR −450 R (dev) → Failed in every reading.
- **Verdict card in the builder (18 Dec, owner "when I can see it in the builder"):** `App\Livewire\Admin\BuilderVerdict`
  (own component, polls only while testing): result, reason, best reading on all data (buys / sells, R before and after
  costs, sealed, second market), an amber note when costs decide it (cost ≥ 0.25 of the median stop), every reading's
  row (buys / sells, before / after costs, beats random, cost / stop) with "Open" (loads that reading into the builder,
  `StrategyBuilder::openReading`) and "Test again" (Redis builder job kind `factory` → `factory.start`). Factory rows
  and the final now carry `factory.costs()`: buys, sells, gross_r, stop_pts, cost_pts, cost_share.
- **Not yet:** auto-paper for Passed; the inspector's 5 blocks (mockup screen 2) (mockup 119 screen 1), auto-paper for Passed (owner's rule: max 5), fidelity (P4).

### 7c.2 · Draft 11 verified one by one (19 Dec 2026, owner "a strategy shared publicly can't be such a big failure")

Gold development months, sweep of any marked level in the Asian session, target the far side unless said:

| Reading | Trades | Before costs | After costs | Random beaten | Median stop |
|---|---|---|---|---|---|
| Her gold reading (Globex + Tokyo IB + previous day), stop at the sweep candle, up to 5 a day | 700 | +118 R | −322 R | 91 % | 2.4 pts |
| stop 1 ATR from entry | 709 | +212 R | −133 R | 100 % | 2.2 pts |
| stop 2 pts beyond the wick | 652 | +77 R | −72 R | 98 % | 4.5 pts |
| stop 5 pts beyond the wick | 563 | +44 R | −29 R | 93 % | 7.5 pts |
| her engulfing within 3, stop beyond the wick | 28 | −7 R | −16 R | 9 % | 4.1 pts |
| one trade a day | 159 | −29 R | −143 R | 2 % | 2.3 pts |
| **one trade a day, stop 5 pts beyond the wick** | 160 | +30 R | **+8.2 R** | 98 % | 7.3 pts |

Best through the full bench: 196 trades −3.9 R, sealed months −12.2 R (36 trades), silver −3.2 R, random 94.2 % (19 tries
need 99.7 %) → **Failed**. The edge before costs is real but small; it lives in many tiny-stop trades that costs eat,
and widening the stop shrinks it. Her example days carry no dates in the video: left to P4 (fidelity on her frames).

## 7e · P4 fidelity built (19 Dec 2026, owner "go P4")

- **Examples in the same Gemini call:** the draft prompt asks for every example trade the video shows (`examples`: video
  time, symbol, chart timeframe, date / time only when readable, side, the levels' prices, entry / stop / target,
  result); `draft.examples` cleans them (numbers or null, max 12); `rule_draft.schema.json` + column
  `lab_rule_drafts.examples` (migration 2026_12_19_120000); `lab:factory readings` hands them to the factory.
- **Placing:** `config/markets.json` `aliases` (XAUUSD / GC / MGC → xau, NIFTY 50 → nifty …; futures may differ by a
  basis, so a fixed offset up to 1.5 % is allowed); the day = the date read on the chart. An example on a market or
  a day we have no candles for, or with no readable date, is "not placed" with the reason — never guessed.
- **Scoring** `publiclab/fidelity.py`: each reading replayed on that day (ir_eval), its closest trade scored: side 40 ·
  time 20 (±30 min) · entry 20 (error vs the example's risk) · risk size 10 · result 10. Reading fidelity = mean of its
  placed examples; PASS = 60.
- **Verdict:** the best reading is the best FAITHFUL one when examples could be placed; a reading that makes money but
  trades unlike the video's examples cannot be Passed (at most Promising); the card shows fidelity per reading, each
  example with its video-time link and why it was or was not placed, and one question when the best reading is below
  60; the Telegram note adds the fidelity line.
- **First real runs (19 Dec):** draft 11's 7 examples are all **NQ / MNQ (Nasdaq futures) Oct–Nov 2024**; the TLM
  video's 6 are **XAUUSD Sep 2023**. Our data: CoinDCX gold / silver / crude / natgas from Jan–Mar 2026, NIFTY — so
  **no example of either video can be placed: fidelity unknown.** Owner decision 19 Dec 2026: "We will not have NQ; we will test strategies on our data, gold, silver etc" — no
  Nasdaq market and no outside history; such examples stay "not placed" and fidelity counts only examples on our data.
  LIVE 19 Dec 14:03 IST.

## 7f · First 5 videos through the builder (19 Dec 2026) and two engine fixes

Owner's 5 links (Hr2KGPNZ3iU, Wgem22q9fwg, 0CQMF-PBeks, iKYwbQRo_NI, H6jGnLEELTU) → drafts 12–16, all gold, all FAILED
after the fixes below (table in TODO 19 Dec). What the factory taught us:
- **Rule day = the market's trading day** (`Day.trading_day`, `Day.session`): a session step's instance is the first
  that starts inside the CME / NSE / MCX day ending on the rule day; a step after an earlier one takes the next instance
  still open then. Marks "today's session" follow the same day. Clock windows ({from, to}) are unchanged.
- **Readings the AI gets wrong mechanically** become standard variants (near-side target → far side).
- **Missing marks the videos used:** order blocks as points of interest, opening gaps (NDOG / NWOG), range-size and
  "Asia was sideways" filters, SMA / RSI filters → the Mark Library's next pieces, by video demand.

## 7d · The Mark Library + P1 pending list (19 Dec 2026, owner "as we have universal session, we must have a library of indicators, structure etc … make project thumb rule")

P1 ("Signal + Level registry") is NOT finished: only sessions (doc 75), previous day / week / session levels
(`config/levels.json`) and the Mark levels step are built. Step 1 of almost every strategy is "mark some lines"; this
section is the structure every mark is built in, and the list still to build. THUMB RULE SC-1 R18, memory
`feedback-mark-library-everywhere`.

**Why one library:** on 19 Dec 2026 EMA was computed in ~25 files, ATR ~12, swings 3 (each strategy its own copy) — the
same drift the session catalog ended for sessions.

### Structure (no code yet; each piece built when its first mark is)

1. **Catalog `config/marks.json`** (one entry per mark): `id`, `family` (time · structure · zone · indicator · volume ·
   measured · outside), `name` + plain-words template, `params` (types, defaults, ranges, like the block vocabulary),
   `gives` (value | high_low | zone), `known_at` (the causal rule: candle closed / session ended / swing confirmed),
   `version`, `status` (built / planned). Sessions (`sessions.json`) and earlier levels (`levels.json`) are referenced,
   never copied.
2. **Python calculators `bots/tradegenome_sentinel/marks/`** — one file per family (`indicators.py`, `structure.py`,
   `zones.py`, `volume.py`, `measured.py`, `outside.py`), one pure function per mark over 1-minute candles (or a
   timeframe's closed candles), returning values only from closed data. Cached per day through the P2 feature store
   (`strategies/features.py`). Every consumer calls them: `ir_eval` (builder, paper, factory), charts, alerts.
3. **JS only where the chart computes in the browser** (`viewer/static/marks.js`, like `sessions.js`): a port with a
   cross-language test against Python; otherwise Sentinel sends the values.
4. **Laravel `MarkCatalog.php`** — reads the catalog: builder options per market, IrValidator checks, IrRenderer words,
   RulePicture shapes. Replaces and widens `LevelRegistry.php`. Never calculates.
5. **One reference grammar in rules:** `<mark>[:<params>][@<tf>][.<output>]` — `ema:200@15m`, `swing:high@1h`,
   `round:50`, `fib:0.618`, `vwap:session`, `open:day`, plus today's `session:<id>` and `lvl:<kind>[:<session>]`.
   The Mark levels step (`marks`) accepts any of them; break / sweep / touch / stop / target / entry read any of them.
6. **Versions:** each mark carries its own version (`ema-1`); an approved rule stores the versions it used, so a
   calculator change never silently alters a live or approved strategy.
7. **Moving old copies:** live engines (EMA5, EMA buy, trend200, RSI 52/32, asia box, news bracket, liquidity facts)
   keep their own code until a trade-for-trade parity test passes and the owner says yes; new code never adds a copy.

### P1 pending list (✓ built · ◐ in Sentinel, not yet a library mark / builder piece · ✗ missing)

| Family | Marks |
|---|---|
| time | ✓ sessions, initial balances / opening range, previous day / week / session H / L / mid · ✗ daily / weekly / monthly open line, midnight open, 08:30 open · ◐ session / anchored VWAP |
| structure | ◐ swing highs / lows, 1H / 4H levels, equal highs / lows (liquidity facts) · ✓ structure shift · ◐ trendline (trend200 engine) · ✗ horizontal S / R zones (3+ touches), round numbers, channels / ranges from swings |
| zone | ✓ FVG · ◐ order blocks (lq-0.5 zone facts) · ✗ supply / demand, breaker / mitigation blocks, overnight gap |
| indicator | ✓ EMA, ATR · ◐ RSI (RSI 52/32), regime / bias · ✗ SMA, VWAP + bands, Bollinger, Keltner, Supertrend, MACD, Ichimoku, pivots / CPR |
| volume | ✗ volume profile (fixed range / session: VAH / VAL / POC; draft 11's video), relative volume / spike · ◐ delta / order book (gold news recorder) |
| measured | ✗ fib retracement / extension (0.5, 0.618, 0.705 OTE, 1.272, 1.618), measured move · ✓ R multiples |
| outside | ◐ max-OI strikes / PCR / max pain (options pages), news times (news engine) · ✗ expiry-day levels |
| liquidity | later: session levels as liquidity, lq-0.6 (TODO 18 Dec 2026) |

**Built 19 Dec 2026 (owner "go complete it"):** the skeleton — `config/marks.json` (mark-1: 35 marks, 8 built: session,
lvl, open, round, ema, atr, fvg, structure_shift; 27 planned), Python `marks/` (`__init__` catalog / parse / valid / name
/ value / grid_marks, `clock.py` open lines, `structure.py` round numbers), Laravel `MarkCatalog.php` (valid, name, words,
builder tick lists; LevelRegistry keeps only lvl refs), the Mark levels step takes `open:day|week|month` and
`round:<step>` (a sweep / break of a round number checks the grid around each candle's open; far / near = the next
round number). Tests `test_sentinel_marks.py` + RuleBlocksTest (same items, same answers). Real gold: day / week /
month opens = the raw first-minute opens of the CME day (18:00 New York; a holiday's empty day is skipped).
EMA / ATR / FVG / structure shift are catalogued as built but still live in `ir_eval` (move with parity).

**Build order (owner 19 Dec 2026, "ok"):** first the library skeleton with its first two marks, open lines and round
numbers (small, very common); then EMA and ATR moved in as library marks for NEW code (builder / factory) with parity
against `ir_eval`; every other mark only when a real video needs it ("Ask for this piece") or P4 fidelity shows it
matters. Guessed next by frequency (not yet counted): VWAP, fib from the last swing, pivots / CPR (NIFTY), volume profile,
S / R and supply / demand zones.

### 7d.2 · Three pieces the 5 videos needed, for the whole project (28 Dec 2026)

Owner: "any new pieces required, all must be in the library so that everywhere we can use it in tradegenome or sentinel;
do not do the work for builder only" (SC-1 R18 now says the library serves the whole project).

| Piece | Library (one calculator) | Builder | Elsewhere today | Could use it later (only when the owner asks) |
|---|---|---|---|---|
| Opening gap NDOG / NWOG, NSE overnight gap (`gap:day`, `gap:week`, gap-1) | `marks/clock.opening_gap`, `marks.value` | Mark levels, level start (break / retest / sweep / bounce), MarkCatalog tick list | any Python reader of `marks.value` (paper, factory, Story) | Sentinel chart levels (`marks/chart_levels.py` draws opens, round numbers, previous week), alerts |
| Range size in ATR (range-size-1) | `marks.range_of` + `marks/structure.range_size` | only-if `range_size` | any session / earlier level / gap range | Asia box breakout engine (own range rule), chart session ranges (could show "2.3 ATR") |
| Zones made inside a session (zone-window-1) | `marks/zones.formed_within` | zone start `formed_in` | builder zones (`marks/zones.zone_events`) | the chart's Zones tab reads lq-0.5 facts (`facts/zones.py`), not this filter |

- 28 Dec 2026: an AI draft's settings it never mentioned are filled from the vocabulary's defaults before checking
  (`IrDoctor::defaults`, on import and for every reading): draft 83's order-block zone had no `touches` (a support /
  resistance setting) and none of its 8 readings could be tested.

## 7g · The self-check before testing (28 Dec 2026, automation step 1)

The 5 re-read videos showed the AI not using pieces that exist (video 84: "avoid Thursdays and Fridays", RSI / SMA
filters listed as "not fitting") and writing rules that cannot run (video 85: "19:00–03:00" past midnight). Now, between
the Gemini read and the import:
1. **Program fixes** (no AI): Laravel's mend fills settings the AI never mentioned from the vocabulary's defaults
   (`IrDoctor::defaults`) and turns a clock window past midnight into the catalog session that covers ≥ 60 % of it
   (`IrDoctor::overnight`, e.g. 19:00–03:00 New York → the Asian session).
2. **Repair loop** (as before): checker errors → at most 2 short AI text calls.
3. **Self-check** (`draft.self_check`): a rule that takes no trade on our last 60 days (with the step every day stopped
   at), and "not fitting" rules a block may say → ONE short AI text call; kept only when our checker finds no error and it
   still trades (a "don't trade when" check rightly takes fewer trades). It also lists the video's "do not trade when …"
   sentences and asks for each one in the rule (28 Dec 2026). What it changed is said in the owner's Telegram note.

- 28 Dec 2026, paper = backtest: paper (alerts/irpaper.py) runs the same `ir_eval` and library on a 3-day window; the
  marks that look further back (month / week opens, weekly gap, previous week) now ask for their days
  (`marks.lookback_days` inside `ir_eval.warm_days`). An open trade is followed from its saved state to its own exit
  however long it lasts, across restarts.

## 7h · Video → builder, screen by screen (owner 28 Dec 2026: "program must fill the builder first screen")

Screen 1 (Market): the Gemini read adds `instrument` {symbol, kind, exchange, tf, at}; `MarketPacks::fromVideo` places
it on our packs by the assets' `aliases` in `config/market_packs.json` (ONE alias list for the whole project; the
fidelity check reads it too): the pack the video names (MCX / NSE) first, else the dollar markets (XAUUSD → Crypto gold
perpetual: same dollar price, same 24-hour sessions; owner confirmed rule pending), then NSE, then MCX; a timeframe the
builder lacks → the nearest (said). Import writes market / tf and `ir.source.instrument` {…, pack, asset, trade, said};
such a draft opens on the step-by-step builder at screen 1 with its picks and a "From the video: XAUUSD on the 5m chart
(01:58)" line.

Screen 2 (When it starts; owner: "every strategy must fall under one", "global like session management"): the session
catalog gives any session's first N minutes (`resolve(…, minutes)` in Python / PHP / sessions.js) and turns a clock window
into its session (`SessionCatalog::matchWindow`: whole session at ≥ 75 % overlap, else a first part when it opens within
30 min of the session; new named window `asia_range` = Tokyo open → London open). `StartShape::convert` (on import and
every reading) turns "range (box on a session / Mark levels) → sweep / break [→ rejection or close-with-direction candle]"
into the builder's one start, Price action › Level › sweep / break of today's session, stop at the sweep's far end
(`.swing`); it says what it read (`ir.source.steps.start`) and adds what no choice holds to "Can't do yet" (not_fitting),
both shown on screen 2. Rules that use the range's own sides (a far-side target) stay as they are.

Range between two times (28 Dec 2026, owner "if there is no session defined we can choose time"): Mark Library
`range:HH:MM-HH:MM` (`marks/clock.time_range`, of the rule's trading day, known at its end) in Mark levels and the level
start; StartShape uses it for a clock box that is no whole session, and turns "a start, then a confirming candle" into a
check on the start's own candle (candle_side with the trade, or candle_colour red / green). The video read puts every
"don't trade when" sentence into a day brake or an Only-if check; `range_size` measures against the daily ATR by default
(a normal Asian range is 0.3–0.8 of it). Video 85 (work copy, real Gemini): Level › sweep of today's Asian session in
London's first 3 hours, sweep candle red / green the trade's way, Asian range 0.2–1.5 daily ATR, max 2 a day, 2 R.

Screens 3 and 4 (29 Dec 2026, owner "fill the step 3 and 4"): the read adds `money` {risk_pct, risk_amount, currency,
leverage, at} only when the video says it, and "trade with the overall trend / higher-timeframe bias" = `bias_side`.
`StartShape::waySize` writes `ir.source.steps.way` (with the signal / buy only / sell only, then every check with its
video time) and `steps.size` (crypto: the video's risk and leverage into `ir.money` via PerpRules, else the builder's
default said as our choice); screen 2 always opens with the start in the rule sheet's own words and its video time.
A "mark levels then a level start on them" draft becomes the one level start. The self-check, when the AI answers with
the rule alone, asks once more which "not fitting" sentences the rule still leaves out (COVERED). Video 85 real read:
start 7:20, range size 4:54, risk 1 % of the wallet 17:45.

Screens 5 and 6 (29 Dec 2026, owner "Yes next left screen"): the read's marks keys include stop, target,
max_trades_per_day and day_limits.max_losses, so each exit part carries its video time. `StartShape::exitSaid` writes
`ir.source.steps.exit` ("Stop (9:22): …", "Target (9:50): 2 R", "At most 2 trades a day (17:10).", "Day brake: …"; a part
the video does not give says "(our choice: the video does not say)"); screen 5 shows it in the green "From the video" box.
Screen 6 (Check) opens with a "From the video" card: N parts read · N our choice · N not possible yet, then the our-choice
lines and the "Can't do yet" lines (`not_fitting`). The self-check now also asks COVERED when it ADDED checks but the
"not fitting" list came back whole, so a "don't trade when" sentence a new check says leaves the can't-do list.

Second video, 84 (29 Dec 2026, owner "take another video … report screen by screen"): two global fixes. (1) A start
step's own window is now said when its words do not say it (`IrRenderer::when`, rule sheet and story): "…, during London
(…)"; a whole-day window says nothing. Before, a level / zone / candle start limited to London read as all day. (2) The
self-check's FITS and COVERED answers give "marks" for the checks they add, so an added check carries its video time
("Only if: ADX (trend strength) (2:27)"); COVERED gets the "don't trade" lines with their times and knows "sideways, not
trending" = ADX below a level. Video 84 real read: Asian high / low bounce in London, Mon–Wed, ADX(1H) < 25, last swing
stop, 2 R, 1 a day; 4 setups in 60 days (5 without the ADX check). Not read: the rejection / engulfing candle at the level
(4:18) and the optional RSI / SMA 20 (5:20–6:22, factory variations); volume cannot be tested (no volume in our minutes).

Confirm candle at a level (29 Dec 2026, coordinator go-ahead for the test copy): the "Last candle's shape" check
(`candle_side`) has a new choice "turn" = a rejection OR an engulfing candle, either one (`ir_eval._side_events`, the Mark
Library's shapes; story "a rejection or engulfing candle"). The read prompt says a candle that only confirms the start is
`candle_side` on the start's timeframe, with_direction, never left out; the self-check lists transcript lines naming a
confirming candle (rejection, engulfing, pin bar, hammer, shooting star, reversal / confirmation candle) when the rule has
no candle check yet. Video times are written as YouTube does ("1:04", not "01:04"). Video 84 re-read: Level bounce of the
Asian high / low in London + range size + "a rejection or engulfing candle on the trade's side"; 2 setups in 60 days.
Gemini's video times for added checks are not always right (5:49 / 6:05 for lines said at 2:28 / 1:31).

Volume (29 Dec 2026, owner "but we have volume so why not" + "NIFTY, BANKNIFTY will have volume of future"; coordinator
go-ahead for the test copy): Mark Library volume-1 (`marks/volume.py`, `config/marks.json › volume`). The minutes a test or
paper reads stay OHLC, so no saved rule moves (`engine_diff fddfbcc7 --days 120`: every approved rule the same); the loader
hands each minute's stored volume to the library: CoinDCX perps their own (gold since 9 Jan 2026), MCX the front future's,
NIFTY / BANKNIFTY the front-month future's of the same minute, a week's roll before expiry (stored since 31 Jul 2026; none
before, so the check is not true there). Checks: `volume_level` (the last closed candle at least / at most N × the average of
the `period` before it) and `price_vs_vwap` (close vs the day's VWAP, `marks/indicators.vwap`); builder Which way › Volume;
the read maps "a candle with volume" to `volume_level` 1.5 × 20.

Two more pieces (29 Dec 2026, coordinator go-ahead for the test copy, from the owner's "list the pieces we do not have"):
`day_limits.max_wins` = stop for the day after N winning trades (net R > 0 after fees; video 84 "once 1:2 is hit, no more
trades"), on the "Stop for the day when" card ("After 1 win today") and in the story; and `rsi_band` = RSI inside a band,
low ≤ RSI ≤ high, turned over for sells by default (video 84 "RSI 30 to 35 for buys, about 70 for sells"), Which way ›
Indicator. The read prompt maps both. Still not built: room to the next higher-timeframe level before 2 R (#85), a 1M
entry after a 5M signal (#85), a "not against the bias" choice (#85).

Room to the next level (room-1, 29 Dec 2026, owner "Yes … I like the idea of Sentinel's liquidity levels can be added
the same way. Implement it in share lib and in builder"): only-if `room_to_level`, decided at the fill where the entry and
the stop are known (`ir_eval.room_check` in `trade`; a box reads it as true): the nearest ticked level beyond the entry in
the trade's way must be at least the target's R away (`of` target: 2R target needs 2R of room, 3R needs 3R) or `min_r`
(`of` fixed); no level in the way = room; a failed room means no trade at that start and the next start may trade. Levels:
any Mark Library level item (sessions, earlier days / weeks, opens, gaps, ranges, the next round number) and the new
`liq:<all|1h|4h|pools|pd>` = Sentinel's own liquidity levels (Mark Library liq-1, `marks/liquidity.py`: its lq facts from
`facts/liquidity.py` through `instrument/pipeline.facts`, built from the minutes the test or paper read, on the market's
calendar; active = confirmed, not taken, not expired, not pooled; markets with a Sentinel profile: gold, silver, crude,
natural gas, BTC, ETH, NIFTY; 30 days of history give the same levels as 200). Story: "room 2.9R to Sentinel 1H low at
3,600, needed 2.0R". Builder: Which way › Price › Room to the next level, its level list opens from the pill (the same
pill fixes the range check's empty level box). Video 85 rule on 120 days of gold: the room check stopped 4 of 86 starts
(its stop at the signal candle is small, so room is usually 4–30 R).

Bias timeframes and "not against" (bias-tfs-1, 29 Dec 2026, owner "let's video decide or need person, I will go with your
suggestion"): `bias_side` gets `frames` (usual = Sentinel's 4H + 1H + 30M + 15M, exactly its own bias; above = the stored
timeframes above the rule's chart, config/marks.json › bias.settings.above_chart: 5M → 4H, 1H, 30M; 1H → Daily, 4H; or a
named set: 1d, 4h, 4h_1d, 1h_4h, 1h), `agree` (majority | all; one timeframe = its own label) and `mode` (with | not_against:
WAIT passes, only the opposite bias stops the trade). `marks/bias.decide_at` reads the stored labels and decides with
`setups/stage_a_bias.decide`, so nothing is computed twice; Sentinel's own bias is unchanged. The read maps "only with the
trend" = with, "don't trade against the trend" or unclear = not_against, the timeframe the video names = frames. Story:
"bias short (4H down), with a sell". Video 85 on gold since 1 Feb 2026 (gross R, before fees): no bias check 115 trades
−4R; with the usual four 2 trades +1R; not against the usual four 86 −5R; with the timeframes above the 5M chart 12 +6R;
with Daily only 35 −11R; at its starts Sentinel's bias was WAIT 81, against 32, with 2 (a sweep trades against the short
trend).

Entry on another timeframe (mtf-entry-1, 29 Dec 2026, owner "signal in one time frame, entry exit on another … it might be any
time frame"): the entry `order` gets `wait_tf` (none = the signal candle, as before; else any timeframe smaller than the rule's,
checked by IrValidator), `confirm` (close_with, engulfing, rejection, turn = either, strong from the Mark Library candles; choch /
bos from the library structure) and `within_min`. `ir_eval.refine_entry` watches that timeframe after the start; its first
confirming candle becomes the signal candle (entry, a stop at the signal candle, the ATR); none in time = no trade at that start;
the trade keeps the start's time as its key (Story, paper). Story step "Entry on 1M". Builder: "Enter the trade" card at the top of
the Exit screen. The read maps "drop to the 1-minute for the entry". Video 85 on gold since 1 Feb (gross R, before fees): on the 5M
signal candle 115 trades −4R, stop about $5.35; 1M close the trade's way 117 −3R, stop $2.11; 1M engulfing or rejection 112
+5R; 1M CHoCH within 30 min 46 −7R; 3M close 119 −17R. A smaller stop makes fees a bigger share of 1R. Exit pieces on their own
timeframe (part 2) not built yet. After the bench's fees every one of these entries loses on video 85 (5M signal candle −52R,
1M close −99R, 1M engulfing or rejection −80R, 1M CHoCH −31R, 3M −68R): the smaller stop makes fees a far bigger share of 1R.

Exits on their own timeframe (mtf-exit-1, 29 Dec 2026, same owner words; coordinator go-ahead for part 2): exit block
`candle_exit` {tf (any, smaller or larger than the rule's), line ema (period) | swing} = out at the next minute's open when a
candle of that timeframe closes against the trade past the library EMA of that timeframe or past its last swing
(`ir_eval.candle_exit_hit`); manage `trail_atr` may name its own `tf` (the ATR and the step of that timeframe); stop `atr_tf` =
an ATR stop of another timeframe. A refined lower-timeframe entry now keeps the rule's timeframe for following the trade (trails,
exits, the ATR stop); only the order's valid candles use the entry timeframe. Builder: Exit screen row "A [15M] candle closes
against the trade past [the EMA] [20]", the ATR trail's "on [5M] candles" pill. Video 85 (gross / after fees since 1 Feb): 2R
target −4 / −52R; no target, out on a 15M close past EMA 20 −8 / −56R; 1H −33 / −79R; 2R + 15M swing close −2 / −51R; ATR
trail on 15M −7 / −54R; 1M entry + 15M EMA close +9 / −75R. No version of this video survives fees.

"Lost 3 × your risk today" (29 Dec 2026, owner "Ok build but I do not want to make builder too heavy to understand"):
`day_limits.max_loss_r` = no new trade once the day's trades have lost that many R after the bench's fees in total; one trade's
risk (How much: a fixed amount or a % of the wallet) is 1R, so no new money setting. The row that showed "being built" on the
"Stop for the day when" card is now its switch (no new row), with the money beside it on crypto (3 × ₹500 = ₹1,500). Unlike
"After 2 losses today" it counts money: a win in between gives back, small managed losses and fees add up.

Old reads on import (30 Dec 2026, the 12 videos again): `ImportRuleDraft::mend` also moves a `within_bars` the AI put inside a
window to the step, gives an entry at a range with no side the side the stop does not use (`.far` / `.near`), and applies the
doctor's `direction_from` fix (the step that gives buy or sell); video times are written as YouTube does. Screen 2 says every
step of a rule the builder could not make one start, and screens 3–5 are said for any number of steps.

Find a better version for chart rules (30 Dec 2026, owner "So do it" to "fix point 1 first": every video rule; R&D plan
https://claude.ai/artifact/BHBPDvrNw2UP4WH1ctDSkD). `SearchSpace::chart` makes the settings from the rule's own blocks only
(`config/strategy_search.json › chart`): target R, stop (signal candle / last swing / ATR), each Which way check (as in the
rule / off / its own choices: bias with or not against on the usual four or the timeframes above the chart, the candle
shape, the range size's top), and the entry on a smaller timeframe; a block the rule does not use is never tried, the
start's kind never swapped. Sentinel `publiclab/search.ChartPrices` prices each test from the engine's own trades
(bench.priced, fees and slippage): money by IST day = R x the rule's risk a trade (`perp_rules.risk_of`, the same as
`TestRunTrades::byDay`; no money = R). Two checks for chart rules in `Search.why_out`: fewer than `checks.min_trades` (30)
trades leaves at check 1 ("few"); not clearly above random entries with the same stop, target and hold (`bench.random_runs`,
300 runs) by a bar raised for the number of tests (z for 5 % / tests) leaves at check 3 ("random"). The rounds, the other
checks, the exam and the page are the option search's; the page counts in the wallet's money or R. Research before it (the
harness, not in the repo): a planted edge on gold minutes (3.5R after starts the bias check blocks) was found exactly
(bias off + 3R, +37R, z 6.8 against 3.1 needed) and passed its exam (+26R on 15 unseen trades); 13 of 13 searches on made-up
prices with no edge said "no". Video 85 through the real path: 48 tests in 24 s, no better version (the best, ATR stop +
range check off + 1.5R, had too few trades).
Live check 30 Dec 13:05: the page first learned only from the chart rule's first trade day and chose only target and stop;
`SearchDesk::days` now gives a chart rule every weekday from its test's start (a day without a trade is a day with a price),
and every chart setting is in the `settings` group, so it is tried by default (you can still switch any off before Start).
Missing pieces from video 2 (opening range break with a bald first candle), built 30 Dec 2026 in the libraries for every rule
(owner 14:31 IST "So what next list down and do"): **bald candle** (`marks/candles.py` shape and event "bald": closes the trade's
way at its very high or low, the wick past the close at most `BALD` = 5 % of the candle; the candle step, the candle shape
start, the last-candle check and the EMA start's shapes all offer it); **stop at the nearer level** (stop `nearer` =
'<id>.<output>', optional `nearer_atr`: the stop is the nearer of its own place and that level when the level is on the stop's
side, so a big breakout candle's stop goes to the range edge; `ir_eval.trade`); **enter again after a stop, the same way**
(`day_limits.same_side`: a later trade that day only the way the first went; with `max_trades_per_day` 2 and `max_wins` 1 it is
"if stopped out, re-enter in the original direction"; builder checkbox shows when more than one trade a day is allowed). The
AI read prompt (`publiclab/draft.py`) names all three. Saved rules trade the same (engine check on every export).

## 8 · Measures

Share of videos reaching a verdict with no human edit · minutes from link to verdict · fidelity score · paper vs
backtest drift (grade cards) · parity failures (must be 0) · T40 CPU per added strategy (speed rule).

31 Dec 2026 (poi-1): the Level start takes untouched order blocks and fair value gaps as items (`poi:order_block`, `poi:fvg`): zones made before the step's window opens, each counting on price's first comeback only (a touch before the window uses it up); with a session window ("Only during") this is the owner's "when Asia opens, trade the first reaction at any untouched POI or the previous New York high or low".

1 Jan 2027 (owner: "Every strategy can not pass not possible, Find better does not work, work like a data scientist"): three flaws found on draft 88 and fixed. (1) The chart search only moved target, stop, entry and the checks: it now also tries the start's own settings (what price does at the level, the start's candles, each ticked level on / off, the session it trades in) and time in trade and trades a day (`SearchSpace::chartStart`, `chartExits`; config chart.start_tfs, windows, hold_minutes, trades_per_day). (2) "Better than the rule" needed a smaller worst fall: a version earning far more with a slightly bigger fall was thrown out. Now it is better when it earns more and either falls less or earns more per rupee of worst fall (`Search.beats`). (3) The neighbours check treated choices (break / bounce, a session, a kind of stop, the entry) as dials: settings marked `choice` have no neighbours (`Search.dial`). Draft 88 on the work copy: 331 tries, one passed every check (break instead of bounce, 4R, no time limit, stop at the last swing: +₹1,29,653 on 8 Jan to 30 Oct against −₹9,811).
Safety test of those three changes (no-edge harness, video 85 / draft 88 plan on made-up gold minutes): a "winner" in 6 of 15 searches, some passing the exam; the best luck reached +₹1,29,166, level with draft 88's winner. So the changes are NOT live (work copy only); waiting for the owner: 1 a search-level luck test (the same search on ~9 shuffled price sets, the winner must beat every luck winner), 2 the wide space with the old strict rules, 3 the old narrow search.

1 Jan 2027, owner chose option 1: the three changes above go live with **search-luck-1** (a winner must beat the best try of the same search on 19 price worlds with no edge, `search.luck_check`, worlds in their own processes). Draft 88's winner failed it (a no-edge world made +₹1,98,158). Next (owner: "then we will come to R&D"): a "why did it lose" report per strategy whose strong splits (entry hour, side, level type, +1R then stopped) become search settings.

1 Jan 2027 (owner: "analysis all losing trade … winning trade … deep analysis"): a split of a rule's trades by entry time, side, level, context (the last session's move, the start's candle size, trend) in two halves of the learning days turns into library checks and search settings: `session_move`, `candle_size`, `breakeven`, `side`. A split is trusted only when it holds in both halves; the rule built from it still needs paper or the luck test, as it was chosen from many splits.

1 Jan 2027 split-guard-1: exam days (the sealed days) are read only by the scoring pipeline. Sentinel `exam_guard.learning_only` / `trade_report` and Laravel `ExamWindow` + `TestRunTrades` hide them from analyses and pages until the strategy's exam is scored (a search's exam or paper); every read is in `storage/bot-sentinel/logs/exam-access.jsonl`.

1 Jan 2027 cost-1: one cost model for every chart-rule test, search and paper record (`config/costs.json`, `strategies/costs.py`): fees + spread by the hour + slippage by order type. Shown beside each result as "With real costs" until the owner makes `model: real` the default; then saved rules are retested on it (results move down, about 0.06R a trade on gold).

1 Jan 2027 cost-2: the owner made real costs the default (config/costs.json model real). Every trade of a test, a search (and its luck worlds), the random comparison and paper is priced with fees + spread by the hour + slippage by order type; paper trades keep their fill minutes' ranges (fill_ranges). The daily spread profile rebuild runs in sentinel@spread-book. Results made before keep the "With real costs" line beside them.
