# SB-3 · First slice: SB-1 strategies for the Truth Lab test queue

> **Status 13 Dec 2026: APPROVED by the owner ("Build as planned"); Laravel step 1 + approval page BUILT.** Built as: the
> blocks are the IR nodes themselves (no primitive expansion stored in v1; the evaluator runs each block with the
> existing Sentinel code, §4b.1). Files: `contracts/strategy_vocabulary.json`, `contracts/strategy_ir.schema.json`,
> `contracts/rule_draft.schema.json`, sample `contracts/samples/strategy_ir_v1_london_pullback.json`,
> `app/Domain/StrategyCompiler/Blocks/*`, `app/Domain/PublicLab/Actions/{ImportRuleDraft,DecideRuleDraft}.php`,
> admin `/admin/system/lab-requests?draft=<id>`. Approve writes `storage/bot-sentinel/strategy-ir/<key>.v<version_id>.json`.
> Next: Sentinel `strategies/ir_eval.py` (acceptance: London pullback = 24 trades, −7.68R) and draft.py emitting rule_draft v1.

> **Status:** PLAN, waiting on the owner (13 Dec 2026). Owner's asks that started it: "build the blocks next" (card, 13 Dec
> 23:54 IST) and "The building block will be in laravel not in sentinel as our rule" (23:55 IST).
> **Builds on, never changes:** SB-1 (grammar, FROZEN), SB-2 (builder UX: blocks, Vocabulary Registry §5, producers §8–9),
> ONE_PRODUCT_PLAN (definition in the Laravel registry, evaluation in the Python engine), doc 111/113 (Truth Lab, queue).
> **Mockup:** `docs/AiBot/TradeGenomeSentinel/mockups/114_rule_draft_approval_mockup.html` (the approval step).

**Mockups:** [118](../AiBot/TradeGenomeSentinel/mockups/118_rule_picture_mockup.html) a rule as a picture, checks that fix themselves (built) · [117](../AiBot/TradeGenomeSentinel/mockups/117_strategy_builder_mockup.html) the one strategy builder (built) · [115](../AiBot/TradeGenomeSentinel/mockups/115_strategy_control_panel_mockup.html) control panel of one strategy: test, paper, live (partly) · [114](../AiBot/TradeGenomeSentinel/mockups/114_rule_draft_approval_mockup.html) Approve a rule draft (built). Owner's words: [mockup list](../AiBot/TradeGenomeSentinel/mockups/README.md).

## 1 · Why this, not a new block format

A video's rules must become something the engine runs with no hand-written code. SB-1 already is that language
(`WHEN <conditions> DO <action> SIZED <risk> UNTIL <exit>`), SB-2 §5 already names the "blocks" (the Vocabulary
Registry: trader phrase → IR macro) and SB-2 §9 already plans AI as a producer of the same IR ("never executed
blind", it lands in the builder for confirmation). The Laravel `StrategyCompiler` is scaffolding (71 files, one
NoopPass). So this slice gives SB-1 its first concrete schema and its first producer/consumer pair, which SB-1 §9
steps 2–3 and SB-2 §11.5 ask for. No parallel copy (SC-1).

## 2 · Who owns what

| Piece | Owner | Where |
|---|---|---|
| IR v1 schema (SB-1 §6, memoryless single-object slice + SEQUENCE + Variable/SET for levels like a box) | **contract**, read by both | `contracts/strategy_ir.schema.json` |
| Vocabulary Registry v1 (the blocks), expansion to IR, validation, plain-words sheet | **Laravel** | `app/Domain/StrategyCompiler` (Registry, a validate pass, a render pass) |
| Rule versions (IR stored per version), drafts, approvals | **Laravel** (migration) | `strategy_versions` gains `ir` (json) + a `lab_rule_drafts` table (request, IR, choices, state) |
| Approval screens | **Laravel** | Test requests admin page (mockup 114) |
| Gemini draft (AI producer, SB-2 §9) | **Sentinel job** writes, **Laravel** validates | the draft is IR macros + a list of choices; invalid or unknown → needs a person |
| Evaluating IR over candles: bench, random control, sealed months, later paper | **Sentinel** (one evaluator, same code for backtest and paper) | reuses box / sweep / FVG / CHoCH / EMA / ATR code; never a second copy |

## 3 · Vocabulary Registry v1 (about 10 blocks)

