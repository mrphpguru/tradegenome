"""Doc 18: the Feed Guard keeps the backtest dataset every night by itself (owner 27 Nov 2026)."""
import json
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard.dataset import DatasetKeeper

UTC = timezone.utc
STATUS = {"date": "2026-11-27", "totals": {"chains": {"expected": 1000, "primary": 990}, "bars": {"expected": 500, "primary": 500}},
          "short": [{"type": "chains", "scope": "NIFTY:2026-12-01", "primary": "kotak", "have": 368, "expected": 376,
                     "others": {"fyers": 375}}],
          "equivalence": [{"type": "quotes", "market": "MCX", "provider": "kotak", "proven": True},
                          {"type": "bars", "market": "MCX", "provider": "fyers", "proven": False}]}


def keeper(tmp_path, fail=()):
    sent, ran = [], []

    def run(args, timeout=0):
        ran.append(args[1])
        if args[1] in fail:
            return False, f"{args[1]} broke"
        return True, json.dumps(STATUS) if args[1] == "status" else "{}"
    return DatasetKeeper(sent.append, run=run, state=tmp_path / "k.json"), sent, ran


def test_runs_every_step_once_for_the_previous_weekday_and_sends_one_short_message(tmp_path):
    k, sent, ran = keeper(tmp_path)
    t = datetime(2026, 11, 27, 19, 0, tzinfo=UTC)   # Sat 28 Nov 00:30 IST → Friday 27 Nov
    assert k.due_day(t) == "2026-11-27"
    assert k.run_day("2026-11-27", t) is True
    assert ran == ["settle", "reconcile", "trim", "status"]
    msg = sent[0]
    assert msg.startswith("📚 Backtest data 2026-11-27")
    assert "chains: 99% from the main broker" in msg and "bars: 100%" in msg
    assert "NIFTY:2026-12-01 368/376 (fyers 375)" in msg and "proven same as main: kotak quotes MCX" in msg
    assert k.due_day(t + timedelta(minutes=5)) is None   # done for that day


def test_weekends_and_daytime_are_skipped(tmp_path):
    k, _, _ = keeper(tmp_path)
    assert k.due_day(datetime(2026, 11, 29, 19, 0, tzinfo=UTC)) is None   # Mon 00:30 IST → Sunday
    assert k.due_day(datetime(2026, 11, 27, 6, 0, tzinfo=UTC)) is None    # 11:30 IST


def test_a_failed_step_retries_quietly_then_reports_at_the_last_chance(tmp_path):
    k, sent, ran = keeper(tmp_path, fail=("settle",))
    assert k.run_day("2026-11-27", datetime(2026, 11, 27, 19, 0, tzinfo=UTC)) is False
    assert sent == [] and ran == ["settle"]
    assert k.due_day(datetime(2026, 11, 27, 19, 30, tzinfo=UTC)) == "2026-11-27"
    k.run_day("2026-11-27", datetime(2026, 11, 28, 1, 0, tzinfo=UTC))   # 06:30 IST: last try
    assert "🔴 settle failed: settle broke" in sent[0]
