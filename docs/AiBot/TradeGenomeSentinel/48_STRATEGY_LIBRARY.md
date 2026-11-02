# 48 · Strategy library — ideas, versions, backtest runs and results in one place

Status: **steps 1–2 built 2026-10-30 (format + EMA5 filled in; run view with review chart).** Owner decisions
2026-10-30: files in git (not the Laravel database); include the older SR and BO modules; track structure **engines** as
well as strategies; new ideas come in **through the page** (Claude helps when needed). Research only: nothing in the
library places an order or changes a live process.

## 1 · Where things live

| What | Where | Branch |
|---|---|---|
| Library data (entries, versions, runs, trades, reviews) | `docs/AiBot/TradeGenomeSentinel/strategy_library/` | **main** |
| Library code (format check, measures, build, page) | `bots/tradegenome_sentinel/library/` | **main** |
| Strategy / backtest code | its own research folder | **its own branch** (e.g. `exp/ema5-snapback`) |

Main holds write-ups and results only. Each run records the branch and commit of the code that produced it, so the
rule "experiment code never merges into main" stays intact.

## 2 · The model

```
Entry (strategy or engine)     an idea: name, kind, status, your words, decisions log, next ideas
 └─ Version                    frozen rules + parameters; a fingerprint locks them once a run exists
     ├─ chart.json             candles + indicators around the trades (shared by the runs)
     ├─ reviews/<who>.json     your ✓ / ✗ / ? + note per signal (shared by every run of the version)
     └─ Run                    one backtest: settings, period, costs, data file hash, code commit
         ├─ run.json           + the standard measures (written by the build)
         └─ trades.json        every trade with its marks (C1, C2, … or whatever the strategy names)
```

- **A version's rules never change once it has runs.** The build refuses ("make a new version instead"). A new
  version names its `parent` and says what `changes`.
- **Settings vs versions:** values tried side by side under the same rules (B1 / B2, E1 / E2, target / stop sizes) are
  run settings. A change to the rules themselves (e.g. "+ 1H trend filter") is a new version.

### Status

| Kind | Statuses |
|---|---|
| strategy | idea · specced · testing · tested · promising · parked · rejected · validation · shadow · live · retired |
| engine | idea · specced · experiment · display · live · superseded · rejected |

## 3 · Files (format 1)

**`entries/<id>/entry.json`** (`tg-library-entry/1`): `id` (= folder; lower case, digits, `. _ -`), `kind`
(`strategy` | `engine`), `name`, `markets`, `timeframes`, `status`, `status_note`, `created`, `updated`, `idea`,
`docs` (paths), `decisions` (`date`, `by`, `decision`), `focus_run` (`<version>/<run>`), `next_ideas`, `tags`.

**`versions/<v>/version.json`** (`tg-library-version/1`): `id` (= folder), `name`, `created`, `parent`, `changes`,
`rules` (text), `parameters` (object), `spec`, `code` (`branch`, `script`), `fingerprint` (written by the build:
first 12 hex of SHA-256 over `rules` + `parameters`).

**`runs/<run>/run.json`** (`tg-library-run/1`): `id` (= folder), `entry`, `version`, `title`, `created`, `primary`,
`market`, `timeframe`, `period` (`name` = development | validation | holdout | forward | live, `from`, `to` in UTC),
`settings` (incl. `describe`), `costs` (`fee_per_fill`, `slippage_pts`, `spread`, `usd_per_point`), `data` (`source`,
`sha256`, counts), `code` (`branch`, `commit`, `script`, `uncommitted_changes`), `engines`, `counts`, `sensitivity`,
`chart` (relative path). Written by the build: `measures`, `comparable_key`.

**`runs/<run>/trades.json`** (`tg-library-trades/1`): `trades[]` with `id`, `signal` (stable across runs of a
version; reviews key on it), `side` (long | short), `entry_time`, `exit_time` (UTC `YYYY-MM-DDTHH:MM:SSZ`), `entry`,
`exit`, `stop`, `target`, `risk_pts`, `result` (win | loss | other), `gross_pts`, `fees_pts`, `net_pts`, `net_usd`,
`minutes`, `marks[]` (`time`, `label`), `facts` (free key → value). Prices and money are strings (exact decimals).

