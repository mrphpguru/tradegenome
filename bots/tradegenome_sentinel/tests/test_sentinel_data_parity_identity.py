import copy
import json
from datetime import timedelta
from decimal import Decimal

from helpers import T0, minute_bar, minutes, row

from bots.tradegenome_sentinel.data import gate
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.identity import dataset_id, file_identity
from bots.tradegenome_sentinel.data.parity import compare


def test_dataset_id_changes_with_one_byte_and_ignores_argument_order(tmp_path):
    a, b = tmp_path / "a.json", tmp_path / "b.json"
    a.write_text('{"rows": [1]}')
    b.write_text('{"rows": [2]}')
    first = dataset_id([a, b])
    assert dataset_id([b, a]) == first and len(first) == 12
    b.write_text('{"rows": [3]}')
    assert dataset_id([a, b]) != first
    assert file_identity(b).size == len('{"rows": [3]}')


def _native(agg, **changes):
    out = dict(agg)
    for t, fields in changes.items():
        b = out[t]
        out[t] = Bar(b.tf, b.opened_at, **{f: fields.get(f, getattr(b, f)) for f in
                                          ("open", "high", "low", "close", "volume")})
    return out


def test_parity_reports_every_difference_and_changes_nothing():
    m1 = minutes(60)
    agg = aggregate(m1, Timeframe.M15).bars
    t1, t2, t3 = (T0 + timedelta(minutes=15 * k) for k in (1, 2, 3))
    native = _native(agg, **{})
    native[t1] = Bar(Timeframe.M15, t1, agg[t1].open + Decimal("0.05"), agg[t1].high, agg[t1].low, agg[t1].close,
                     agg[t1].volume)
    native[t2] = Bar(Timeframe.M15, t2, agg[t2].open, agg[t2].high, agg[t2].low - Decimal("0.11"), agg[t2].close,
                     agg[t2].volume)
    native[t3] = Bar(Timeframe.M15, t3, *agg[t3].ohlc, agg[t3].volume + Decimal("2"))
    del native[T0]
    agg_before, native_before = copy.deepcopy(agg), copy.deepcopy(native)
    r = compare(native, agg, Timeframe.M15)
    assert agg == agg_before and native == native_before
    assert r.compared == 3 and r.ohlc_equal == 1
    assert [m.opened_at for m in r.ohlc_mismatches] == [t1, t2]
    assert r.ohlc_mismatches[0].diffs == {"open": Decimal("-0.05")} and not r.ohlc_mismatches[0].material
    assert r.ohlc_mismatches[1].diffs == {"low": Decimal("0.11")} and r.ohlc_mismatches[1].material
    assert [m.opened_at for m in r.volume_mismatches] == [t3]
    assert r.volume_mismatches[0].diffs == {"volume": Decimal("-2")}
    assert r.aggregate_only == [T0] and r.native_only == []


def test_gate_report_never_writes_the_source_cache(tmp_path, monkeypatch):
    rows1 = [row(minute_bar(i)) for i in range(3 * 60) if i != 70]
    agg = aggregate({minute_bar(i).opened_at: minute_bar(i) for i in range(3 * 60) if i != 70}, Timeframe.M15).bars
    rows15 = [row(b) for b in agg.values()]
    for name, rows in (("xau_usdt_1m.json", rows1), ("xau_usdt_15m.json", rows15)):
        (tmp_path / name).write_text(json.dumps({"downloaded_at": (T0 + timedelta(hours=4)).isoformat(),
                                                 "rows": rows}, default=str), encoding="utf-8")
    monkeypatch.setattr(gate, "CACHE_1M", tmp_path / "xau_usdt_1m.json")
    monkeypatch.setattr(gate, "CACHE_15M", tmp_path / "xau_usdt_15m.json")
    monkeypatch.setattr(gate, "MANIFEST", tmp_path / "none.json")
    monkeypatch.setattr(gate, "PERIODS", {"development": (T0, T0 + timedelta(hours=3))})
    before = {p.name: p.read_bytes() for p in tmp_path.iterdir()}
    report = gate.build_report()
    assert {p.name: p.read_bytes() for p in tmp_path.iterdir()} == before
    assert report["DQ-9"]["coach_cache_unchanged"]
    assert [g["missing_utc"] for g in report["DQ-2"]["gaps"]] == [(T0 + timedelta(minutes=70)).isoformat()]
    assert report["DQ-3"]["mismatches"] == 0
    dev = report["DQ-7"]["development"]
    assert dev["bars"]["15M"]["invalid"] == 1 and dev["decisions_excluded"] > 0
