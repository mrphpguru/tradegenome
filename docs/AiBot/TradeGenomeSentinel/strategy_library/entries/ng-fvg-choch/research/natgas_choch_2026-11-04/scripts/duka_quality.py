"""Quality review of the Dukascopy GAS.CMD/USD 1M files against the rules our CoinDCX candles pass (file integrity, rows, tick, calendar, no-trade gaps). Read-only.
Usage: duka_quality.py [sample_folder]   With a folder of overlap files, also compares them with CoinDCX. Never writes to the database or the raw folder.
"""
from __future__ import annotations

import hashlib
import json
import lzma
import sys
from collections import Counter
from datetime import UTC, date, datetime, timedelta
from decimal import Decimal
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import guard  # noqa: E402

guard.start()
import numpy as np  # noqa: E402

REPO = next(p for p in HERE.parents if (p / "bots" / "tradegenome_sentinel").is_dir())
sys.path.insert(0, str(REPO))
ROOT = REPO / "storage" / "external-data" / "dukascopy" / "gascmdusd"
SCALE, TICK = 10_000, 0.001
REC = np.dtype([("sec", ">i4"), ("o", ">i4"), ("c", ">i4"), ("l", ">i4"), ("h", ">i4"), ("v", ">f4")])


def decode(raw: bytes):
    return np.frombuffer(lzma.decompress(raw), dtype=REC)


def files() -> dict:
    out = {}
    for p in sorted((ROOT / "raw").rglob("*.bi5")):
        y, m, rest = p.parts[-3], p.parts[-2], p.name
        out[(date(int(y), int(m), int(rest[:2])), rest[3:6])] = p
    return out


def review_rows() -> None:
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.data.sessions import closed

    manifest = {}
    for line in (ROOT / "manifest.jsonl").read_text(encoding="utf-8").splitlines():
        y = json.loads(line)
        manifest[(y["day"], y["side"])] = y
    have = files()
    days = sorted({d for d, _ in have})
    first, last = days[0], days[-1]
    expected = [first + timedelta(days=i) for i in range((last - first).days + 1)]
    print(f"FILES {len(have)} from {first} to {last}; days in span {len(expected)}")
    missing = [(d, s) for d in expected for s in ("BID", "ASK") if (d, s) not in have]
    print("missing in span", len(missing), Counter(f"{d:%Y-%m} {d:%a}" for d, _ in missing).most_common(40))
    print("missing, last status", Counter(str(manifest.get((d.isoformat(), s), {}).get("status")) for d, s in missing))

    bad_hash, count_sizes, rows_bad = 0, Counter(), Counter()
    per = {}
    for (d, side), p in have.items():
        raw = p.read_bytes()
        m = manifest.get((d.isoformat(), side))
        if m is None or m.get("sha256") != hashlib.sha256(raw).hexdigest():
            bad_hash += 1
        a = decode(raw)
        count_sizes[len(a)] += 1
        if len(a) == 0:
            continue
        sec, o, c, lo, h, v = a["sec"], a["o"], a["c"], a["l"], a["h"], a["v"]
        rows_bad["not on a minute"] += int((sec % 60 != 0).sum())
        rows_bad["outside the day"] += int(((sec < 0) | (sec >= 86400)).sum())
        rows_bad["duplicate or out of order"] += int((np.diff(sec) <= 0).sum())
        rows_bad["OHLC broken"] += int(((lo > np.minimum(o, c)) | (h < np.maximum(o, c)) | (lo > h)).sum())
        rows_bad["price zero or below"] += int(((o <= 0) | (c <= 0) | (lo <= 0) | (h <= 0)).sum())
        rows_bad["volume bad"] += int((~np.isfinite(v) | (v < 0)).sum())
        rows_bad["finer than 0.001"] += int(((o % 10 != 0) | (c % 10 != 0) | (lo % 10 != 0) | (h % 10 != 0)).sum())
        per[(d, side)] = a
    print("sha256 or manifest mismatch", bad_hash, "| records per file", count_sizes.most_common(8))
    print("ROW RULES", dict(rows_bad))

    with definition.active(definition.LQ05):
        kinds, active_kinds, flat_active = Counter(), Counter(), 0
        spreads, moved_ticks, ranges = [], [], {}
        fills, long_gaps, run, prev_c, jumps, active_total = Counter(), [], 0, None, [], 0
        cross = 0
        by_month = {}
        for d in expected:
            b, k = per.get((d, "BID")), per.get((d, "ASK"))
            if b is None or k is None or len(b) != len(k) or (b["sec"] != k["sec"]).any():
                continue
            active = (b["v"] > 0) | (k["v"] > 0)
            base = datetime(d.year, d.month, d.day, tzinfo=UTC)
            sp = (k["c"] - b["c"]) / (SCALE * TICK)
            cross += int((sp < 0).sum())
            hi, low = 0, 10 ** 9
            for i, s in enumerate(b["sec"].tolist()):
                t = base + timedelta(seconds=s)
                kind = closed(t) or "open"
                kinds[kind] += 1
                if active[i]:
                    active_kinds[kind] += 1
                    active_total += 1
                    mid = (int(b["c"][i]) + int(k["c"][i])) / 2 / SCALE
                    if kind == "open":
                        spreads.append(sp[i])
                        hi, low = max(hi, int(k["h"][i])), min(low, int(b["l"][i]))
                    if prev_c is not None:
                        jumps.append((abs(mid - prev_c) / TICK, t.isoformat(), prev_c, mid))
                        if len(jumps) > 5000:
                            jumps = sorted(jumps, key=lambda x: -x[0])[:20]
                    prev_c = mid
                if kind == "open":
                    if active[i]:
                        if run:
                            fills["up to 2 minutes (our rule fills)" if run <= 2 else "3 to 30 minutes" if run <= 30 else "over 30 minutes"] += 1
                            if run > 30:
                                long_gaps.append((run, t.isoformat()))
                            run = 0
                    else:
                        run += 1
                elif run:
                    fills["runs into closed time"] += 1
                    run = 0
            if hi:
                ranges[d] = (hi - low) / SCALE, low / SCALE
            m = by_month.setdefault(f"{d:%Y-%m}", [0, 0, []])
            m[0] += int(active.sum())
            m[1] += 1
            if hi:
                m[2].append((hi - low) / SCALE)
    print("MINUTES by calendar", dict(kinds))
    print("with volume by calendar", dict(active_kinds), "total", active_total)
    print("open-market minutes without volume, by run", dict(fills))
    print("longest open-market runs", sorted(long_gaps, reverse=True)[:12])
    spreads = np.array(spreads)
    print(f"SPREAD ticks of 0.001 (open, close to close): median {np.median(spreads):.1f}, p90 {np.percentile(spreads, 90):.1f}, p99 {np.percentile(spreads, 99):.1f}, max {spreads.max():.0f}; ask below bid {cross}")
    print("largest jumps between active minutes (ticks, time, from, to)", [(round(a), t, x, y) for a, t, x, y in sorted(jumps, key=lambda x: -x[0])[:10]])
    print("MONTHS (active minutes, days, median open range)", {k: (v[0], v[1], round(float(np.median(v[2])), 3) if v[2] else None) for k, v in by_month.items()})
    print("price span", min(x[1] for x in ranges.values()), "day range median", round(float(np.median([x[0] for x in ranges.values()])), 3))


