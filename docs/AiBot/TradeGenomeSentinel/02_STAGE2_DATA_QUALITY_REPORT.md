# TradeGenome Sentinel — Stage 2 Data-Quality Report

Generated 2026-10-13 · specification `01_DEFINITIONS.md` (`lq-0.1`) §7 · machine report
`storage/bot-sentinel/reports/stage2_20261013_071145/report.json` (every number below comes from it).

## Verdict: **BLOCKED**

| Gate | Result | Why |
|---|---|---|
| DQ-1 Dataset identity | **PASS** | Recorded below |
| DQ-2 1M integrity + volume | **PASS** | 4 missing minutes listed and explained as source omissions; volume preserved on every bar |
| DQ-3 27 native-15M mismatches | **FAIL (brief rule)** | 7 material mismatches stay unexplained. They are confined to the warm-up and excluded (see note). |
| DQ-4 Native 5M / 15M / 1H / 4H parity, 3M | **FAIL (brief rule)** | Same signature as DQ-3: 33 material (5M 23, 15M 7 = the DQ-3 bars, 1H 2, 4H 1), unexplained, all before 2026-01-20. No native 3M exists. |
| DQ-5 Alignment and completeness | **PASS** | All built bars aligned; incomplete buckets listed |
| DQ-6 Volume parity | **PASS (reported)** | Volume is not used by `lq-0.1` |
| DQ-7 Exclusion ≤ 2% | **FAIL** | Development **3.82%**, validation **5.18%** of decision instants unevaluable |
| DQ-8 Closed-window profile | **PASS** | Profile confirms §1.11 in both DST regimes. Owner confirmation requested. |
| DQ-9 Never fabricate | **PASS** | Coach cache byte-identical before and after; nothing filled or substituted |

**Note on DQ-3/DQ-4.** The spec (§7) lets an unexplained material mismatch pass if its trading day is excluded, and
that exclusion is applied. The Stage 2 brief is stricter: *"If a material mismatch remains unexplained … report
BLOCKED."* The brief's rule is applied here. The gate is BLOCKED independently of this point, because DQ-7 fails.

**No strategy work and no performance figure may follow until the owner resolves §10.**

---

## 1 · What was built (Stage 2 code)

`bots/tradegenome_sentinel/data/`, read-only. It imports nothing from `bots.xau_screenshot`, and this is tested in both
directions.

| File | Role |
|---|---|
| `bars.py` | `Timeframe` (1M, 3M, 5M, 15M, 1H, 4H), timeframe-aware `Bar` with UTC `opened_at`/`closes_at`, Decimal OHLC and volume, `valid`. Epoch-aligned `bucket_open`. |
| `loader.py` | Read-only loader for any timeframe. JSON decimals are parsed exactly (`parse_float=Decimal`). Reports malformed, misaligned, unfinished-at-download, inconsistent OHLC, negative/missing volume, exact and conflicting duplicates, and gaps. Repairs nothing. |
| `aggregate.py` | 1M → 3M/5M/15M/1H/4H, complete buckets only (summed volume). Incomplete buckets are reported as leading / trailing / missing, with the exact absent minutes. |
| `asof.py` | `MarketData` + `AsOfView(t)`. `completed(tf)` returns bars with `closes_at <= t` only. `forming(tf)` returns a separate `FormingBar` type built from 1M bars closed by `t`. |
| `identity.py` | File SHA-256 and `dataset_id`, the same construction as the coach's, so the same files give the same id |
| `parity.py` | Native vs aggregate comparison, OHLC and volume separately, `material` = an OHLC difference > 0.10 points. Changes neither input. |
| `native.py` | Public, credential-free GET of CoinDCX candles into `storage/bot-sentinel/native/`, with provenance in every file |
| `gate.py`, `__main__.py` | `fetch` and `report` commands that produce the machine report |

---

## 2 · DQ-1 Dataset identity

