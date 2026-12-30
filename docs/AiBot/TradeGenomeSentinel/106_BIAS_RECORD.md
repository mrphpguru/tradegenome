# 106 · The bias record — every market, every strategy setup (RULE)

Owner, 9 Dec 2026: "We are recording EMA200 15 mins; we must record the bias in detail so that it is clear … not only
for gold, for all markets … every market, every instrument and every strategy, so database optimisation is important.
Plan and build it; it is a rule now." Why: on EMA5 gold the bias at entry split the results sharply (backtest: with the
bias 68 trades 65 % won +$124; against 85 trades −$25), but it was not stored, so the paper and real trades could not be
checked against it.

## 1 · The rule

1. **Every market** with a chart (gold, silver, crude, natural gas, NIFTY, and every market added later) stores its
   multi-timeframe labels in `market_bias_runs`, continuously, from its own chart job.
2. **Every strategy setup** (EMA5, EMA buy 15M, EMA200 trendline, FVG after CHoCH, Asia box breakout, RSI 52/32, and
   every new strategy) stores the bias of its moment in `setup_biases` when its card's ready step goes out, and the
   card shows one line: `✅ Bias SHORT 3/4 · with the sell · 4H down · 1H down` (✅ with · ❌ against · ⚪ wait).
3. **Every strategy's Strategies page** splits backtest, paper and your real trades by the bias (with / wait /
   against), the 4H trend, the 1D trend and the 1H volatility (registry `conditions`).
4. It is a **record, never a filter**: no rule changes because of it. Acting on it is a new strategy version (doc 81).
5. A new strategy is done only when its setups carry the bias (its engine name in `alerts/__main__.py BIAS_KINDS`,
   the four conditions in its registry entry). A new market is done only when its chart job syncs (automatic for every
   viewer; checked in its `/api/live/status` → `bias_sync`).

## 2 · What is recorded

| Field | Meaning |
|---|---|
| bias | bias-0.1: 4H, 1H, 30M, 15M, strict majority → long / short / WAIT (setups/stage_a_bias.py DEFAULT) |
| relation | with / wait / against the setup's side |
| bull, bear | the votes (of 4) |
| meter | the chart's agreement meter −100 … +100 (1D 3 · 4H 3 · 1H 2 · 30M 1 · 15M 1) |
| l_1d … l_5m | each timeframe's label: trending up / down, turning up / down, ranging |
| v_4h, v_1h | volatility: compression / normal / expansion |
| missing | timeframes with no closed label at that moment (never counted as a reading) |
| source, versions | live or backfill · bias-0.1 / regime-0.3 (1D regime-0.4) |

The label at a moment is the newest label **closed at or before** it, never a later one (no look-ahead), exactly what
the chart shows (context/trader_view.py `row`).

## 3 · Storage (database optimisation)

- **`market_bias_runs`** (instrument_id, tf, version, label, volatility, opened_ms, known_ms, last_ms, bars): one row
  **only when a timeframe's label or volatility changes**, not per candle; the open run is stretched (`last_ms`,
  `bars`). Timeframes 1D, 4H, 1H, 30M, 15M, 5M (3M / 1M never vote and change too often). A few dozen rows per market
  per day. Unique index (instrument_id, tf, known_ms) = the lookup "label at t" is one seek.
- **`setup_biases`**: one row per setup, unique (engine, instrument_id, setup_key), index (instrument_id, at_ms).
- Laravel migration `2026_12_09_100000_create_market_bias_tables.php`. No foreign keys (as instrument_bars).

## 4 · Who writes, who reads (code)

- **Chart job** (`live/source.py _bias_sync`, after a build, at most once a minute): `context/bias_record.py sync`
  writes the runs this build knows and the store does not. The first sync after a start writes the whole history the
  chart holds (gold from 19 Jan 2026, crude / natural gas from Apr 2026, …) — the backfill needs no separate job.
- **Alert job** (`alerts/__main__.py setup_bias`, from `fire()` on a ready step): reads the chart's `/api/live/bias`
  (3 s timeout), saves `setup_biases`, adds the card line. A failure says "Bias: not known"; the alert never waits.
- **Strategies page** (`strategies/tracker.py` conditions `bias`, `bias_4h`, `bias_1d`, `vol_1h`): read from
  `market_bias_runs` at each trade's entry minute (one load per market per minute). Backtest, paper and real use the
  same lookup.
- **Monday review** (Lens, 07:30 IST, `lens/review.py _bias`; owner 9 Dec): one line per strategy × market, the paper
  trades with / wait / against the bias; a finding only when both groups have 20+ trades and "against" lost while "with" made money.