Box (window high/low) · Trend (swing highs/lows over a window) · Pullback (% of a range against the trend) ·
Break (close past a level) · Sweep (past a level, close back inside) · Structure shift (close past the last swing) ·
FVG (3-candle gap) · EMA (side or cross) · Candle (close direction, engulfing / pin / inside, multi-timeframe
agreement) · Orders (close / limit at a level / stop past a candle, valid n bars) · Stop (candle, swing, points, ATR) ·
Target (R, level, none) · Manage (breakeven at xR, trail, half off) · Time exit. Each is a named macro over SB-1
primitives, expandable ("show me what this means"), with its numbers as params (SB-1 §6: optimisation = sweepable
params, which is also what "Still fails if…" uses).

## 4 · Settling SB-1 §8 for this slice

1. Signal library **closed** (curated registry) — SB-1's own recommendation.
2. Variable scope: trade + strategy owners first, schema not capped at two (SB-1 recommendation).
3. One strategy definition: the Truth Lab tests and Austin's paper strategies use the same IR + registry; the Sentinel
   library entry points at the Laravel version.
4. Option-chain conditions: out of this slice (no point-in-time chain history).
5. Execution fidelity: fees, slippage and fills stay in the evaluator (bench), never in the IR.

## 4b · Contract details agreed with the Sentinel side (13 Dec)

1. **Macro kept beside its expansion.** Each block in the IR is `{macro: "fvg", params, expansion}`. The evaluator runs a
   macro with the registered Sentinel code (one FVG definition, SC-1) and uses the primitive expansion only for logic
   outside macros. Acceptance: one fixture where both paths give the same result.
2. **Vocabulary as a contract file**: `contracts/strategy_vocabulary.json` (names, typed params with units and ranges,
   plain-words template), owned by Laravel. Sentinel reads it for the Gemini prompt and for a coverage check: a macro
   with no Sentinel implementation means needs_person, never a silent skip.
3. **Semantics in the IR contract**, each with an example: trigger = bar close per tf; two timeframes "close together"
   = the smaller candle that ends the bigger one, both true; SEQUENCE steps in order, each with a window (from/to or
   within n bars), reset at the session/day boundary, one active instance; order validity in bars of the signal's tf,
   unfilled = no trade; fill at the level, or the 1M open when it opens beyond it; stop and target in one minute = stop
   (entry minute included); time exit at that minute's open; windows `[from, to)` in an IANA zone (DST by the zone);
   max trades per day; a window with under 60 % of its minutes = no trade that day. Fees, slippage and the random
   control stay in the bench.
4. **Where it runs**: drafts, approvals, versions and IR live in the **T40 Laravel** (the registry machine, next to the
   Gemini key, Telegram and the bench). `php artisan lab:draft-import <file>` validates a Gemini draft;
   `php artisan lab:draft-decide <id> approve|reject|needs-person` is what the Telegram buttons call. Hetzner keeps
   receiving published result files only. Sentinel never writes Laravel tables.
5. **Identity**: the Sentinel registry entry points at `ir_version_id` + content hash. A stored version's IR is never
   changed; an edit is a new version, so the bench's one-shot sealed months key on that version.

## 4c · Strategy control panel, phase 1: Test now (mockup 115, owner 14 Dec 2026 "Ok do let me see")

