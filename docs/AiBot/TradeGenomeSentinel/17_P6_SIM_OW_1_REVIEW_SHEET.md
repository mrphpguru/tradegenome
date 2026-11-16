# 17 · P6 SIM-OW-1 review sheet — owner chart spot-check of `p6_682c7a465b785170`

Prepared 2026-10-15 (office) by Claude for the owner's review.

**16 Nov 2026: the review panel was removed from the viewer's Research tab** at the owner's request. These are kept
unchanged as the research archive:
- the P6 run and the review records;
- `GET /api/p6/trades`, `POST /api/p6/review` and `p6review.js` (with their tests).

**Status: SIM-OW-1 CLOSED** by owner decision, 2026-10-15, with a documented limitation. The record is
`15_P6_SIMULATION_SPEC_SIM_0_1.md` §18.6.
- **Results:** 3 Pass; 2 Unable to verify; 0 Discrepancy; 0 Missing.
- **The two stop exits** are corroborated by CoinDCX data, but independent market-data confirmation was unavailable.
  Both remain Unable to verify.
- **Closing SIM-OW-1 does not accept P6 as a whole** and does not authorise P7.
- The owner's results live in the append-only review records
  (`storage/bot-sentinel/p6-reviews/p6_682c7a465b785170/`). The owner rows below are left as prepared.

| Item | Value |
|---|---|
| Run | `p6_682c7a465b785170` (`sim-0.1`, plan hash `682c7a465b785170`) |
| Run files | `sim.jsonl` `5f51a893…21d6c`, `metrics.json` `113c07f7…cd2024` |
| Variant reviewed | `base` (max hold 3 h, touch target, daily limits on) |
| Source of bars | the gated 1M cache `storage/bot-backtest/xau_usdt_1m.json` (the same file the viewer replays), development minutes only |
| Unchanged | rules, source artefacts and the P6 run |

## How the five were chosen

Together they cover:
- both modules and both directions;
- all three exit types (stop, target, max-hold time) and both stop roundings (long down, short up);
- all three development subperiods;
- each of WITH_TREND, COUNTERTREND and TRANSITION;
- both sr context types (POI and sweep).

Two have specific stories:
- `2ba8090b` is the one same-instant rank tie in development; its partner `38703d2d` was blocked by `POSITION_OPEN`.
- `f43e31f6` is the one SETUP whose stale "entry pending" state affected 7 assessment labels in the frozen ledger (spec §1).

| # | Candidate | Book | Dir | Why |
|---|---|---|---|---|
| 1 | `0231caf3e4addb45` | sr | long | sr time exit; 4H POI context; SP1; the earliest SETUP |
| 2 | `77b7bf87dd0797ea` | sr | short | sr stop, short (rounded up); sweep context; SP2; the O-2 survivor that reached SETUP |
| 3 | `605d467449395610` | bo | long | the bo target touch fill; SP1 |
| 4 | `2ba8090bdbdc7547` | bo | long | bo stop after 2 bars, rounded down; the rank tie (partner blocked); SP2 |
| 5 | `f43e31f631d68181` | bo | short | bo time exit, short; SP3; Sunday-evening session |

## What Claude checked, and how (data level, not visual)

For each trade, an independent script re-walked the raw cache rows against the levels recorded at `C` and compared
the result with the simulator record. The script is in the appendix and is written without `research/simulate.py`.
It:
- parsed the cache JSON directly, with exact decimals;
- de-duplicated the rows (0 conflicting duplicates);
- read no minute at or after the development end.

**Result: all 5 agree** on the entry price, the exit bar, the exit price, the exit reason and the bars held. The P
and E bars reached neither level. The recheck passed: room ≥ 10.00, room ≥ 1.5 × 1R, and stop sanity, which comes from
the record's recheck block.

**This is not a chart observation.** The visual check below is the owner's.

## The five trades