- **Viewer** `/api/live/bias_at?ms=…` (≤ 500): the labels at given instants from the chart's own rows (checks).
- Reading many instants (Strategies page, public lab): `marks/bias.py snaps_at` (moved out of `context/` 30 Dec 2026: `context/` opens no database, a nightly test checks it).
- Tests: `tests/test_sentinel_bias_record.py`.

## 5 · Not yet

RSI 52/32 options' Strategies page has its own layout (no condition tables); its cards carry the line and its setups
are stored. BTC / ETH charts are paused (memory), so their markets sync once their viewers run again.

## 6 · The short card and the grade (owner 9 Dec 2026: "one short, clear card, as time matters"; "a card per strategy and instrument")

- **One layout for every strategy and market** (`alerts/cards.py brief_text`, from each strategy's `brief` at its ready step):
  `🔴 SELL GOLD · EMA5 · Grade A` / `Entry · SL (distance) · TP or its own exit` / `Take by HH:MM` / `Why A: …` (or the
  🧭 bias line where there is no grade). The strategy's long text stays on the record (`detail`) for the page and story.
- **Grade A / B / C per strategy × market** from its own record (owner 9 Dec: "every instrument and every strategy has
  a different mechanism"): each recipe in `config/setup_grades.json` lists only the facts that held on that cell's own
  backtest AND paper record, picked from one catalog (`context/setup_grade.py CATALOG`: window, bias, trend, trend_or_bias,
  stop_min, vol, liq_flow, liq_tp, ema200; a strategy-specific fact is one new catalog entry). A = all its facts, B = some, C = none. No recipe = "Grade: not set yet" — nothing is borrowed from another market. Stored
  in `setup_biases.grade`. Recipes: `ema5|xau` (9 Dec; `a_min` 3 from 10 Dec: A = 3 or 4 of its 4 facts), `ema5|xag` (10 Dec, provisional), `asiabo|xau` and `trend200|xau` (14 Dec, provisional); every other live cell has a dated `studied` line (no fact held yet), GRADE_STUDY_2026-12-14.md; a recipe may set `a_min` (A from that many facts); each other cell gets one after its own analysis with the owner.
- **Grade table and drift alert (owner 10 Dec 2026: "it must be dynamic, and if it starts deviating from its benchmark it must alert, and we need to fix and act"):** the tracker grades every backtest and paper trade with the card's own function and today's recipe (condition `grade`, every non-RSI strategy), so the Strategies page's **Grade A / B / C** card (top of the page: backtest = benchmark · paper · your trades) re-grades at once when a recipe changes. `tracker.grade_checks`: each grade with ≥ 10 paper trades against the backtest's same grade (wins below the binomial range → watch; also losing money where the backtest made money → alert) and grade C beating A per trade (watch); they join the strategy's health. Lens pushes a newly bad grade check once a day from 08:00 IST (`lens/grade_watch.py`) with what to do; the fix (recipe change) is the owner's.
- **One question:** ✅ Took it / ✋ Skip (with a one-tap reason: busy · my view · bias against · risk / size · other), and
  ▶ Take it (PIN) from the auto job on One-click cells, which records Took itself.
- **Size by grade (owner 9 Dec 2026, "do it"):** each One-click wallet gets ▶ Full (the panel's risk) and ▶ Half (half
  the quantity, rounded down to the lot step, only at or above CoinDCX's smallest order); ⭐ marks the grade's
  suggestion (A / B Full, C Half, no grade Full). Taking one withdraws the other (auto/run.py act); the money lines show
  both. Every taken offer records its size (offers.json `size`). Auto (if ever switched on) trades Full, as tested.
- **Market section:** the 🧭 bias line plus the strategy's own context (EMA5: its 15M EMA200 line).


## Builder rules may decide with the bias (28 Dec 2026, owner "we have bias engine … we will use that here to decide")

- The record stays the record. A BUILDER rule may now use it to decide which way: only-if block `bias_side` (the trade's
  way / buy / sell; WAIT = no trade), read by the Mark Library's `marks/bias.py` from `market_bias_runs` at the start's
  instant (only labels known by then) and decided by `setups/stage_a_bias.py` DEFAULT (4H + 1H + 30M + 15M, strict
  majority) — the same bias as the chart strip and the cards; nothing computed twice. Live engines are unchanged.
- `sync` also writes runs older than the first stored one from the chart's rows, so a timeframe stored only from later
  (30M: silver / crude / natgas from late Oct, NIFTY from late Nov) gets its whole history at the next viewer start.