def compare(folder: Path) -> None:
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
    from bots.tradegenome_sentinel.data.session_series import build
    from bots.tradegenome_sentinel.instrument import pipeline, profile
    from bots.tradegenome_sentinel.state.structure_events import CHOCH, BOS, MSS, classify
    from bots.tradegenome_sentinel.store.db import connect

    du = {}
    days = sorted({p.name[:10] for p in folder.glob("*.bi5")})
    for day in days:
        d = date.fromisoformat(day)
        b, k = (decode((folder / f"{day}_{s}.bi5").read_bytes()) for s in ("BID", "ASK"))
        base = int(datetime(d.year, d.month, d.day, tzinfo=UTC).timestamp() * 1000)
        for i in range(min(len(b), len(k))):
            if b["v"][i] > 0 or k["v"][i] > 0:
                f = [(int(b[x][i]) + int(k[x][i])) / 2 / SCALE for x in ("o", "h", "l", "c")]
                du[base + int(b["sec"][i]) * 1000] = f
    a, z = int(datetime.fromisoformat(days[0]).replace(tzinfo=UTC).timestamp() * 1000), int((datetime.fromisoformat(days[-1]) + timedelta(days=1)).replace(tzinfo=UTC).timestamp() * 1000)
    conn = connect()
    cur = conn.cursor()
    cur.execute("SELECT open_ms, open, high, low, close, volume FROM sentinel_raw_candles WHERE pair='B-NATGAS_USDT' AND resolution='1' AND open_ms>=%s AND open_ms<%s ORDER BY open_ms", (a - 3 * 86_400_000, z))
    rows = cur.fetchall()
    conn.close()
    cd = {int(r[0]): [float(r[1]), float(r[2]), float(r[3]), float(r[4])] for r in rows if int(r[0]) >= a}
    both = sorted(set(du) & set(cd))
    print(f"\nOVERLAP {days[0]} to {days[-1]}, {len(days)} days: Dukascopy minutes {len(du)}, CoinDCX {len(cd)}, both {len(both)}; only Dukascopy {len(set(du) - set(cd))}, only CoinDCX {len(set(cd) - set(du))}")
    ratio = np.array([cd[t][3] / du[t][3] for t in both])
    print(f"price CoinDCX / Dukascopy: median {np.median(ratio):.4f}, min {ratio.min():.4f}, max {ratio.max():.4f}")
    for day in days:
        d0 = int(datetime.fromisoformat(day).replace(tzinfo=UTC).timestamp() * 1000)
        v = [cd[t][3] / du[t][3] for t in both if d0 <= t < d0 + 86_400_000]
        if v:
            print(f"  {day}: ratio {np.median(v):.4f}, minutes {len(v)}")
    t15 = sorted({t // 900_000 * 900_000 for t in both})
    def closes(src):
        out = {}
        for t in sorted(src):
            out[t // 900_000 * 900_000] = src[t][3]
        return out
    c1, c2 = closes(cd), closes(du)
    pairs = [(k, k + 900_000) for k in t15 if k in c1 and k + 900_000 in c1 and k in c2 and k + 900_000 in c2]
    r1 = np.array([np.log(c1[b] / c1[a]) for a, b in pairs])
    r2 = np.array([np.log(c2[b] / c2[a]) for a, b in pairs])
    print(f"15M moves: {len(pairs)} pairs, correlation {np.corrcoef(r1, r2)[0, 1]:.3f}, same direction {100 * float(((r1 > 0) == (r2 > 0))[(r1 != 0) & (r2 != 0)].mean()):.1f}%")
    print(f"size of a 15M move: CoinDCX median {np.median(np.abs(r1)) * 100:.3f}%, Dukascopy {np.median(np.abs(r2)) * 100:.3f}%")
    for lag in (-3, -2, -1, 0, 1, 2, 3):
        xs, ys = [], []
        for t in both:
            u, w = t + 60_000, t + lag * 60_000
            if u in cd and w in du and w + 60_000 in du:
                xs.append(cd[u][3] / cd[t][3] - 1)
                ys.append(du[w + 60_000][3] / du[w][3] - 1)
        print(f"  1M correlation with Dukascopy shifted {lag:+d} min: {np.corrcoef(xs, ys)[0, 1]:.3f}")
    rng1 = np.array([(cd[t][1] - cd[t][2]) / cd[t][3] for t in both])
    rng2 = np.array([(du[t][1] - du[t][2]) / du[t][3] for t in both])
    print(f"1M range: CoinDCX mean {rng1.mean() * 100:.3f}%, Dukascopy mean {rng2.mean() * 100:.3f}%")

    prof = profile.get("natgas")
    D = lambda x: Decimal(str(round(x, 3)))
    def events(src, start_ms):
        m1 = {datetime.fromtimestamp(t / 1000, UTC): Bar(Timeframe.M1, datetime.fromtimestamp(t / 1000, UTC), D(v[0]), D(v[1]), D(v[2]), D(v[3]), Decimal(1)) for t, v in src.items() if t >= start_ms}
        filled, _ = pipeline.fill_no_trade(prof, m1)
        keys = sorted(filled)
        with definition.active(definition.LQ05):
            ag = {tf: aggregate(filled, tf) for tf in (Timeframe.M3, Timeframe.M15)}
            s15 = build(Timeframe.M15, filled, ag, keys[-1] + timedelta(minutes=1), start=keys[0])
            return [(e.confirmed_at, e.label, e.direction) for e in classify(s15) if e.label in (BOS, CHOCH, MSS) and e.status == "confirmed"]
    e1, e2 = events(cd, a), events(du, a)
    skip = datetime.fromtimestamp(a / 1000, UTC) + timedelta(days=2)
    e1 = [e for e in e1 if e[0] >= skip]
    e2 = [e for e in e2 if e[0] >= skip]
    for name, keep in (("CHoCH", {"CHoCH"}), ("all breaks", {"CHoCH", "MSS", "BOS"})):
        x, y = [e for e in e1 if e[1] in keep], [e for e in e2 if e[1] in keep]
        same = sum(any(f[2] == e[2] and f[1] == e[1] and abs((f[0] - e[0]).total_seconds()) <= 1800 for f in y) for e in x)
        print(f"structure {name}: CoinDCX {len(x)}, Dukascopy {len(y)}, CoinDCX events with the same label and direction on Dukascopy within 30 min: {same}")


if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] != "--rows":
        compare(Path(sys.argv[1]))
    else:
        review_rows()
    print(f"peak {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB")