**`versions/<v>/chart.json`** (`tg-library-chart/1`): `timeframe`, `columns` (`time` = UTC seconds of the candle
open, `open`, `high`, `low`, `close`, then indicator columns), `indicators[]` (`column`, `label`), `candles[]`. Only
windows around the trades, and **never a candle past the run's period** (no peeking into sealed data).

## 4 · Standard measures (every run, same code: `library/metrics.py`)

Trades · wins · losses · win % with its chance range (± 1.96 · √(p(1−p)/n)) · **break-even win %** (average net loss
/ (average net win + average net loss); none when a win still loses after fees) · average net per trade (points and R)
· total (points and USD) · average fees · profit factor · worst drawdown (USD) · worst losing streak · median time in
trade · splits by session (UTC hours: Asia 23–07, London 07–12, New York 12–21, other), side and month (IST).
Descriptive only; the page always shows the sample size.

**Like-for-like:** `comparable_key` = hash of market, timeframe, period window, fees, slippage, spread and the data
file's SHA-256. Compare (step 4) only calls two runs comparable when the keys match; otherwise it says "not like-for-like".

**Sealed periods:** a run on `validation` or `holdout` is shown with a red banner and listed as a build warning.

## 5 · The page — `http://127.0.0.1:8795/`

Start: `powershell -ExecutionPolicy Bypass -File D:\laragon\www\tradegenome\bots\tradegenome_sentinel\library\start_library.ps1`
(binds 127.0.0.1 only; restart after a reboot). Reads the files on every request, so `git pull` shows at once.

- **Library** (`/`): every entry, its versions and runs with the headline measures; ★ = the primary run.
- **Run** (`/run?path=…`): setup line (period, settings, costs, code commit, data hash, like-for-like key), measure
  tiles, slippage sensitivity, **review chart** (candles + indicators, the trade's marks, entry / stop / target lines,
  entry arrow and exit), trade list, account curve and splits. ← → move between trades; filters for wins, losses,
  sides, not yet reviewed and ✗. **✓ / ✗ / ? + note** (keys 1 / 2 / 3) per trade answers "does the chart match the
  rule?"; it is saved at once to `versions/<v>/reviews/<who>.json` (`?who=` on the URL; default `owner`). The run
  switcher keeps the same signal.

## 6 · Adding a run (today: from a research script)

1. On the strategy's branch, an exporter writes `run.json` + `trades.json` (+ `chart.json`) into the main library
   folder. Example: `research_ema5_2026-10-30/scripts/export_library.py` on `exp/ema5-snapback` (reuses the backtest's
   own functions).
2. On main: `bots/.venv/Scripts/python.exe -I bots/tradegenome_sentinel/library/build.py` → checks the format, writes
   fingerprints, measures and like-for-like keys. Errors write nothing.
3. Commit the library folder on main.

## 7 · Plan

| Step | What | State |
|---|---|---|
| 1 | Format (this doc) + EMA5 filled in (entry, version 0.1, 24 runs, chart) | **done 2026-10-30** |
| 2 | Run view with the review chart | **done 2026-10-30** |
| 3 | Library + Strategy views; **add an idea / version / decision from the page** | next |
| 4 | Compare view (2–4 runs, measures side by side, curves on one chart, like-for-like check) | |
| 5 | Backfill: SR (sr-0.1 … 0.5) and BO (bo-0.1) from their docs / comparison scripts; engines (struct-0.1, struct-0.2, trader-structure-0.1 / 0.2, swing-naming-0.1, fast-structure-0.1, regime-0.2 / 0.3 / n0.1) from doc 46 | |
| 6 | Later: copy a strategy that goes live into the Laravel app's strategy store | |

## 8 · EMA5 in the library (2026-10-30)

`entries/ema5-snapback/`: version 0.1 (rules fingerprint `e3bcc541ba83`), 24 runs = B1 / B2 × E1 / E2 × six target /
stop sizes at slippage 0 (slippage 0.10 / 0.25 totals in each run's `sensitivity`). Primary run
`b1-e1-tp10-sl10`: 41 trades, 18 wins, 43.9 % (± 15.2), break-even 54.7 %, −$35.52, worst drawdown −$37.01: the
README's numbers exactly. Data: home's gated gold cache, SHA-256 `58fa3a120a90…`; code `exp/ema5-snapback` @ `9e92c4a`.
Chart: 4,085 3M candles, all inside the development period.
