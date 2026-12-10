import copy
import json
from datetime import timedelta
from decimal import Decimal

from helpers import MINUTE, T0, minute_bar, row

from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.loader import (
    CONFLICTING,
    DUPLICATE,
    INCONSISTENT,
    MALFORMED,
    MISALIGNED,
    MISSING_VOLUME,
    NEGATIVE_VOLUME,
    UNFINISHED,
    load_cache,
    parse_rows,
)


def rows(n, skip=()):
    return [row(minute_bar(i)) for i in range(n) if i not in skip]


def test_clean_rows_become_valid_bars_with_volume():
    s = parse_rows(rows(5), Timeframe.M1)
    assert len(s.bars) == 5 and not s.issues and not s.gaps
    assert s.bars[T0].volume == Decimal("1.001")


def test_missing_bars_are_gaps_not_filled():
    s = parse_rows(rows(10, skip=(3, 6, 7)), Timeframe.M1)
    assert s.gaps == [(T0 + MINUTE * 3, 1), (T0 + MINUTE * 6, 2)]
    assert s.missing() == [T0 + MINUTE * 3, T0 + MINUTE * 6, T0 + MINUTE * 7]
    assert T0 + MINUTE * 3 not in s.bars and len(s.bars) == 7


def test_exact_duplicate_is_dropped_once_and_reported():
    r = rows(3)
    s = parse_rows(r + [dict(r[1])], Timeframe.M1)
    assert len(s.bars) == 3 and s.count(DUPLICATE) == 1 and not s.excluded


def test_conflicting_duplicate_excludes_the_minute_and_is_not_a_gap():
    r = rows(3)
    other = dict(r[1], close=Decimal("999"), high=Decimal("999"))
    s = parse_rows(r + [other], Timeframe.M1)
    assert T0 + MINUTE not in s.bars and s.excluded == {T0 + MINUTE}
    assert s.count(CONFLICTING) == 1 and s.gaps == []


def test_invalid_rows_are_rejected_and_reported():
    good = rows(4)
    bad_ohlc = dict(good[1], low=Decimal("500"))  # low above open/close
    neg_vol = dict(good[2], volume=Decimal("-1"))
    misaligned = dict(good[3], time=good[3]["time"] + 30_000)
    malformed = {"time": "x"}
    no_volume = {k: v for k, v in good[0].items() if k != "volume"}
    s = parse_rows([no_volume, bad_ohlc, neg_vol, misaligned, malformed], Timeframe.M1)
    assert s.count(INCONSISTENT) == 1 and s.count(NEGATIVE_VOLUME) == 1
    assert s.count(MISALIGNED) == 1 and s.count(MALFORMED) == 1 and s.count(MISSING_VOLUME) == 1
    assert list(s.bars) == [T0] and s.bars[T0].volume is None
    assert s.excluded == {T0 + MINUTE, T0 + MINUTE * 2}


def test_misaligned_for_the_timeframe():
    r = [row(minute_bar(i)) for i in range(16)]
    s = parse_rows(r, Timeframe.M15)
    assert list(s.bars) == [T0, T0 + timedelta(minutes=15)] and s.count(MISALIGNED) == 14


def test_bars_still_forming_at_download_are_rejected_at_the_exact_boundary():
    r = rows(3)
    s = parse_rows(r, Timeframe.M1, as_of=T0 + MINUTE * 2)  # bar 1 closes exactly at as_of: kept; bar 2 not
    assert list(s.bars) == [T0, T0 + MINUTE] and s.count(UNFINISHED) == 1


def test_parsing_does_not_mutate_rows():
    r = rows(5)
    before = copy.deepcopy(r)
    parse_rows(r, Timeframe.M1)
    assert r == before


def test_cache_file_decimals_are_exact(tmp_path):
    path = tmp_path / "c.json"
    path.write_text('{"downloaded_at": "2026-03-02T05:30:00+05:30", "rows": [{"time": %d, "open": 4469.4, '
                    '"high": 4470.43, "low": 4469.23, "close": 4470.43, "volume": 0.381}]}'
                    % int(T0.timestamp() * 1000 - 60_000), encoding="utf-8")
    s = load_cache(path, Timeframe.M1)
    [bar] = s.bars.values()
    assert bar.high == Decimal("4470.43") and bar.volume == Decimal("0.381")
    assert str(bar.open) == "4469.4"
    assert json.loads(path.read_text())["rows"][0]["volume"] == 0.381  # file untouched


def test_cache_file_shares_equal_numbers_but_keeps_their_exact_text(tmp_path):
    t = int(T0.timestamp() * 1000) - 120_000
    path = tmp_path / "c.json"
    path.write_text('{"rows": [{"time": %d, "open": 70.0, "high": 70.10, "low": 70.0, "close": 70.1, "volume": 1.5},'
                    ' {"time": %d, "open": 70.1, "high": 70.10, "low": 70.0, "close": 70.0, "volume": 1.5}]}'
                    % (t, t + 60_000), encoding="utf-8")
    a, b = load_cache(path, Timeframe.M1).bars.values()
    assert a.open is a.low is b.low is b.close  # one object for one number text (doc 96 §7)
    assert a.close is b.open and a.volume is b.volume
    assert a.high is b.high and str(a.high) == "70.10" and str(a.close) == "70.1"
    assert a.high is not a.close  # equal value, different text: kept apart
