"""The coach's shadow week (coach/shadow.py, doc 82 step 6): rows only when a card changes, append-only per market and
day, and the comparison with Telegram and the journal."""
import json

from bots.tradegenome_sentinel.coach import shadow
from bots.tradegenome_sentinel.tests.test_sentinel_coach_card import answer
from bots.tradegenome_sentinel.tests.test_sentinel_coach_answer import CTX, NOW, ema5_ready


def test_rows_only_when_a_card_changes(tmp_path):
    a = answer([ema5_ready()])
    rows, st = shadow.transitions({}, a, NOW)
    assert len(rows) == 1 and rows[0]["state"] == "READY" and rows[0]["first"] and rows[0]["size"] == "0.274"
    assert shadow.transitions(st, a, NOW + 60_000)[0] == []  # same card, nothing recorded
    news = answer([ema5_ready()], CTX | {"news": {"name": "US CPI", "at_ms": NOW + 9 * 60_000}})
    rows, st = shadow.transitions(st, news, NOW + 120_000)
    assert rows[0]["state"] == "STAND_ASIDE" and "US CPI" in rows[0]["reason"] and not rows[0]["first"]
    rows, st2 = shadow.transitions(st, {"error": "boom"}, NOW + 180_000)
    assert rows == [] and st2 == st  # an error is not "gone"
    rows, st = shadow.transitions(st, answer([]), NOW + 240_000)
    assert [(r["stage"], r["engine"]) for r in rows] == [("gone", "ema5")] and st == {}
    shadow.append([{**r, "market": "xau"} for r in rows], tmp_path)
    shadow.append([{"at_ms": NOW, "market": "xau", "stage": "ready", "engine": "ema5", "key": "k"}], tmp_path)
    assert len(shadow.read("xau", 0, 10**15, tmp_path)) == 2
    assert len(list((tmp_path / "xau").glob("*.jsonl"))) == 1


def test_compare_names_each_mismatch_and_each_trade():
    tg = shadow.telegram([
        {"kind": "ema5", "event": "ready", "at_utc": "2026-11-18T10:00:00+00:00", "title": "t"},
        {"kind": "ema5", "event": "heads_up", "at_utc": "2026-11-18T10:00:00+00:00"},
        {"kind": "emabuy", "event": "ready", "at_utc": "2026-11-18T12:00:00+00:00", "title": "t"}], 0, 10**15)
    assert [(m["engine"], m["event"]) for m in tg] == [("ema5", "ready"), ("emabuy", "ready")]
    t10 = tg[0]["at_ms"]
    rows = [{"at_ms": t10 + 60_000, "engine": "ema5", "key": "a", "side": "short", "stage": "ready", "state": "STAND_ASIDE",
             "reason": "today -3.2R · -900 (your daily stop is reached)"},
            {"at_ms": t10 + 3_600_000, "engine": "trend200", "key": "b", "side": "long", "stage": "ready", "state": "READY", "reason": "r"}]
    trades = [{"id": 1, "opened_ms": t10 + 120_000, "direction": "SHORT", "realized_pnl": "-3"},
              {"id": 2, "opened_ms": t10 + 9 * 3_600_000, "direction": "LONG", "realized_pnl": "1"}]
    c = shadow.compare("xau", rows, tg, trades)
    assert [m["engine"] for m in c["missed"]] == ["emabuy"] and [q["engine"] for q in c["quiet"]] == ["trend200"]
    assert c["verdicts"] == {"STAND_ASIDE": 1, "READY": 1} and c["stand_aside_reasons"] == {"today -3.2R · -900": 1}
    assert c["trades"][0]["coach"] == "ema5 ready: STAND_ASIDE (today -3.2R · -900 (your daily stop is reached))"
    assert c["trades"][1]["coach"] == "no setup on the card (off-plan)"


def test_the_viewer_records_each_new_minute_once(monkeypatch):
    import threading
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.viewer import coach_api
    a = answer([ema5_ready()])
    monkeypatch.setattr(coach_api, "_CACHE", {"xau": (29_915_333, a)})
    monkeypatch.setattr(coach_api, "get", lambda *x, **k: a)
    got, stop = [], threading.Event()

    def rec(rows):
        got.extend(rows)
        if len(got) >= 2:
            stop.set()
    threading.Timer(2.0, stop.set).start()  # never hangs the suite
    coach_api.shadow_loop(store.MARKETS["xau"], None, dict, None, stop=stop, every_s=0.01, record=rec)
    assert [r["stage"] for r in got] == ["start", "ready"] and got[1]["at_ms"] == 29_915_333 * 60_000 and json.dumps(got)