Times are shown as UTC / IST (the chart zone) / New York. `C` is the SETUP instant; `A = C + 20 s`. The eligible bar is
the 1M bar opening at `C + 1 min`. "P bar" is the 1M bar opening at `C` (the pre-entry check). Stops are shown as
recorded (24 decimal places) and as the tick fill.

### 1 · `0231caf3e4addb45` — sr long, time exit

| Field | Value |
|---|---|
| SETUP `C` | 2026-02-23 09:03 UTC / 14:33 IST / Mon 04:03 NY |
| Eligible entry bar | 09:04 UTC / 14:34 IST: eligible (open-market, ≥ `A`; no closure until 17:00 NY) |
| Entry / stop / target | 5144.68 / 5124.9604… (tick 5124.96) / 5178.76 · 1R 19.72 · room at fill 34.08 |
| P bar (09:03) | O 5145.14 H 5145.23 L 5143.80 C 5144.99: neither level |
| E bar (09:04) | O **5144.68** H 5145.34 L 5144.30 C 5145.00 |
| Path before exit | high 5165.84, low 5143.73: neither level |
| Exit | the 180th bar opening 12:03 UTC / 17:33 IST, closing 12:04: O 5154.31 H 5155.64 L 5153.84 **C 5155.55** → `time` at 5155.55 |
| Result | gross +0.55R; net +0.48R (fee 0.01% + 0.10) |
| Claude data check | agrees |
| **Owner chart observation** | |
| **Agrees? / discrepancy / class** | |

### 2 · `77b7bf87dd0797ea` — sr short, stop

| Field | Value |
|---|---|
| SETUP `C` | 2026-05-05 14:21 UTC / 19:51 IST / Tue 10:21 NY |
| Eligible entry bar | 14:22 UTC / 19:52 IST: eligible |
| Entry / stop / target | 4573.61 / 4587.2941… (tick fill **4587.30**, rounded up) / 4542.39 · 1R 13.68 · room 31.22 |
| P bar (14:21) | O 4572.52 H 4574.00 L 4572.30 C 4573.60: neither level |
| E bar (14:22) | O **4573.61** H 4579.41 L 4573.61 C 4578.60 |
| Bar before exit (14:24) | O 4579.54 H 4582.47 L 4579.54 C 4582.16 |
| Exit bar (14:25 UTC / 19:55 IST) | O 4582.17 **H 4587.57** L 4582.16 C 4585.00 → `stop` at 4587.30 (4th bar) |
| Result | gross −1.00R; net −1.08R |
| Claude data check | agrees |
| **Owner chart observation** | |
| **Agrees? / discrepancy / class** | |

### 3 · `605d467449395610` — bo long, target

| Field | Value |
|---|---|
| SETUP `C` | 2026-02-27 14:45 UTC / 20:15 IST / Fri 09:45 NY |
| Eligible entry bar | 14:46 UTC / 20:16 IST: eligible (Friday; the weekend closure at 17:00 NY is more than 3 h later) |
| Entry / stop / target | 5224.43 / 5215.7419… (tick 5215.74) / 5253.40 · 1R 8.69 · room 28.97 |
| P bar (14:45) | O 5227.45 H 5227.61 L 5223.81 C 5224.44: neither level |
| E bar (14:46) | O **5224.43** H 5226.64 L 5223.46 C 5224.03 |
| Path before exit | high 5246.47, low 5217.24: neither level (closest to the stop: 1.50 above it) |
| Exit bar (15:58 UTC / 21:28 IST) | O 5246.45 **H 5254.63** L 5245.30 C 5245.31 → `target`, touch fill at 5253.40 (73rd bar) |
| Result | gross +3.33R; net +3.20R |
| Claude data check | agrees |
| **Owner chart observation** | |
| **Agrees? / discrepancy / class** | |

### 4 · `2ba8090bdbdc7547` — bo long, stop (rank tie)