An approved draft's card on Strategies › Ideas and rule drafts is the strategy's control panel: stage bar (Draft →
Approved → Backtest → Paper → Live alerts → One-click → Auto, doc 101 stages), **Test now** with a period and market,
the test runs table, the result, and the history of every decision. Phase 1 = Test now; paper, live alerts,
One-click and Auto follow in that order (paper needs Sentinel's live runner for block rules).

- Record: table `strategy_test_runs` (Laravel migration 2026_12_14_140000), model `App\Domain\Strategy\Models\StrategyTestRun`,
  actions `QueueTestRun` (owner) and `RecordTestRun` (Sentinel's write-back).
- Periods: `all` = the **official** test (bench's whole window, sealed last 61 days, 1,000 random runs, second market;
  gives the verdict), once per version × market (a failed run may be queued again). `3m` / `6m` / `custom` = **explore**:
  Sentinel ends the window where the sealed part begins (the bench owns the sealed rule), never a verdict
  (`RecordTestRun` nulls it). Markets: xau, xag, cl, ng (CoinDCX data from Jan 2026; 1 year possible from Jan 2027).
- Sentinel's door (never writes tables): `php artisan strategy:test-runs due` → JSON list {id, version_id, ir_key,
  ir_hash, ir_file, market, second_market, kind, period, from, to}; `start <id>`; `finish <id> <result.json>`;
  `fail <id> <reason>`. Result JSON: {trades, net_r, win_pct, random_beaten_pct, sealed {trades, net_r},
  second_market {market, trades, net_r}, verdict, verdict_basis, from_ms, to_ms}; trades and net_r required.
  If the nightly run already benched the version, the official run reports that same result (no second sealed run).
- The page polls every 10 s while a run waits or runs.
- Each trade (owner 14 Dec "I want explore each trade"): the result's `trade_list` [{entry_ms, exit_ms, conf_ms, side, entry,
  stop, target, exit, exit_kind, status, r, ses, net_pts}] (else Sentinel's full file
  `storage/bot-sentinel/strategy-test-runs/run-<id>.json`) fills the "Each trade" drawer; a trade's time opens its Story:
  `<market path>?mode=replay&date=<UTC day of entry>&story=irpaper|v<version>|<conf_ms>` (path/port from the app map,
  `App\\Domain\\Strategy\\Support\\ViewerLink`).

## 4d · Control panel phase 2: paper trading (owner 14 Dec 2026 "Ok"; "means Sentinel will deploy as others like gold EMA")

- Record: table `strategy_stage_changes` (migration 2026_12_14_160000; newest row per version × market = current stage),
  enum `StrategyStage` (paper, paused; live stages in phase 3), action `ChangeStrategyStage`. Start paper needs a done
  official test on that market (no verdict needed, owner 11 Dec); pause only from paper.
- Sentinel reads `php artisan strategy:stages` → JSON [{version_id, ir_key, ir_hash, ir_file, market, stage, since}]
  (paused left out) and trades every "paper" entry like the hand-coded strategies: one shared runner on candle close
  (speed rule), the step-by-step Telegram card (doc 86), paper record, Strategies page, Story view.
- Paper record back to Laravel (read only): `storage/bot-sentinel/strategy-paper/v<version id>__<market>.json` =
  {since, updated_at, summary {trades, win_pct, net_r, avg_r}, trades [...]} with the bench's fees. The panel shows
  Backtest vs paper from it (`App\Domain\Strategy\Support\PaperRecord`).

## 4e · Strategy builder skeleton (owner 14 Dec 2026: "build skeleton, wait for review, we will go slow; build and use what we have")

