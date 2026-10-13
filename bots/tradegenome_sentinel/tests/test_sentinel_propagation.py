"""Stage 2.1 diagnostic policies on hand-built invalid buckets (no market data, no random data)."""
from datetime import datetime, timedelta

from bots.tradegenome_sentinel.data import propagation as prop
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Timeframe, bucket_open


def utc(*a):
    return datetime(*a, tzinfo=UTC)


GAP = utc(2026, 4, 12, 18, 38)  # Sunday, inside the weekend closure (reopen 22:00 UTC, EDT)


def invalid_for(minute):
    inv = {tf: {bucket_open(minute, tf)} for tf in AGGREGATED}
    inv[Timeframe.M1] = {minute}
    return inv


def sessions(start, end):
    return prop.session_buckets({}, start, end)


def test_policy_a_excludes_until_the_invalid_4h_bucket_leaves_the_16_bar_window():
    inv = invalid_for(GAP)
    # invalid 4H bucket 04-12 16:00; at 04-15 11:57 the last 16 closed buckets are 04-12 16:00 … 04-15 04:00
    assert any(h.tf is Timeframe.H4 for h in prop.policy_a(utc(2026, 4, 15, 11, 57), inv))
    assert prop.policy_a(utc(2026, 4, 15, 12, 0), inv) == []


def test_policy_b_reads_nothing_inside_a_closed_window():
    assert prop.policy_b(utc(2026, 4, 12, 19, 0), invalid_for(GAP)) is None


def test_policy_b_counts_only_the_15m_ema_reach_after_the_reopen():
    inv = invalid_for(GAP)
    hits = prop.policy_b(utc(2026, 4, 12, 22, 0), inv)  # first open-market close: EMA warm-up reaches the gap
    assert [h.tf for h in hits] == [Timeframe.M15]
    assert prop.policy_b(utc(2026, 4, 13, 11, 0), inv)  # L = 07:00, L − 50 × 15 min = 18:30 → touches the bucket
    assert prop.policy_b(utc(2026, 4, 13, 11, 3), inv) == []
    assert prop.policy_b(utc(2026, 4, 14, 9, 0), inv) == []  # where policy A still excludes
    assert prop.policy_a(utc(2026, 4, 14, 9, 0), inv)


def test_policy_b_never_reads_behind_the_session_start():
    inv = invalid_for(utc(2026, 4, 12, 21, 30))  # 30 min before the reopen
    hits = prop.policy_b(utc(2026, 4, 12, 22, 30), inv)
    assert {h.tf for h in hits} == {Timeframe.M3, Timeframe.M5, Timeframe.M15}  # ATR lead-in reaches back
    assert all(h.tf is not Timeframe.M1 for h in hits)  # 1M reads start at the session open


def test_proposal_s_ignores_wholly_closed_buckets_but_not_open_market_ones():
    s = sessions(utc(2026, 4, 9), utc(2026, 4, 20))
    assert prop.policy_s(utc(2026, 4, 13, 9, 0), invalid_for(GAP), s) == []
    open_gap = utc(2026, 4, 14, 10, 7)  # Tuesday, open market
    hits = prop.policy_s(utc(2026, 4, 14, 12, 0), invalid_for(open_gap), s)
    assert {h.tf for h in hits} >= {Timeframe.H1, Timeframe.H4}
    assert all(h.tf is not None for h in hits)


def test_dependency_spans_for_a_weekend_minute():
    spans = prop.dependency_spans(GAP, {})
    h4 = spans["timeframes"]["4H"]
    assert spans["closed_window"] == "weekend"
    assert h4["invalid_bucket_utc"] == utc(2026, 4, 12, 16, 0).isoformat() and h4["bucket_closed_window"] == "weekend"
    assert h4["atr_unavailable_until_utc"] == (utc(2026, 4, 12, 16, 0) + timedelta(hours=64)).isoformat()
    assert h4["first_open_market_bucket_after"] == utc(2026, 4, 12, 20, 0).isoformat()
    m15 = spans["timeframes"]["15M"]
    assert m15["ema5_unavailable_until_utc"] == (utc(2026, 4, 12, 18, 30) + timedelta(minutes=750)).isoformat()


def test_runs_merge_contiguous_instants():
    step = Timeframe.M3.delta
    t = utc(2026, 4, 13, 0, 0)
    assert prop.runs([t, t + step, t + 2 * step, t + 10 * step], step) == [(t, t + 2 * step, 3),
                                                                            (t + 10 * step, t + 10 * step, 1)]


def test_session_buckets_drop_only_wholly_closed_buckets():
    s = sessions(utc(2026, 4, 12, 0), utc(2026, 4, 13, 0))
    assert utc(2026, 4, 12, 16, 0) not in s[Timeframe.H4]
    assert utc(2026, 4, 12, 20, 0) in s[Timeframe.H4]  # holds the 22:00 reopen
    assert aggregate({}, Timeframe.M15).bars == {}
