# TradeGenome Sentinel — Stage 2.3: Gate Re-run after Amendment D1

Generated 2026-10-13 · spec `01_DEFINITIONS_LQ_0_2.md` (§5, amendment D1) · machine report
`storage/bot-sentinel/reports/lq-0.2/stage2_2_20261013_085321/gate.json`
(sha256 `2e20b7579cf4f054adb64a2dc92361a7ed2df43e50f2518c869f72b1f5975a26`).

The blocked run (`02_2_STAGE2_GATE_LQ_0_2.md`, development from 2026-02-01) is kept unchanged.

## Verdict: **PASS**

The only change from Stage 2.2 is the development start, **2026-02-19 00:00 IST**. Thresholds, definitions, data,
the history cut and the session calendar are unchanged.

| DQ | Status |
|---|---|
| DQ-1 Identity | **Passed**: `lq02_dataset_id 1bc363b5ff5c` (unchanged); `periods_id ef5d6df58cda` |
| DQ-2 1M integrity | **Passed**: 0 missing open-market minutes after the cut |
| DQ-3 15M mismatches | **Passed**: 0 unexplained material mismatches among lq-0.2 inputs |
| DQ-4 Native parity | **Passed**: same; no native 3M (recorded) |
| DQ-5 Session series | **Passed**: 0 invalid entries; nothing before the cut |
| DQ-6 Volume | **Passed (reported)** |
| DQ-7 Exclusion ≤ 2% | **Passed**: see below |
| DQ-8 Closed windows | **Passed** |
| DQ-9 Never fabricate | **Passed**: coach cache unchanged; session bars are the aggregation objects |

## DQ-7

| Period | UTC boundaries | All 3M instants | Open-market | Unevaluable | % open / % all | ≤ 2% |
|---|---|---|---|---|---|---|
| Warm-up | 2026-01-19 12:00 → 2026-02-18 18:30 | 14,530 | 10,250 | 10,199 | 99.50 / 70.19 | not gated |
| **Development** | 2026-02-18 18:30 → 2026-06-23 18:30 | 60,000 | 40,960 | **0** | **0.00 / 0.00** | **Yes** |
| **Validation** | 2026-06-23 18:30 → 2026-08-16 18:30 | 25,920 | 17,529 | **0** | **0.00 / 0.00** | **Yes** |
| Holdout | 2026-08-16 18:30 → 2026-10-10 11:44 | 26,264 | 18,400 | 0 | 0.00 / 0.00 | quality only |

**Period separation**, every check true:
- starts at the history cut;
- ordered and non-empty;
- contiguous with no overlap;
- inside the data;
- development opens (18:30 UTC) after the latest warm-up milestone, the 4H fact set at 16:00 UTC on 2026-02-18.

Only 51 warm-up instants at its very end are evaluable. That is expected: warm-up exists to initialise.

**What this means:**
- Development is about 4.1 months and validation about 7.7 weeks.
- No decision in either period is unevaluable for data, indicator or history reasons on this dataset. The holdout
  remains sealed for outcomes.

## Tests

`bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider` → **102 passed**.
The new test is `test_lq02_periods_are_contiguous_and_development_opens_after_every_warmup_milestone`.