The first, small piece of the general builder (plan doc claude.ai/artifact/7GwwYgXTThZqW5rvqaseGf, mockup 117). It uses only
what exists: the 14 blocks, rule format v1, the validator and plain-words renderer, rule drafts, and the Approve → Test now →
Paper flow. Page `/admin/system/strategy-builder` (owner only): market and time, steps added from the setup blocks (window or
"within N candles", every setting a dropdown or number, refs offered as "Step n · Block · output"), the trade (entry, stop,
target, up to 4 manage, up to 2 time exits), plain words and checks live. Save = `SaveBuiltRule`: an undecided draft is
updated (the AI's "doesn't fit" notes are cleared because a person built it); an approved or not-testable draft is never
changed, a new draft keeps its key so approval adds a version to the same strategy. A new rule takes its key from its name.
Crypto markets only (`QueueTestRun::MARKETS`). Not in the skeleton: chart preview, templates beyond "Start from" (blank, the
London pullback example, any draft), AI changes, optimise, India pack and options, new blocks. Next only after the owner's review.

**15 Dec, later (owner "Ok do it"):** optional top-level `day_limits` (stop after N losses, after N in a row, or after N losses switch the steps to another chart for the rest of the day; semantics in the schema description).

**15 Dec (owner "Go", NIFTY on our data allowed, private):** block 15 `candle_pair` (two consecutive closed candles of
opposite colour in the window, `colours` either / red_then_green / green_then_red, `skip_first` candles ignored at the
window start; outputs high, low, range, far, near, candle = the second), added without a vocabulary version bump because it
is additive; then `break` of the pair gives the direction. `nifty` joined the Test now markets as "NIFTY 50 (private)" (no
second market; results never published until the owner decides at launch). Rule drafts carry an optional `transcript`
([{at: "m:ss", text}], contracts/rule_draft.schema.json), shown on the drafts page with links to that moment of the video
and in the builder. "Ask for this piece" in the builder (a not-fitting rule, a transcript line, or the owner's own words)
stores `rule_piece_requests`; `lab:pieces` lists them and `lab:pieces added <id> <block>` closes one once its block exists.

**16 Dec (owner "implement this on builder", video "TLM Strategy Pro Part 1", Trader Like Manu; Gemini draft #10):** general
pieces, additive (no vocabulary version bump): `ema` condition `touch_with_direction` (the first candle whose range reaches the
EMA and closes on one side; that side is the direction) and optional EMA settings for any condition: `patterns` (the candle
must also be one of: doji, hammer, strong, engulfing, pin, close with direction; new setting type `enums`, ticked boxes via
`toggleChoice`), `min_away_atr` (since the close was last on the other side, price first ran at least N ATR(14) beyond the
EMA: the "move in one go" before the pullback), `cross_bars` + `max_crosses` (no zigzag: at most N closes across the EMA in
the last M candles). Candle shapes `doji` (body > 0 and ≤ 30 % of the range, any colour), `hammer` (pin bar of any colour:
tail against the trade ≥ 2 × body) and `strong` (trade colour, body ≥ 60 % of the range and ≥ 1.5 × the previous body) also
join the `candle` block. An EMA step can now have a window or "within N candles" in the builder (a first EMA step must have a
window; a later one may stay on the step before's candle). Sentinel `ir_eval` computes the day's EMA once per day
(`_ema_day`; 30 days of gold 1M in 0.8 s). The video's reading: gold 1M, EMA 16 touch, doji / hammer / strong candle, run
≥ 1 ATR first, ≤ 2 crosses in 30 candles, entry at the close, stop at the candle's other end, 10 R, at most 3 a day (1 ATR,
30 candles and 2 crosses are our reading; the video gives no numbers).

## 4f · Builder: chart side by side + start from a video (owner 16 Dec 2026: "Ok let's do it, keep user friendly and easy to understand what he is building")

Agreed in the thread before any code (owner: "no code, only discussion; once finalized then coding").

**Start from a video.** A box at the top of Build a strategy: paste a YouTube link, "Read the video". The same Gemini
draft as `publiclab draft` (`draft.own`: model fallbacks, timed transcript, `lab:draft-import`, cap 5 a day, the Telegram
card) runs at once in the Sentinel `builder` job; the page says "Reading the video… about 2 minutes" and opens the new
draft in the builder (transcript, amber "doesn't fit" rows) when it is ready, or says why not.

**The chart beside the rule.** Laptop: the builder on the left, the chart on the right (sticky, in the aside above the
plain words). Phone: a "Rules | Chart" switch at the top. About 2 seconds after the last change of a valid rule (saved
or not) the Sentinel `builder` job runs it over the last 30 days of the market's 1-minute data and returns up to three
examples (newest win, newest loss, newest trade; fewer when there are fewer), each as Sentinel's own Story (numbered
steps, entry / SL / TP, the EMA line for an EMA step), drawn by story.js in the page (one renderer, as the lab's trade
page), with "N setups in 30 days". No setup: it names the step no day got past. Tap "Show" on a step and the chart
frames that step. Never heavy in the page: one preview at a time per person, the newest wins, results kept 15 min.

**Video or our choice.** For a draft from a video every plain-words line shows green "from the video m:ss" (a link to
that moment, from the draft's marks) or amber "our choice" (the draft's choices, or no mark); a line changed in the
builder shows "changed by you".

**Transport.** Laravel pushes jobs to Redis list `builder:jobs` ({id, kind: preview | video, user, ir | url}); the job
`sentinel@builder` (`publiclab/builder.py`, nice 10) takes them, keeps only each person's newest preview, and writes
`builder:result:<id>` (15 min). The page polls only while it waits. Sentinel never writes Laravel tables (the draft
import stays `lab:draft-import`).

**Built 16 Dec, LIVE 16 Dec 21:53 IST (owner "Yes both"):** Laravel `App\Livewire\Admin\BuilderChart` + `BuilderVideo` (their own
components inside the builder, so their polling never redraws the form; found in testing: a poll re-render reset a
half-typed time), `PublicLab\Services\BuilderJobs` (Redis), plain-words origin tags in `StrategyBuilder::origins()`
(the AI's own reading = the draft's `raw` reply). Sentinel `publiclab/builder.py` (job `builder` in
ops/linux/sentinel_job.py). The chart is the lab's host `resources/js/lab-story.js` (one renderer: `setBars`,
`makeChart`, `ownTf` shared with the public trade page, which was re-checked on phone + laptop). Example times in IST,
the chart's clock. ir_eval's run-first ATR now reads the day's cache (same trades, 30 days of gold 1M 0.4 s, a strict
rule 6 s → 1 s). Deploy: `git pull`, `npm run build` (CSS + JS), `systemctl enable --now sentinel@builder`.