| Item | Value |
|---|---|
| **dataset_id** | **`fc03190649f0`** (identical to the coach's experiment dataset id for the same files) |
| `storage/bot-backtest/xau_usdt_1m.json` | 43,534,706 B · sha256 `58fa3a120a90eb09876dad650e83352fad5292c40372b86e55e39547dad59670` |
| `storage/bot-backtest/xau_usdt_15m.json` | 2,931,729 B · sha256 `3ed70e26ec12fe0948b055a59a4bbb415e653e9729dd7b0e968e4aa434d5ba9b` |
| Cache downloaded | 2026-10-10 11:44:05 UTC (17:14 IST) |

Native reference files: downloaded 2026-10-13 07:07 UTC, public endpoint, no credentials, kept separate.
Provenance (request log per page) is inside each file and in `native/manifest.json`.

| File | Bytes | sha256 |
|---|---|---|
| `native_5_20260109_20261010.json` | 8,758,516 | `e0d5fd1691cec3c00f3ca6d3f60bd1ed96cdc144967cb6e31f6f3aa83e220972` |
| `native_15_20260109_20261010.json` | 2,932,631 | `4f652efc2553c67d8f18801be2bd055d976efea28a99f4858eab14ea536f1b28` |
| `native_60_20260109_20261010.json` | 736,871 | `9c6dfc65bd6895f58c3f65d6159ac10f05703a8ff7fd85ebe1572f045cde40e8` |
| `native_240_20260109_20261010.json` | 185,507 | `0bd7cd45288cdb0f88b026f23f0ac9b6ebaba990b69d7c62ed79a5d74f20e236` |
| 21 fresh 1M windows `native_1_*_wNN_*.json` | — | listed with hashes in `report.json` → `DQ-1.native_reference_files` |

The fresh 1M windows each cover a mismatch or a gap, padded by one hour either side.

---

## 3 · DQ-2 1M integrity and volume

**Series:** 394,684 rows → **394,644 valid bars**, 2026-01-09 10:16 → 2026-10-10 11:43 UTC.

**Issues:**
- 40 exact duplicates: one copy kept each, reported.
- 0 conflicting duplicates; 0 inconsistent OHLC; 0 misaligned; 0 malformed; 0 rows still forming at download.

**Volume:**
- Present on every bar (0 missing, 0 negative). 555 bars have zero volume.
- Maximum 37,614.301; at most 3 decimal places.
- Parsed exactly as Decimal and preserved through aggregation. The coach's parsers drop volume; this loader does not.

**The four missing 1M bars:**

| Missing minute (UTC) | Weekday (UTC) | Market | Native 15M OHLC = the 14 present minutes? | Native volume − Σ14 minutes | In today's re-download? |
|---|---|---|---|---|---|
| 2026-04-12 18:38 | Sun | closed (weekend) | yes | +23.028 | **no** |
| 2026-06-20 22:15 | Sat | closed (weekend) | no: open only (native 4156.99 = previous close; 14-minute open 4156.94) | +8.518 | **no** |
| 2026-07-11 20:52 | Sat | closed (weekend) | yes | +0.077 | **no** |
| 2026-07-11 21:51 | Sat | closed (weekend) | yes | +0.109 | **no** |

**Reading (evidence-supported):**
- Trades occurred in every one of these minutes, because CoinDCX's own 15M volume exceeds the 14 present minutes.
- So these are **missing 1M records at the source**, not no-trade minutes.
- They are still absent from the source three days later.
- All four fall inside the spot-gold weekend closure.

Neighbouring bars are in `report.json` → `DQ-2.gaps`. **Not filled.**

---

## 4 · DQ-3 The 27 native-15M vs aggregated-15M mismatches (cached files)

Out of 26,298 compared 15M bars, 26,271 match exactly and 27 differ. Eight of the 27 are material (an OHLC difference
over 0.10).

### 4.1 Re-download test

- Today's native 15M is **byte-for-byte identical in values** to the cached native 15M for every closed bar.
- Today's 1M is identical to the cached 1M on all 3,345 re-downloaded minutes (OHLC and volume).

So nothing was revised after 2026-10-10. Each disagreement is a stable property of CoinDCX's two series.

### 4.2 Classes

| Class | Count | Material | Explained? | Evidence |
|---|---|---|---|---|
| **Native outage** (2026-03-27 02:15 UTC) | 1 | 1 | **Yes**: the native bar is truncated and the 1M data is complete | See below |
| **Open-price signature** (2026-01-10 → 01-18) | 26 | 7 | **No** | See below |

**Native outage, the evidence:**
- Every native series has a hole straight after this bucket: 15M 02:30–04:00, 5M 02:20–04:05.
- The native bar's volume (223.679) is a fraction of the 1M sum (4,394.214), and its range lies inside the 1M range.
- All 15 1M bars are present and unchanged on re-download.
- **Native 1H 03:00 equals the 1M aggregate exactly, including volume (11,854.650)**, which corroborates the 1M data
  inside the outage.
- The native bar matches no prefix of the 1M minutes exactly. Its volume falls between the first one (126.886) and
  first two (302.057) minutes, so it was cut during the bucket's second minute.

**Open-price signature, the evidence:**
- In all 26 cases the 1M bucket's first open **equals the previous 1M close**. The base rate for 15M-boundary minutes
  in that period is 303 / 918 = 33%, so 26 / 26 is far beyond chance.
- The **native open lies outside the first 1M bar's traded range** in every case.
- High or low differ only where the open is the bar's extreme. Close and volume are identical.
- Both sides are unchanged on re-download.
- 25 of the 26 fall in the spot-gold weekend and 1 in the daily break (EST windows; see §9).

Candle data cannot show which open is correct. Two readings fit:
- the 1M builder carried the previous close as the open, and the opening trade is missing from the 1M record; or
- the native series used a different price source for its open.

**Status: unresolved.**

### 4.3 The 8 material mismatches

| Bucket (UTC) | Class | Native open (outage row: OHLC, vol) | Aggregate open (outage row: OHLC, vol) | Diff (agg − native) |
|---|---|---|---|---|
| 2026-01-10 15:45 | open signature | 4509.98 | 4510.30 | open +0.32 |
| 2026-01-10 21:15 | open signature | 4510.74 | 4510.58 | open −0.16, low −0.02 |
| 2026-01-11 08:00 | open signature | 4512.83 | 4512.99 | open +0.16, high +0.16 |
| 2026-01-17 20:30 | open signature | 4594.73 | 4594.85 | open +0.12 |
| 2026-01-17 21:00 | open signature | 4594.72 | 4594.98 | open +0.26 |
| 2026-01-17 21:45 | open signature | 4596.83 | 4596.41 | open −0.42, low −0.10 |
| 2026-01-18 10:45 | open signature | 4601.09 | 4600.96 | open −0.13, low −0.13 |
| 2026-03-27 02:15 | **native outage (explained)** | 4438.06 / 4438.63 / 4436.65 / 4437.84, vol 223.679 | 4438.06 / 4438.63 / 4426.52 / 4434.17, vol 4394.214 | low −10.13, close −3.67, vol +4170.535 |

Full OHLCV for both sides, the 15 source 1M bars, the previous 1M bar and the fresh re-download for every one of the
27 are in `report.json` → `DQ-3.rows`.

### 4.4 Buckets present on only one side

- **Native-only:** 5 buckets. One is 2026-01-09 10:15, where the 1M data starts at 10:16. The other four are the
  buckets around the four missing minutes (§3).
- **Aggregate-only:** 6 buckets, 2026-03-27 02:30–03:45, the native outage.

---

## 5 · DQ-4 Native parity per timeframe

The 1M aggregate is compared with today's native bars for every bucket closed by the cache end.

| TF | Native | Compared | OHLC equal | Mismatches | Material | Classes | Native-only / Aggregate-only | Native gaps |
|---|---|---|---|---|---|---|---|---|
| **3M** | — | — | — | — | — | **No native reference: the endpoint returns HTTP 400 for resolution 3** (probed 2026-10-13 07:07 UTC; 1/5/15/60/240 return 200) | — | — |
| 5M | 78,909 | 78,903 | 78,825 | 78 | 24 | 77 open signature (23 material) · 1 outage | 5 / 21 | 2026-03-27 02:20, 21 bars |
| 15M | 26,304 | 26,298 | 26,271 | 27 | 8 | 26 open signature (7) · 1 outage | 5 / 6 | 2026-03-27 02:30, 6 bars |
| 1H | 6,578 | 6,572 | 6,565 | 7 | 3 | 6 open signature (2) · 1 outage | 5 / 0 | none |
| 4H | 1,645 | 1,640 | 1,637 | 3 | 2 | 2 open signature (1) · 1 outage | 4 / 0 | none |

- The native-only buckets are the data start plus the buckets holding the four missing minutes.
- **Every** open-signature mismatch, on every timeframe, falls between 2026-01-09 22:50 and 2026-01-19 22:35 UTC.
- 110 of 111 are inside a closed-market window. The exception is 5M 2026-01-15 21:40 (Thursday, 20 min before the
  daily break, 0.10, not material).
- The largest open difference is 1.01 points (5M).
- From 2026-01-20 to the end of the data, native and aggregate OHLC agree on every compared bucket of every timeframe,
  except the explained 2026-03-27 outage.

**Verified:** 1H and 4H over the full period (the coach checked only 95 and 23 bars). Bucket boundaries are identical:
native 1H opens at :00 UTC (:30 IST), native 4H at 00/04/08… UTC.

---

## 6 · DQ-5 Alignment and completeness

| TF | Complete bars | Incomplete: leading / missing / trailing | Missing buckets (UTC) |
|---|---|---|---|
| 3M | 131,544 | 1 / 4 / 1 | 04-12 18:36 · 06-20 22:15 · 07-11 20:51 · 07-11 21:51 |
| 5M | 78,924 | 1 / 4 / 1 | 04-12 18:35 · 06-20 22:15 · 07-11 20:50 · 07-11 21:50 |
| 15M | 26,304 | 1 / 4 / 1 | 04-12 18:30 · 06-20 22:15 · 07-11 20:45 · 07-11 21:45 |
| 1H | 6,572 | 1 / 4 / 1 | 04-12 18:00 · 06-20 22:00 · 07-11 20:00 · 07-11 21:00 |
| 4H | 1,640 | 1 / 3 / 1 | 04-12 16:00 · 06-20 20:00 · 07-11 20:00 |

- Every complete bar is aligned to its timeframe.
- The only holes are the four missing minutes; both July minutes fall in the same 4H bucket.
- Leading = the data starts inside the bucket. Trailing = the bucket was still open at download.
- None of these were built.

---

## 7 · DQ-6 Volume parity

Volume-only differences (OHLC equal):

| Series | Compared | Volume equal | Volume-only differences | Aggregate below native | Aggregate above native | Largest shortfall |
|---|---|---|---|---|---|---|
| 15M (cached) | 26,298 | 26,268 | 29 | 29 | 0 | −92.142 |
| 5M | 78,903 | 78,876 | 26 | 26 | 0 | −92.142 |
| 1H | 6,572 | 6,540 | 31 | 31 | 0 | −92.142 |
| 4H | 1,640 | 1,610 | 29 | 29 | 0 | −92.142 |

- Volume aggregation is exact (Decimal) and otherwise equal to native.
- When they differ, the 1M sum is **always lower**, never higher. That is consistent with the 1M record occasionally
  missing trades, the same direction as the four missing minutes.
- About half the cases are in closed-market windows.
- `lq-0.1` uses no volume, so this blocks only future volume features. Per-bucket rows are in `report.json` → `DQ-6`.

---

## 8 · DQ-7 Exclusion map

### 8.1 How it was measured

**Periods:** IST midnights, matching the coach's experiment periods. Two measures are reported.

- **Bar level:** invalid buckets ÷ expected buckets, per timeframe.
- **Decision level (the gate):** every 3M close in the period is a decision instant.
  - It is unevaluable if any §3 window touches an invalid bucket. Windows are the last N completed buckets: 3M 16,
    5M 16, 15M 50 (EMA), 1H 16, 4H 16. 16 = ATR 15 plus the deciding bar.
  - An *unexplained material* mismatch also excludes ±24 h around its bucket on every timeframe. That is a
    conservative superset of its trading day, since trading days need New York time (§9).

### 8.2 Results

| Period | 3M decision instants | Unevaluable | **%** | Gate (≤ 2%) | Invalid bars 1M / 3M / 5M / 15M / 1H / 4H |
|---|---|---|---|---|---|
| Warm-up 01-09 → 02-01 | 11,040 | 6,084 | 55.11 | (not gated) | 10,345 / 3,450 / 2,069 / 691 / 174 / 45 (≈31%, the January exclusions) |
| **Development** 02-01 → 06-24 | 68,640 | 2,621 | **3.82** | **FAIL** | 2 / 2 / 2 / 2 / 2 / 2 (≤ 0.23% of bars) |
| **Validation** 06-24 → 08-17 | 25,920 | 1,342 | **5.18** | **FAIL** | 2 / 2 / 2 / 2 / 2 / 1 (≤ 0.31% of bars) |
| Holdout 08-17 → end | 26,264 | 0 | 0.00 | (sealed; quality only) | 0 everywhere |

### 8.3 Cause

**Only** the four weekend 1M omissions affect development and validation. Each invalidates one 4H bar, and the 4H
16-bar window (ATR) then makes **64 hours** of following decisions unevaluable, which spills into Monday and Tuesday.

| Unevaluable instants by window | 3M | 5M | 15M | 1H | 4H |
|---|---|---|---|---|---|
| Development | 32 | 53 | 500 | 640 | **2,560** |
| Validation | 32 | 46 | 270 | 340 | **1,280** |

(These overlap; the 4H window alone accounts for 2,560 of 2,621 in development.) The data loss is tiny (two minutes
per period). The excluded share comes from the spec's rule that windows are never bridged.

---

## 9 · DQ-8 Closed-market profile (§1.11)

**Method:**
- 1M bars by UTC weekday-hour, split at the 2026 US DST start (2026-03-08).
- `tzdata` is not installed (see §11), so the split date is a stated constant used for reporting only. The data layer
  itself is UTC-only.
- Measured per cell: median 1M range, median volume, and flat-bar (`high == low`) share. Full tables are in
  `report.json` → `DQ-8`.

| Window per §1.11 | Before DST (EST, UTC−5) | After DST (EDT, UTC−4) | Evidence |
|---|---|---|---|
| Weekend close, Fri 17:00 NY | Fri 22:00 UTC | Fri 21:00 UTC | Median range Fri 21:00 → 1.29 / 22:00 → **0.70** (before); 20:00 → 0.84 / 21:00 → **0.17** (after) |
| Weekend, Sat | — | — | Median range 0.35–0.42 (before); **0.01–0.03** (after); flat bars up to 13.5% / 4.3% |
| Reopen, Sun 18:00 NY | Sun 23:00 UTC | Sun 22:00 UTC | Median range Sun 22:00 0.93 → **23:00 5.00** (before); 21:00 0.34 → **22:00 2.04** (after); volume ×10 |
| Daily break, Mon–Thu 17–18 NY | 22:00 UTC | 21:00 UTC | The lowest-range weekday hour in each regime: 0.71–1.07 (before, 22 UTC); **0.16–0.23** (after, 21 UTC), against 0.65–1.23 either side |

The profile **confirms the §1.11 windows and their DST shift.** The weekend is not empty on CoinDCX: volume is small
but non-zero. After March it is nearly frozen; median range 0.01 is one tick.

The flat-bar share understates weekend thinness after DST, because ranges of 0.01 are not flat. Median range is the
better indicator.

**Owner confirmation requested** before freezing.

---

## 10 · DQ-9 Never fabricate

- The coach cache sha256 is identical before and after the report (above).
- No interpolation, forward-fill, repair, or native-for-aggregate substitution (in either direction). Invalid buckets
  are not built.
- Native data is used only as a comparison reference, in a separate directory with provenance.
- Tests cover this (§12).

---

## 11 · Unresolved issues and the evidence needed

| # | Issue | Blocks | Evidence or decision needed |
|---|---|---|---|
| 1 | **DQ-7: weekend 1M omissions → 3.82% / 5.18% unevaluable** | Gate | Not fixable with data: the minutes are absent from the source today. **An owner decision on the spec is needed** (thresholds are not relaxed here). Options: **(a)** compute ATR/EMA/swing series over open-market bars only, so a closed-window hole cannot propagate. This matches §1.11's intent (thin-market facts are already excluded) and needs `tzdata`. **(b)** Make a decision unevaluable only when a window it *actually reads* at that instant touches an invalid bar (e.g. 4H ATR is read when a 4H fact forms, not at every 3M close). **(c)** Accept the exclusion by changing the 2% limit (owner only). After the choice, the gate is re-run unchanged. |
| 2 | **Open-price signature, 2026-01-09 → 01-19** (111 mismatches across 5M/15M/1H/4H, 33 material, unexplained) | Gate (brief rule) | Evidence that would resolve it: CoinDCX trade-level history or documentation of its candle-open construction for that period. No such endpoint is verified, and none was called. Otherwise an owner decision: accept the ±24 h exclusion (it already leaves development and validation untouched) or start the warm-up on 2026-01-20. The latter is a spec change. |
| 3 | Warm-up loses about 31% of its bars to (2) | Not gated | If (2) stays excluded, the usable warm-up is 2026-01-19 12:00 UTC → 02-01 (about 12.5 days, about 75 4H bars). Whether that is enough for 4H structure becomes visible only in Stage 3. |
| 4 | 1M volume shortfall vs native in about 0.1% of buckets | Future volume features only | Not used by `lq-0.1` |
| 5 | `tzdata` not installed | Stage 3 (§1.11 windows, trading days) | **Dependency reported, not installed.** `zoneinfo` raises `ZoneInfoNotFoundError` for `America/New_York` in `bots/.venv` (Python 3.14.7, Windows). Needs `pip install tzdata` with owner approval. |
| 6 | No native 3M reference | Nothing | 3M is verified only through 1M completeness and the 1M → 5M/15M parity |

---

## 12 · Tests

`bots/tradegenome_sentinel/tests/` — **50 passed** (`bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q
-p no:cacheprovider`, 1.5 s). The coach's suite was not run, because no coach file changed.

| File | Covers |
|---|---|
| `test_sentinel_data_aggregate.py` | Epoch alignment for all five timeframes, including IST :30 / 4H 01:30 boundaries · exact OHLCV aggregates · a missing minute → incomplete, never filled · whole-bucket holes · leading/trailing partial buckets · unknown volume propagates · UTC required · input unchanged |
| `test_sentinel_data_loader.py` | Gaps · exact and conflicting duplicates · inconsistent OHLC, negative/missing volume, misaligned, malformed · forming-at-download at the exact boundary · rows not mutated · exact Decimal from JSON |
| `test_sentinel_data_asof.py` | `completed()` never returns a bar closing after `t`, across 33 cut times × 6 timeframes · exact close boundary · HTF visibility at 10:47 · `FormingBar` is a separate type built from closed minutes · no forming bar on a boundary or for 1M · holes flagged · changing future data cannot change a past view · truncated input gives identical views |
| `test_sentinel_data_parity_identity.py` | `dataset_id` changes with one byte and ignores argument order · parity reports OHLC and volume differences and the material threshold, and changes neither input · the gate report leaves its source files byte-identical |
| `test_sentinel_isolation.py` | AST: no `bots.xau_screenshot` import in the TradeGenome Sentinel, and no `tradegenome_sentinel` import in the coach · importing the data layer loads no coach module (subprocess) |

---

## 13 · Reproduce

```
bots\.venv\Scripts\python.exe -I -c "import sys; sys.path.insert(0, r'E:/laragon/www/tradegenome'); from bots.tradegenome_sentinel.data.__main__ import main; main(['fetch'])"
bots\.venv\Scripts\python.exe -I -c "import sys; sys.path.insert(0, r'E:/laragon/www/tradegenome'); from bots.tradegenome_sentinel.data.__main__ import main; main(['report'])"
```

`fetch` downloads again, so it gives new native files with a new fetch time. `report` is deterministic for the same
files.

**Next step:** owner decisions on §11 items 1, 2 and 5. Then the gate is re-run. Stage 3 (fact detectors) does not
start before the gate passes and the report is approved.