| Field | Value |
|---|---|
| SETUP `C` | 2026-03-30 13:39 UTC / 19:09 IST / Mon 09:39 NY. Same instant as `38703d2d`, identical levels; rank 1 of 2 |
| Eligible entry bar | 13:40 UTC / 19:10 IST: eligible |
| Entry / stop / target | 4560.01 / 4549.9788… (tick fill **4549.97**, rounded down) / 4585.00 · 1R 10.03 · room 24.99 |
| P bar (13:39) | O 4558.98 H 4561.00 L 4557.10 C 4560.00: neither level |
| E bar (13:40) | O **4560.01** H 4560.63 L 4555.59 C 4556.41 |
| Exit bar (13:41 UTC / 19:11 IST) | O 4556.40 H 4556.57 **L 4548.28** C 4549.43 → `stop` at 4549.97 (2nd bar) |
| Partner | `38703d2d3e493c8b`: `blocked POSITION_OPEN` (this trade's exit is known at 13:42 > 13:39) |
| Result | gross −1.00R; net −1.11R |
| Claude data check | agrees |
| **Owner chart observation** | |
| **Agrees? / discrepancy / class** | |

### 5 · `f43e31f631d68181` — bo short, time exit

| Field | Value |
|---|---|
| SETUP `C` | 2026-05-11 01:27 UTC / 06:57 IST / Sun 21:27 NY (Monday's session) |
| Eligible entry bar | 01:28 UTC / 06:58 IST: eligible |
| Entry / stop / target | 4703.29 / 4709.6098… (tick 4709.61) / 4662.20 · 1R 6.32 · room 41.09 |
| P bar (01:27) | O 4705.20 H 4706.16 L 4703.04 C 4703.23: neither level |
| E bar (01:28) | O **4703.29** H 4703.88 L 4701.66 C 4703.54 |
| Path before exit | high 4704.79, low 4673.87: neither level |
| Exit | the 180th bar opening 04:27 UTC / 09:57 IST: O 4677.12 H 4678.10 L 4677.11 **C 4678.09** → `time` at 4678.09 |
| Result | gross +3.99R; net +3.81R |
| Claude data check | agrees |
| **Owner chart observation** | |
| **Agrees? / discrepancy / class** | |

## Chart evidence the owner needs

1. **Start the viewer:** `bots\tradegenome_sentinel\viewer\run_viewer.cmd`, then **Replay**.
   - Port 8765 may already be used by a concurrent session; give another port, e.g. `run_viewer.cmd 8766`.
2. **Pick the day in IST**, and set the chart to **1M**.
3. **Optional levels:** *Opportunity candidates* → run `p4_fbb36b5102a1` → the candidate id draws its recorded
   entry-ref, stop and target lines as at `C`.
   - The viewer has **no P6 overlay**. The entry and exit bars are read from the times above.
4. **For each trade, confirm on the chart:**
   - (a) the eligible bar's **open** equals the entry price;
   - (b) the P bar and every bar between entry and exit stay strictly inside stop ↔ target;
   - (c) the exit bar is the **first** bar whose high (or low) reaches the target (or stop); for a time exit, the 180th
     bar's close;
   - (d) the exit price as listed. A stop fills at the stop rounded one tick against the trade; a target fills at the
     target price, never at a better print.
5. **Record** an agreement or a discrepancy in each owner row.
   - **Classes:** `data` (the chart shows different OHLC), `timing` (wrong bar or zone), `rule` (the bars agree but the
     outcome contradicts the approved spec), `display` (a cosmetic issue only).
   - **A `rule` discrepancy stops here for an owner decision:** no code change and no replacement run.

**Limit of this check.** The viewer renders the same cache file the simulator read. A chart check therefore confirms
the rendering, the timing and the rules against those bars. It is not a second data source. An independent source
would be CoinDCX's own historical chart for these development-period dates; no validation or holdout dates are
involved.

## Observations so far (none is a discrepancy)

| # | Observation | Class | Action |
|---|---|---|---|
| O-1 | Trade 4's exit bar traded 1.69 points beyond the stop (low 4548.28 against fill 4549.97). The fill is at the stop by the approved touch model (lq-0.1 §4; G-12). Adverse execution beyond the stop is represented only by the slippage rows, which reach 0.50. | fill-model note, not a discrepancy | Owner awareness. Any change would be a new fill model (`sim-0.2`) and needs an owner decision. |
| O-2 | A zero value divided by 1R is serialised as `0E+22` (trade 2, `mfe.r`). The value is exactly 0. | display | None now. A cosmetic serialisation fix would be a new run, so it waits for the owner. |

## Appendix · the extraction script (read-only; reproduces every number above)

Run it with `bots\.venv\Scripts\python.exe -I ow1_sheet.py E:/laragon/www/tradegenome`. It reads the cache and
`sim.jsonl` only. The calendar check is a minimal restatement of lq-0.2 §0.2, which is sufficient for these five dates
(none is near Good Friday).

```python
import json, sys
from datetime import datetime, timedelta, timezone
from decimal import Decimal as D, ROUND_FLOOR, ROUND_CEILING
from zoneinfo import ZoneInfo
UTC, NY = timezone.utc, ZoneInfo("America/New_York")
REPO = sys.argv[1]
RUN = f"{REPO}/storage/bot-sentinel/research/p6_682c7a465b785170/sim.jsonl"
CACHE = f"{REPO}/storage/bot-backtest/xau_usdt_1m.json"
DEV_END = datetime(2026, 6, 23, 18, 30, tzinfo=UTC)
PICK = ["0231caf3", "77b7bf87", "605d4674", "2ba8090b", "f43e31f6"]
M = timedelta(minutes=1)
bars = {}
for r in json.loads(open(CACHE, encoding="utf-8").read(), parse_float=D, parse_int=D)["rows"]:
    t = datetime.fromtimestamp(int(r["time"]) / 1000, UTC)
    if t < DEV_END:
        bars[t] = (D(r["open"]), D(r["high"]), D(r["low"]), D(r["close"]))
def closed(t):
    n = t.astimezone(NY); wd, h = n.weekday(), n.hour
    return (wd == 4 and h >= 17) or wd == 5 or (wd == 6 and h < 18) or (wd <= 3 and h == 17)
for line in open(RUN, encoding="utf-8"):
    r = json.loads(line)
    if r["variant"] != "base" or r["book"] not in ("book:sweep_reclaim", "book:breakout_retest") \
            or r["candidate"][:8] not in PICK:
        continue
    L = r["direction"] == "long"; C = datetime.fromisoformat(r["C"]); E = C + M
    stop, target = D(r["levels_at_C"]["stop"]), D(r["levels_at_C"]["targets"][0]["price"])
    entry, m, n, ex = bars[E][0], E, 0, None
    while ex is None:
        o, h, l, c = bars[m]; n += 1
        if (o <= stop) if L else (o >= stop): ex = ("stop", o)
        elif (o >= target) if L else (o <= target): ex = ("target", target)
        elif closed(m + M): ex = ("session_close", o)
        elif (l <= stop) if L else (h >= stop): ex = ("stop", stop.quantize(D("0.01"), ROUND_FLOOR if L else ROUND_CEILING))
        elif (h >= target) if L else (l <= target): ex = ("target", target)
        elif n == 180: ex = ("time", c)
        else: m += M
    sim = r["exit"]
    print(r["candidate"], entry, ex, m.isoformat(), n, "|", sim["reason"], sim["price"], sim["at_bar_open"],
          r["bars_held"], "AGREE" if (D(sim["price"]) == ex[1] and sim["at_bar_open"] == m.isoformat()
                                      and sim["reason"] == ex[0] and n == r["bars_held"]) else "DIFFER")
```