## 4g · The rule as a picture + checks that fix themselves (owner 17 Dec 2026: "it is next to impossible to build … visualise it, put it in image"; "those must be clickable and must help to fix if possible"; mockup 118 → "Ok great implement it")

- **Picture:** `StrategyCompiler\Blocks\RulePicture` draws the rule from its own steps (one small drawing per block: box,
  candle pair, trend, pullback, break, sweep, EMA, FVG, structure shift, candle; then entry, stop, target), rendered by
  `partials/rule-picture.blade.php` in the builder's "What the rule does" card (tokens only). A level the rule points at
  but has no step for is drawn red dashed ("missing “box”", "target ?"). Not real prices: the chart below shows those.
- **Checks:** `StrategyCompiler\Blocks\IrDoctor` turns IrValidator's messages into plain sentences with the builder field
  they are about (tap → Rules tab, scroll, outline) and, where safe, "Fix it for me" with what it will do: add a missing
  step it can name (box, trend, fvg …; a window step takes the user's window, which then looks 4 hours after it), move a
  step up, set "buy or sell decided by", give a first step a window. Never a number the video did not give.
- **AI drafts mend themselves:** `ImportRuleDraft::mend()` applies the add / move fixes on import and keeps each as a
  choice with `auto: true`; the builder tags that line "added for you: the AI left it out".
- **Chart:** says why it is empty ("Fix the 2 red checks …", "no day got past step N").
- **Bug found and fixed:** `ir_eval.story()` did not keep run_day's "never before the last exit", so with a window step
  (box) the story of a day's second trade was never found and the builder drew no examples (test added).

## 4h · Sessions from the global catalog (THUMB RULE owner 17 Dec 2026: "everywhere from now will use global session"; "start build")

- `config/sessions.json` sess-1.2 gains `named`: anchors (Globex open, CME close, Tokyo open / close, London open /
  close, NY open, NY cash open / close, NSE open / close, MCX open / close following New York summer time) and windows
  (pre_tokyo = Globex range, tokyo_ib, asia, london_ib, london, london_kz, newyork, ny_kz, ny_cash, ny_ib, cme_day,
  nse_day, nse_ib, mcx_session, mcx_ib), each with its market sets; `nifty` joined `market_sets` as nse (its session
  tables now use NSE buckets, doc 75).
- Readers: `session_catalog.named_windows / resolve` (Python) and `SessionCatalog::namedWindows / resolve / clock / words`
  (PHP); a window on a rule day is the instance that STARTS on that date in the rule's zone; the cross-language test
  compares Python and PHP over a year of dates, five zones and both DST changes.
- Rule format v1 (additive): a step's window may be `{"session": id, "minutes"?: n}` (schema + IrValidator: known id, of
  the rule's market set, minutes 5–600 only for a window with a length). ir_eval resolves it per day; story() finds a
  trade past midnight in the day its window started (test).
- Builder: "When" = A session | Clock times | Within N candles | On step N's candle; the session list is the market's
  set; words "Pre-Tokyo range (Globex range) (now 18:00–19:00 New York)"; the picture names the session.
- AI drafts: the Gemini prompt lists the named windows and must use them when the video names a session.
- Not yet: the chart's own shading of the new named windows (sessions.js reads world windows only); value area.

## 5 · Order of work

1. IR v1 schema + 10 blocks + validator + plain-words renderer, with SB-1 §11 strategies as acceptance tests (Laravel).
2. Evaluator v1 in Sentinel; acceptance: london-pullback 0.1 as IR gives exactly the hand-coded bench result.
3. Gemini emits blocks; draft → `lab_rule_drafts`; Telegram ✅ / ❌ and the admin page (after mockup 114 is approved).
4. Approved draft → strategy version with IR → bench the next night → result page (doc 113 chain, unchanged).

Out of scope: the full visual builder canvas (SB-2), user-authored macros, options, portfolios.
