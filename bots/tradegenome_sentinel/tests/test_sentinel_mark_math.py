"""The Mark Library indicators (config/marks.json family 'indicator', owner 24 Dec 2026: "add most imp indicator to our
library to use everywhere"): known values, and Laravel's MarkMath giving the same numbers as marks/indicators.py."""
from __future__ import annotations

import json
import math
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.marks import indicators as I

REPO = Path(__file__).resolve().parents[3]
BOOT = ("require 'vendor/autoload.php'; $app = require 'bootstrap/app.php';"
        "$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();")


def _series(m: int = 160):
    c = [100 + 8 * math.sin(i / 6) + 0.07 * i + (3 if i % 37 == 0 else 0) for i in range(m)]
    c[50:55] = [c[49]] * 5  # a flat run
    h = [x + 0.6 + (i % 4) * 0.3 for i, x in enumerate(c)]
    lo = [x - 0.8 - (i % 3) * 0.25 for i, x in enumerate(c)]
    v = [float(0 if i % 29 == 0 else 1 + i % 7) for i in range(m)]
    s = [i // 40 for i in range(m)]
    return h, lo, c, v, s


def _python(h, lo, c, v, s) -> dict:
    return {"ema": I.ema(c, 20), "sma": I.sma(c, 20), "rsi": I.rsi(c, 14), "atr": I.atr(h, lo, c, 14),
            "vwap": I.vwap(h, lo, c, v, s), "macd": I.macd(c), "bands": I.bollinger(c, 20, 2.0),
            "supertrend": I.supertrend(h, lo, c, 10, 3.0), "adx": I.adx(h, lo, c, 14),
            "warmed_atr": I.warmed(I.atr(h, lo, c, 14), "atr", 14)}


def _same(a, b) -> bool:
    if a is None or b is None:
        return a is None and b is None
    if isinstance(a, (list, tuple)):
        return len(a) == len(b) and all(_same(x, y) for x, y in zip(a, b))
    return abs(float(a) - float(b)) <= 1e-9 * max(1.0, abs(float(a)))


def test_every_indicator_is_a_built_library_mark_with_its_warm_up():
    for mark in ("ema", "sma", "rsi", "atr", "vwap", "macd", "bands", "supertrend", "adx"):
        e = marks.entry(mark)
        assert e["status"] == "built" and e["family"] == "indicator", mark
        assert int(I.settings(mark)["warmup_periods"]) >= 0
    assert I.warm("atr", 14) == 140


def test_known_values():
    h, lo, c = [2.0] * 30, [0.0] * 30, [1.0] * 30
    a = I.atr(h, lo, c, 14)
    assert a[12] is None and a[13] == 2.0 and a[-1] == 2.0  # Wilder, seeded by the first 14 true ranges
    assert I.sma([1, 2, 3, 4, 5], 3) == [None, None, 2.0, 3.0, 4.0]
    b = I.bollinger([5.0] * 25, 20)
    assert b[19] == (5.0, 5.0, 5.0)
    assert I.vwap([10, 20, 30], [10, 20, 30], [10, 20, 30], [1, 1, 1], ["d1", "d1", "d2"]) == [10.0, 15.0, 30.0]
    up = [float(i) for i in range(80)]
    x = I.adx([u + 1 for u in up], [u - 1 for u in up], up, 14)
    assert x[-1][0] > 0 and x[-1][1] == 0 and x[-1][2] == pytest.approx(100.0)  # only up moves
    st = I.supertrend([u + 1 for u in up], [u - 1 for u in up], up, 10, 3)
    assert st[-1][1] == 1 and st[-1][0] < up[-1]
    mc = I.macd(up)
    assert mc[-1][0] > 0 and mc[-1][2] == pytest.approx(mc[-1][0] - mc[-1][1])


@pytest.mark.skipif(shutil.which("php") is None or not (REPO / "vendor" / "autoload.php").exists(), reason="php / vendor missing")
def test_php_mark_math_matches_python():
    h, lo, c, v, s = _series()
    code = (BOOT + "[$h, $l, $c, $v, $s] = json_decode(stream_get_contents(STDIN), true);"
            "$M = App\\Domain\\StrategyCompiler\\Blocks\\MarkMath::class;"
            "echo json_encode(['ema' => $M::ema($c, 20), 'sma' => $M::sma($c, 20), 'rsi' => $M::rsi($c, 14),"
            "'atr' => $M::atr($h, $l, $c, 14), 'vwap' => $M::vwap($h, $l, $c, $v, $s), 'macd' => $M::macd($c),"
            "'bands' => $M::bollinger($c, 20, 2.0), 'supertrend' => $M::supertrend($h, $l, $c, 10, 3.0),"
            "'adx' => $M::adx($h, $l, $c, 14), 'warmed_atr' => $M::warmed($M::atr($h, $l, $c, 14), 'atr', 14)]);")
    got = json.loads(subprocess.run(["php", "-r", code], input=json.dumps([h, lo, c, v, s]), capture_output=True,
                                    text=True, check=True, cwd=REPO).stdout)
    want = _python(h, lo, c, v, s)
    for k, series in want.items():
        assert len(got[k]) == len(series), k
        bad = [i for i, (a, b) in enumerate(zip(series, got[k])) if not _same(a, b)]
        assert not bad, (k, bad[:3], series[bad[0]], got[k][bad[0]])
