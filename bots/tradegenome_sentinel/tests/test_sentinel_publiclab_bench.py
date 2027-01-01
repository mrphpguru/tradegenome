"""The backtest queue (doc 113): the test bench's fees, random control, sealed months and second market; the publisher's
tested-only and testing entries (contract v9); the queue check's note to the owner."""
from __future__ import annotations

import json
import types
from pathlib import Path
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.publiclab import publish, queue
from bots.tradegenome_sentinel.strategies import bench, tracker
from bots.tradegenome_sentinel.tests.test_sentinel_publiclab import CFG, DAY, NOW, bars, story

START = tracker.ist_midnight_ms(bench.DATA_FROM)


def minutes(lo, hi, base=100.0):
    """A flat-ish wave: price swings 1 point every 30 minutes."""
    out = {}
    for t in range(lo - lo % 60_000, hi, 60_000):
        p = base + (1.0 if (t // 1_800_000) % 2 else 0.0)
        out[t] = tuple(Decimal(str(v)) for v in (p, p + 0.2, p - 0.2, p))
    return out


def fake_engine(win=True):
    """One trade a day at 10:00 UTC: long 100 -> exit 102 (win) or 99 (stop), stop 99, target 102."""
    def past(mins, since_ms=None, market=None):
        days = sorted({t // DAY for t in mins if t >= since_ms})
        rows = [{"side": "long", "entry_ms": d * DAY + 36_000_000, "exit_ms": d * DAY + 39_600_000, "entry": "100",
                 "stop": "99", "target": "102", "exit": "102" if win else "99", "status": "win" if win else "loss",
                 "net_pts": "999", "skipped": False, "exit_kind": "target" if win else "stop"} for d in days]
        return {"setups": rows}
    return types.SimpleNamespace(past=past)


def st(**kw):
    return {"id": "q1", "engine": "fake", "name": "Queue rule", "version": "0.1", "timeframe": "1M", "request_id": 7,
            "markets": {"xau": {"status": "testing"}}, **kw}


@pytest.fixture
def eng(monkeypatch):
    holder = {"e": fake_engine()}
    monkeypatch.setattr(bench, "engine", lambda name: holder["e"])
    monkeypatch.setattr(tracker, "session", lambda ms: "London")
    return holder


def run_bench(second=None, runs=50):
    return bench.bench(st(), "xau", second, now_ms=START + 120 * DAY, minutes_of=lambda mk, lo, hi: minutes(lo, hi), runs=runs)


def test_bench_prices_every_trade_with_its_own_fees_not_the_engines(eng, monkeypatch):
    from bots.tradegenome_sentinel.strategies import costs
    real = run_bench()["trades"][0]  # cost-1 default (owner 1 Jan 2027): fees + half spread + slippage by order type
    fills = costs.trade_pts("xau", 100, 102, None, real["exit_kind"], real["entry_ms"], real["exit_ms"], minutes(real["entry_ms"], real["exit_ms"] + 60_000), 0.0)
    assert float(real["net_pts"]) == pytest.approx(2 - bench.FEE["xau"] * (100 + 102) - fills, abs=1e-4) and fills > 0
    monkeypatch.setattr(costs, "model", lambda: "simple")
    r = run_bench()
    t = r["trades"][0]
    fee = bench.FEE["xau"] * (100 + 102) + bench.SLIP * 100
    assert float(t["net_pts"]) == pytest.approx(2 - fee, abs=1e-4) and t["r"] == pytest.approx(2 - fee, abs=1e-4)
    assert t["ses"] == "London" and t["status"] == "win"
    assert all(x["exit_ms"] < r["cut"] for x in r["trades"])


def test_bench_seals_the_last_two_months_and_splits_by_month_and_session(eng):
    r = run_bench()
    test = r["test"]
    assert test["sealed_from_ms"] == r["cut"] - 61 * DAY
    assert test["sealed"]["trades"] == sum(1 for t in r["trades"] if t["entry_ms"] >= test["sealed_from_ms"]) > 0
    assert sum(m["trades"] for m in test["by_month"]) == len(r["trades"]) and test["by_session"][0]["label"] == "London"
    assert test["random_runs"] == 50 and test["request"] == {"id": 7}


def test_every_test_run_on_one_ist_day_covers_the_same_whole_days(eng):
    ist = lambda text: tracker.ist_midnight_ms(text)  # noqa: E731
    runs = [bench.windows(ist(f"2026-12-26 {c}")) for c in ("00:00", "11:31", "16:36", "23:59")]
    assert all(w == runs[0] for w in runs)
    assert runs[0]["cut"] == ist("2026-12-25") and runs[0]["sealed_from"] == ist("2026-10-25")
    assert bench.windows(ist("2026-12-27"))["cut"] == ist("2026-12-26")
    full = [bench.bench(st(), "xau", None, now_ms=START + 120 * DAY + h * 3_600_000, runs=5,
                        minutes_of=lambda mk, lo, hi: minutes(lo, hi)) for h in (1, 9)]
    assert full[0]["cut"] == full[1]["cut"] == bench.windows(START + 120 * DAY + 3_600_000)["cut"] and full[0]["trades"] == full[1]["trades"]


def test_random_control_and_verdicts(eng):
    r = run_bench()
    assert r["test"]["random_beaten_pct"] == 100.0 and r["verdict"] == "held_up"
    eng["e"] = fake_engine(win=False)
    r = run_bench(second="xag")
    assert r["verdict"] == "did_not_hold_up" and r["test"]["second_market"]["market"] == "xag"
    assert bench.verdict({"trades": 9, "net_r": 5}, {"net_r": 1}, 97, {"market_name": "Silver", "net_r": -2})[0] == "only_in"
    assert bench.verdict({"trades": 9, "net_r": 5}, {"net_r": -1}, 97, None)[0] == "mixed"


def test_random_runs_use_the_same_stop_and_target_in_r(monkeypatch):
    from bots.tradegenome_sentinel.strategies import costs
    mins = minutes(0, 3 * DAY)
    t = {"risk_pts": "1", "entry": "100", "target": "102", "entry_ms": 0, "exit_ms": 3_600_000}
    real = bench.random_runs([t], mins, "xau", runs=200)  # cost-1: the random runs pay the rule's real costs too
    monkeypatch.setattr(costs, "model", lambda: "simple")
    rr = bench.random_runs([t], mins, "xau", runs=200)
    assert len(rr) == 200 and max(rr) <= 2 and min(rr) >= -1.03  # each run: at most the 2R target, at worst the 1R stop + fees (0.02R here)
    assert sum(real) < sum(rr), "spread and slippage cost the random runs something"


def test_bench_writes_once_per_version_and_lists_what_is_due(eng, tmp_path):
    r = run_bench()
    s = st()
    assert bench.due({"strategies": [s]}, tmp_path) == [(s, "xau")]
    p = bench.write(s, "xau", r, tmp_path)
    b = json.loads(p.read_text())
    assert b["version"] == "0.1" and b["baseline"]["format"] == "tg-sentinel-baseline/1" and b["public"]["verdict"] == "held_up"
    assert bench.due({"strategies": [s]}, tmp_path) == [] and bench.done(s, "xau", tmp_path)


def _sheet(tmp_path, monkeypatch, sid):
    d = tmp_path / "rules"
    d.mkdir(exist_ok=True)
    (d / f"{sid}.json").write_text(json.dumps({"id": sid, "version": "0.1", "rules": [
        {"part": p, "title": p.title(), "text": f"The {p} of the queue rule."} for p in publish.NEEDED_PARTS]}))
    monkeypatch.setattr(publish, "RULES", d)


def test_publisher_tested_only_and_testing_entries(eng, tmp_path, monkeypatch):
    _sheet(tmp_path, monkeypatch, "q1")
    _sheet(tmp_path, monkeypatch, "q2")
    r = run_bench()
    bench_dir = tmp_path / "bench"
    bench.write(st(), "xau", r, bench_dir)
    monkeypatch.setattr(publish, "BENCH", bench_dir)
    reg = {"strategies": [st(), st(id="q2", name="Queued rule", request_id=8)]}
    out = tmp_path / "pub"
    res = publish.build(now_ms=START + 121 * DAY, out=out, cfg=CFG, conn=object(), answers=lambda *a: None,
                        get_story=story, get_bars=bars, registry=reg, get_bias=lambda *a: {})
    assert sorted(res["written"]) == ["q1__xau", "q2__xau"], res["refused"]
    d = json.loads((out / "strategy/q1__xau.json").read_text())
    assert d["v"] == 9 and d["status"] == "tested" and d["on_paper"] is False
    assert d["paper"] == {"stats": d["paper"]["stats"], "since_ms": None, "shown_until_ms": None, "trades": [], "what_if": None}
    assert d["paper"]["stats"]["trades"] == 0 and d["verdict"]["code"] == "held_up" and d["verdict"]["basis"].startswith("net after fees")
    assert d["test"]["sealed"]["trades"] > 0 and d["random_beaten_pct"] == d["test"]["random_beaten_pct"]
    assert d["tag"]["label"].startswith("Backtest · data to ") and d["tag"]["lag_days"] == 1
    assert d["backtest"]["trades"] == len(r["trades"]) and all(t["replay"] is None for t in d["backtest_trades"])
    q = json.loads((out / "strategy/q2__xau.json").read_text())
    assert q["status"] == "testing" and q["backtest"] is None and q["paper"] is None and q["verdict"] is None
    assert q["rules"] and q["test"] == {"request": {"id": 8}} and q["tag"]["label"] == "Backtest · education only"
    idx = json.loads((out / "index.json").read_text())
    rows = {s["id"]: s for s in idx["strategies"]}
    assert idx["v"] == 9 and rows["q1"]["on_paper"] is False and rows["q2"]["status"] == "testing" and rows["q2"]["paper"] is None


def test_queue_note_says_only_what_is_new(tmp_path, eng):
    r = run_bench()
    bench_dir = tmp_path / "bench"
    bench.write(st(), "xau", r, bench_dir)
    reg = {"strategies": [st()]}
    rows = [{"id": 6, "status": "queued", "votes": 1, "strategy_key": None, "url": "https://youtu.be/x"},
            {"id": 7, "status": "testing", "votes": 3, "strategy_key": None, "url": "https://youtu.be/y"},
            {"id": 9, "status": "testing", "votes": 0, "strategy_key": None, "url": "https://youtu.be/z"}]
    sent = []
    call = lambda tok, method, params, photo=None: sent.append(params) or {"ok": True}  # noqa: E731
    monkeypatch_tok = (queue.channel.token, queue.channel.owner_chat)
    queue.channel.token, queue.channel.owner_chat = (lambda: "t"), (lambda: "42")
    try:
        state = tmp_path / "q.json"
        a = queue.check(rows=rows, registry=reg, bench_dir=bench_dir, state_path=state, call=call, drafts_dir=tmp_path / 'd', make_drafts=lambda *a: None)
        assert a["sent"] and len(a["lines"]) == 3 and sent[0]["chat_id"] == "42"
        text = sent[0]["text"]
        assert "New request #6 (1 vote)" in text and "Request #7 is tested: ✅ Held up" in text and "#9 is marked testing and is ready for rules" in text
        assert queue.check(rows=rows, registry=reg, bench_dir=bench_dir, state_path=state, call=call, drafts_dir=tmp_path / 'd',
                           make_drafts=lambda *a: None)["lines"] == []
    finally:
        queue.channel.token, queue.channel.owner_chat = monkeypatch_tok


def _day_minutes(bars15, start_ms):
    """1-minute candles from 15M (o, h, l, c): a straight path from open to close, the high touched at minute 5, the
    low at minute 10."""
    out = {}
    for k, (o, h, lo, c) in enumerate(bars15):
        for m in range(15):
            a = o + (c - o) * m / 15
            b = o + (c - o) * (m + 1) / 15
            hi_, lo_ = max(a, b), min(a, b)
            if m == 5:
                hi_ = h
            if m == 10:
                lo_ = lo
            out[start_ms + (k * 15 + m) * 60_000] = tuple(Decimal(str(round(v, 4))) for v in (a, hi_, lo_, b))
    return out


def test_london_pullback_reads_the_trend_pullback_and_15m_30m_confirmation():
    from bots.tradegenome_sentinel.strategies.lab import londonpb
    highs = [10, 11, 10, 9.5, 10.2, 9.4, 9, 9.6, 8.8, 8.5, 9.0, 8.2, 8, 8.4, 7.8, 7.6]
    asia = [(highs[0] - 0.5 if i == 0 else highs[i - 1] - 0.5, h, h - 1, h - 0.6) for i, h in enumerate(highs)]
    asia[0] = (10, 10, 9, 9.4)
    pull = [(7.0, 8.0, 6.9, 7.8), (7.8, 7.95, 7.5, 7.9), (7.9, 7.95, 7.6, 7.85), (7.85, 7.95, 7.7, 8.0)]
    london = [(8.0, 8.05, 7.7, 7.8), (7.8, 7.9, 7.5, 7.6), (7.6, 7.65, 7.0, 7.05), (7.05, 7.1, 6.9, 7.0),
              (7.0, 7.1, 6.9, 7.0), (7.0, 7.1, 6.9, 7.0), (7.0, 7.1, 6.9, 7.0), (7.0, 7.1, 6.9, 7.0)]
    t3 = londonpb.at(londonpb.date(2026, 1, 5), "03:00")  # a Monday, London = UTC in winter
    mins = _day_minutes(asia + pull + london, t3)
    assert londonpb.trend([tuple(map(float, b)) for b in asia]) == -1
    rows = londonpb.past(mins, since_ms=t3 - 3_600_000)["setups"]
    assert len(rows) == 1
    t = rows[0]
    assert t["side"] == "short" and float(t["entry"]) == 7.5 and float(t["stop"]) == 7.9 and float(t["target"]) == pytest.approx(7.1)
    assert t["exit_kind"] == "target" and t["conf_ms"] == londonpb.at(londonpb.date(2026, 1, 5), "08:30")
    far = londonpb.past(mins, since_ms=t3 - 3_600_000, s={"target": "far"})["setups"]
    assert far == [] or float(far[0]["target"]) < 7.5  # the Asia low as target (6.6): below the entry
    flat = _day_minutes([(10, 10.2, 9.8, 10)] * 24, t3)
    assert londonpb.past(flat, since_ms=t3 - 3_600_000)["setups"] == []  # a range day: no trade


SAMPLE_IR = json.loads((Path(__file__).resolve().parents[3] / "contracts/samples/strategy_ir_v1_london_pullback.json").read_text())


def _gemini(k, url, model=None):
    return {"title": "London entry", "creator": "Someone", "summary": "Trade the London open after a pullback.",
            "ir": json.loads(json.dumps(SAMPLE_IR)),
            "choices": [{"at": "setup[0].window.from", "question": "When does the Asia trend window start?", "options": ["03:00", "00:00"]},
                        {"at": "x", "question": "bad", "options": ["only one"]}],
            "marks": {"entry": "7:25"}, "not_fitting": []}


def test_gemini_drafts_are_rule_draft_v1_imported_once_within_the_daily_cap(tmp_path):
    from bots.tradegenome_sentinel.publiclab import draft
    assert draft.youtube_id("https://youtu.be/ci24AdpcRaA") == "ci24AdpcRaA"
    assert draft.youtube_id("https://www.youtube.com/watch?v=ci24AdpcRaA&t=3") == "ci24AdpcRaA"
    assert draft.youtube_id("https://example.com/x") is None
    assert "structure_shift" in draft.prompt() and '"key": "london-pullback"' in draft.prompt()
    said = draft.prompt()  # trend lines and checks (PA-10): the blocks, how to use them, and the braces of the format intact
    assert '"trend_line":' in said and '"trend_line_side":' in said and '"ways": [{"side": "long" | "short" | "any", "all": [{"block"' in said
    asked, imported = [], []

    def call(k, url, model=None):
        asked.append(url)
        return _gemini(k, url, model)

    def importer(path):
        imported.append(path)
        return [{"draft_id": 100 + len(imported), "status": "pending", "errors": [], "not_fitting": []}]
    rows = [{"id": i, "status": "queued", "url": f"https://youtu.be/abcdefghij{i}"} for i in range(1, 8)]
    rows.append({"id": 20, "status": "queued", "url": "https://example.com/post"})
    r = draft.run(rows, tmp_path, now_ms=NOW, call=call, api_key="k", cap=5, importer=importer)
    assert r["made"] == [1, 2, 3, 4, 5] and len(asked) == 5 and len(imported) == 5
    assert draft.run(rows, tmp_path, now_ms=NOW, call=call, api_key="k", cap=5, importer=importer)["made"] == []
    assert draft.run(rows, tmp_path, now_ms=NOW + DAY, call=call, api_key="k", cap=5, importer=importer)["made"] == [6, 7]
    b = json.loads(draft.path_of(1, tmp_path).read_text())
    assert b["draft_version"] == 1 and b["request_id"] == 1 and b["ir"]["key"] == "london-pullback"
    assert len(b["choices"]) == 1 and b["marks"] == {"entry": "7:25"} and b["not_fitting"] == []
    s = draft.summary(1, tmp_path)
    assert "request #1" in s and "trend → pullback → candle" in s and "Approve to test it" in s
    kb = draft.buttons(1, tmp_path, base="https://host")
    assert kb["inline_keyboard"][0][0]["callback_data"] == "dr:ok:101"
    assert kb["inline_keyboard"][1][0]["url"] == "https://host/admin/system/lab-requests?draft=101"
    assert draft.decide(101, True, runner=lambda *a: [{"draft_id": 101, "status": "approved", "version_id": 7}]).startswith("Approved: rule version 7")
    assert "needs a person" in draft.decide(101, False, runner=lambda *a: [{"draft_id": 101, "status": "needs_person"}])


def test_queue_sends_each_new_draft_with_its_buttons_once(tmp_path):
    from bots.tradegenome_sentinel.publiclab import draft
    rows = [{"id": 3, "status": "queued", "votes": 0, "strategy_key": None, "url": "https://youtu.be/abcdefghij3"}]
    make = lambda rows_, d: draft.run(rows_, d, now_ms=NOW, api_key="k", call=_gemini,  # noqa: E731
                                      importer=lambda p: [{"draft_id": 9, "status": "needs_person", "errors": ["no stop"], "not_fitting": []}])
    sent = []
    call = lambda tok, method, params, photo=None: sent.append(params) or {"ok": True}  # noqa: E731
    old = (queue.channel.token, queue.channel.owner_chat)
    queue.channel.token, queue.channel.owner_chat = (lambda: "t"), (lambda: "42")
    try:
        a = queue.check(rows=rows, registry={"strategies": []}, bench_dir=tmp_path / "b", state_path=tmp_path / "q.json", call=call,
                        drafts_dir=tmp_path / "d", make_drafts=make)
        assert a["sent"] and len(sent) == 2  # the queue note + the draft card
        card = sent[1]
        assert "Draft rules for request #3" in card["text"] and "Needs a person: no stop" in card["text"]
        kb = json.loads(card["reply_markup"])["inline_keyboard"]
        assert [b["callback_data"] for b in kb[0]] == ["dr:np:9"]  # no Approve on a draft that needs a person
        again = queue.check(rows=rows, registry={"strategies": []}, bench_dir=tmp_path / "b", state_path=tmp_path / "q.json", call=call,
                            drafts_dir=tmp_path / "d", make_drafts=make)
        assert again["lines"] == []
    finally:
        queue.channel.token, queue.channel.owner_chat = old


def test_the_owners_draft_tap_runs_lab_draft_decide(monkeypatch):
    from bots.tradegenome_sentinel.publiclab import channel
    got = []
    monkeypatch.setattr(channel, "decide_runner", lambda *a: got.append(a) or [{"draft_id": 5, "status": "approved", "version_id": 12}])
    calls = []

    def call(tok, method, params, photo=None):
        calls.append((method, params))
        if method == "getUpdates":
            return {"result": [{"update_id": 1, "callback_query": {"id": "c", "from": {"id": 42}, "data": "dr:ok:5"}},
                               {"update_id": 2, "callback_query": {"id": "d", "from": {"id": 99}, "data": "dr:ok:5"}}]}
        return {"ok": True}
    st = {"offset": 0, "pending": {}, "done": []}
    out = channel.approvals(st, "t", "42", {"telegram": "@x"}, call=call)
    assert got == [("lab:draft-decide", "5", "approve", "--note=from Telegram")] and len(out) == 1  # a stranger's tap ignored
    assert st["offset"] == 3 and any(m == "sendMessage" and "rule version 12" in p["text"] for m, p in calls)


def test_approved_rule_versions_join_the_bench_and_the_publisher(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.strategies import ir_eval
    exp = {"version_id": 12, "version_number": 1, "ir_hash": "h1", "request_id": 4, "draft_id": 5, "approved_at": "2026-12-14T03:00:00+05:30",
           "ir": json.loads(json.dumps(SAMPLE_IR)) | {"key": "ldn-ir"}}
    (tmp_path / "ldn-ir.v12.json").write_text(json.dumps(exp))
    old = json.loads(json.dumps(exp)) | {"version_id": 11}
    (tmp_path / "ldn-ir.v11.json").write_text(json.dumps(old))
    e = ir_eval.registry_entries(tmp_path)
    assert len(e) == 1 and e[0]["engine"] == "ir:12" and e[0]["markets"]["xau"]["bench"]["second"] == "xag"
    assert e[0]["markets"]["xau"]["request_id"] == 4 and e[0]["ir_hash"] == "h1"
    assert ir_eval.registry_entries(tmp_path, taken={"ldn-ir"}) == []
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    assert [s["id"] for s, _ in bench.due(bench.with_ir({"strategies": []}), tmp_path / "bench")] == ["ldn-ir"]
    rules, why = publish.rule_sheet(e[0], "xau")
    assert rules is None and "plain-words sheet" in why
    exp["sheet"] = {"idea": "The idea.", "rules": [{"part": p, "title": p, "text": f"The {p}."} for p in publish.NEEDED_PARTS if p != "costs"]
                    + [{"part": "costs", "title": "Costs", "text": "A fee of {fee_pct} % a side plus {slip_pct} % slippage."}]}
    (tmp_path / "ldn-ir.v12.json").write_text(json.dumps(exp))
    e = ir_eval.registry_entries(tmp_path)
    assert e[0]["sheet"]["values"]["xag"] == {"fee_pct": "0.0118", "slip_pct": "0.002"}
    rules, why = publish.rule_sheet(e[0], "xau")
    assert why is None and rules[-1]["text"] == "A fee of 0.01 % a side plus 0.002 % slippage."


def _random_minutes(days=40, seed=3):
    """A random walk of 1-minute candles over weekdays, enough for the London pullback to trade some days."""
    import random as _r
    rng = _r.Random(seed)
    t0 = tracker.ist_midnight_ms("2026-01-05")
    out, p = {}, 100.0
    for k in range(days * 1440):
        t = t0 + k * 60_000
        o = p
        p = max(1.0, p + rng.gauss(0, 0.12))
        h, lo = max(o, p) + abs(rng.gauss(0, 0.05)), min(o, p) - abs(rng.gauss(0, 0.05))
        out[t] = tuple(Decimal(str(round(v, 3))) for v in (o, h, lo, p))
    return out, t0


def test_ir_sample_matches_the_hand_coded_london_pullback_trade_for_trade():
    from bots.tradegenome_sentinel.strategies import ir_eval
    from bots.tradegenome_sentinel.strategies.lab import londonpb
    ir = json.loads((Path(__file__).resolve().parents[3] / "contracts/samples/strategy_ir_v1_london_pullback.json").read_text())
    assert ir_eval.coverage(ir) == []
    total = 0
    for seed in (1, 2, 3, 4):
        mins, t0 = _random_minutes(seed=seed)
        a = londonpb.past(mins, since_ms=t0)["setups"]
        b = ir_eval.past_ir(ir, mins, since_ms=t0)["setups"]
        assert a == b, seed
        total += len(a)
    assert total > 0
    var = ir_eval.past_ir(ir, mins, since_ms=t0, s={"target.params": {"kind": "level", "level": "t.far"}})["setups"]
    ref = londonpb.past(mins, since_ms=t0, s={"target": "far"})["setups"]
    assert var == ref


def test_ir_coverage_names_what_it_cannot_run():
    from bots.tradegenome_sentinel.strategies import ir_eval
    ir = {"setup": [{"id": "a", "block": "vwap"}], "entry": {"block": "order"}, "stop": {"block": "stop"},
          "target": {"block": "target"}, "exit": [{"block": "at_close"}]}
    bad = ir_eval.coverage(ir)
    assert "setup block 'vwap'" in bad and "exit block 'at_close'" in bad
    with pytest.raises(ir_eval.NeedsPerson):
        ir_eval.past_ir(ir, {1: (1, 1, 1, 1)})


def test_the_owners_own_video_is_drafted_imported_and_sent_now(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.publiclab import draft
    monkeypatch.setattr(draft, "key", lambda: "k")  # the key file (not the api_key argument): the path the command takes
    sent = []
    r = draft.own("https://youtu.be/CIjoIQwEbXE?si=x", tmp_path, now_ms=NOW, call=_gemini,
                  importer=lambda p: [{"draft_id": 33, "status": "pending", "errors": [], "not_fitting": []}],
                  send=lambda t, kb: sent.append((t, kb)) or {"ok": True})
    assert r["ok"] and r["draft_id"] == 33 and r["telegram"] and (tmp_path / "own-CIjoIQwEbXE.json").is_file()
    b = json.loads((tmp_path / "own-CIjoIQwEbXE.json").read_text())
    assert isinstance(b["raw"], str) and json.loads(b["raw"])["summary"]  # Gemini's own answer kept for the page
    assert b["request_id"] is None and b["url"] == "https://www.youtube.com/watch?v=CIjoIQwEbXE"
    assert "your video" in sent[0][0] and sent[0][1]["inline_keyboard"][0][0]["callback_data"] == "dr:ok:33"
    assert draft.own("https://example.com", tmp_path)["ok"] is False


def test_a_draft_keeps_our_link_and_reads_one_string_as_one_sentence():
    from bots.tradegenome_sentinel.publiclab import draft
    ans = {"title": "T", "creator": "C", "ir": {"source": {"url": "https://youtu.be/otherVideo1"}}, "not_fitting": "Filter on a bald candle"}
    d = draft.to_draft(ans, None, "https://www.youtube.com/watch?v=CIjoIQwEbXE", "m", NOW)
    assert d["ir"]["source"] == {"url": "https://www.youtube.com/watch?v=CIjoIQwEbXE", "creator": "C", "title": "T"}
    assert d["not_fitting"] == ["Filter on a bald candle"]


def _export(tmp_path, vid=21, key="ldn-ir"):
    exp = {"version_id": vid, "version_number": 1, "ir_hash": "h21", "request_id": None, "draft_id": 9,
           "approved_at": "2026-12-14T08:00:00+05:30", "ir": json.loads(json.dumps(SAMPLE_IR)) | {"key": key}}
    p = tmp_path / f"{key}.v{vid}.json"
    p.write_text(json.dumps(exp))
    return p


def test_test_now_explore_ends_where_the_sealed_months_begin_and_has_no_verdict(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.publiclab import testruns
    from bots.tradegenome_sentinel.strategies import ir_eval
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    monkeypatch.setattr(tracker, "session", lambda ms: "London")
    p = _export(tmp_path)
    now = START + 200 * DAY
    run = {"id": 5, "version_id": 21, "ir_hash": "h21", "ir_file": str(p), "market": "xau", "second_market": "xag",
           "kind": "explore", "period": "3m", "from": None, "to": None}
    mins, _ = _random_minutes(days=200, seed=5)
    r = testruns.result_of(run, minutes_of=lambda mk, lo, hi: {t: v for t, v in mins.items() if lo <= t < hi}, now_ms=now)
    w = bench.windows(now)
    assert r["to_ms"] == w["sealed_from"] and r["from_ms"] == w["sealed_from"] - 91 * DAY
    assert r["verdict"] is None and r["sealed"] is None and isinstance(r["trades"], int) and "net_r" in r
    assert len(r["trade_list"]) == r["trades"] and all({"entry_ms", "conf_ms", "r", "ses", "exit_kind"} <= set(t) for t in r["trade_list"])


def test_a_single_change_is_tested_from_the_rule_handed_in_without_random_runs(tmp_path, monkeypatch):
    """Mockup 128: a check's rule is in no export folder, so it can't be mistaken for the version it belongs to."""
    from bots.tradegenome_sentinel.publiclab import testruns
    from bots.tradegenome_sentinel.strategies import ir_eval
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    monkeypatch.setattr(tracker, "session", lambda ms: "London")
    now = START + 200 * DAY
    mins, _ = _random_minutes(days=200, seed=5)
    of = lambda mk, lo, hi: {t: v for t, v in mins.items() if lo <= t < hi}
    p = _export(tmp_path)
    whole = {"market": "xau", "period": "all", "from": None, "to": None}
    base = testruns.result_of({"id": 5, "ir_file": str(p), "kind": "explore", **whole}, minutes_of=of, now_ms=now)
    ir = json.loads(p.read_text())["ir"]
    ir["days"] = ["mon"]
    f = tmp_path / "changes" / "run-6.json"
    f.parent.mkdir()
    f.write_text(json.dumps({"check": True, "version_id": 21, "ir": ir}))
    monkeypatch.setattr(bench, "random_runs", lambda ts, m, mk, runs, **k: [] if runs == 0 else (_ for _ in ()).throw(AssertionError("random runs")))
    r = testruns.result_of({"id": 6, "ir_file": str(f), "kind": "change", **whole}, minutes_of=of, now_ms=now)
    assert 0 < r["trades"] < base["trades"] and (r["from_ms"], r["to_ms"]) == (base["from_ms"], base["to_ms"]) and r["verdict"] is None
    mondays = [t["entry_ms"] for t in base["trade_list"] if (t["entry_ms"] // DAY + 3) % 7 == 0]
    assert [t["entry_ms"] for t in r["trade_list"]] == mondays


def test_test_now_official_reports_the_stored_result_and_never_looks_at_the_sealed_months_twice(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.publiclab import testruns
    from bots.tradegenome_sentinel.strategies import ir_eval
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    p = _export(tmp_path)
    st = ir_eval.entry_of(json.loads(p.read_text()))
    bdir = tmp_path / "bench"
    bdir.mkdir()
    (bdir / "ldn-ir__xau.json").write_text(json.dumps({"version": "ir21", "ir_hash": "h21", "engine": ir_eval.ENGINE_VERSION, "baseline": {"stats": {"trades": 24, "net_r": -7.68, "win_pct": 37.5}},
        "public": {"verdict": "did_not_hold_up", "verdict_basis": "b", "random_beaten_pct": 8.7,
                   "test": {"from_ms": 1, "to_ms": 2, "sealed": {"trades": 4, "net_r": -4.0}, "second_market": {"market": "xag", "market_name": "Silver", "trades": 25, "net_r": -0.52}}}}))
    monkeypatch.setattr(bench, "bench", lambda *a, **k: (_ for _ in ()).throw(AssertionError("benched again")))
    run = {"id": 6, "ir_file": str(p), "market": "xau", "second_market": "xag", "kind": "official", "period": "all"}
    r = testruns.result_of(run, bench_dir=bdir)
    assert r == {"trades": 24, "net_r": -7.68, "win_pct": 37.5, "random_beaten_pct": 8.7, "sealed": {"trades": 4, "net_r": -4.0},
                 "second_market": {"market": "xag", "trades": 25, "net_r": -0.52}, "verdict": "did_not_hold_up",
                 "verdict_basis": "b", "from_ms": 1, "to_ms": 2, "trade_list": [], "short_history": [], "funnel": None, "engine": ir_eval.ENGINE_VERSION}
    assert st["version"] == "ir21"
    old = json.loads((bdir / "ldn-ir__xau.json").read_text())
    old.pop("engine")  # made by engine 1: the fixed engine tests it once more
    (bdir / "ldn-ir__xau.json").write_text(json.dumps(old))
    assert not bench.done(st, "xau", bdir)


def test_test_now_tick_starts_each_run_in_its_own_process_and_reports_back(tmp_path):
    from bots.tradegenome_sentinel.publiclab import testruns
    calls = []

    def runner(*a):
        calls.append(a)
        if a[0] == "due":
            return [[{"id": 7, "ir_file": "x", "market": "xau", "kind": "explore", "period": "3m"},
                     {"id": 8, "ir_file": "y", "market": "xau", "kind": "explore", "period": "6m"}]]
        return [{"run_id": int(a[1]), "status": "running" if a[0] == "start" else "done"}]

    class P:
        def poll(self):
            return None
    watched = []
    testruns.CHILDREN.clear()
    assert testruns.tick(runner, spawn=lambda r: P(), watch=watched.append) == [7]  # one at a time; the second starts when it ends
    assert len(watched) == 1
    assert ("start", "7") in calls and ("start", "8") not in calls
    testruns.CHILDREN.clear()
    out = testruns.child({"id": 9, "ir_file": str(tmp_path / "missing.json"), "market": "xau", "kind": "official"}, runner)
    assert calls[-1][0] == "fail" and calls[-1][1] == "9" and out["run_id"] == 9


def test_a_test_run_is_capped_in_memory_and_time_and_never_left_running():
    from bots.tradegenome_sentinel.publiclab import testruns
    calls = []

    def runner(*a):
        calls.append(a)
        return [[]] if a[0] == "due" else [{"run_id": int(a[1]) if a[1].isdigit() else 0, "status": "failed"}]

    def big(*a, **k):
        raise MemoryError
    import bots.tradegenome_sentinel.publiclab.testruns as tr
    orig = tr.result_of
    tr.result_of = big
    try:
        testruns.child({"id": 15}, runner, cap=lambda: calls.append(("cap",)))
    finally:
        tr.result_of = orig
    assert calls[0] == ("cap",) and calls[1][:2] == ("fail", "15") and "more than 2,500 MB" in calls[1][2]

    class Slow:  # still running after MAX_MINUTES: stopped and failed
        returncode = None
        run_id, started = 16, 0.0
        killed = False

        def poll(self):
            return -9 if self.killed else None

        def kill(self):
            self.killed = True

        def wait(self):
            return -9

    class Died:  # ended without a word (killed by hand or by the kernel): failed
        returncode, run_id, started = -9, 17, 0.0

        def poll(self):
            return -9
    calls.clear()
    slow = Slow()
    testruns.CHILDREN[:] = [slow, Died()]
    testruns.tick(runner, now=lambda: testruns.MAX_MINUTES * 60 + 1.0)
    assert slow.killed and testruns.CHILDREN == []
    assert ("fail", "16", f"Stopped: this test ran longer than {testruns.MAX_MINUTES} minutes.") in calls
    assert any(c[:2] == ("fail", "17") for c in calls)
    assert ("stale", str(testruns.STALE_MINUTES)) in calls  # a 'running' row with no child (row 15 on 22 Dec) is failed


def test_an_approved_ir_with_the_hand_coded_rule_reports_the_hand_coded_result(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.publiclab import testruns
    from bots.tradegenome_sentinel.strategies import ir_eval
    assert tracker.find("london-pullback")["ir_equivalent"] == "contracts/samples/strategy_ir_v1_london_pullback.json"
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    p = _export(tmp_path, vid=31, key="london-pullback")
    bdir = tmp_path / "bench"
    bdir.mkdir()
    (bdir / "london-pullback__xau.json").write_text(json.dumps({"version": "0.1", "baseline": {"stats": {"trades": 24, "net_r": -7.68, "win_pct": 37.5}},
        "public": {"verdict": "did_not_hold_up", "verdict_basis": "b", "random_beaten_pct": 8.7, "test": {"from_ms": 1, "to_ms": 2,
                   "sealed": {"trades": 4, "net_r": -4.0}, "second_market": None}}}))
    monkeypatch.setattr(bench, "bench", lambda *a, **k: (_ for _ in ()).throw(AssertionError("sealed months looked at again")))
    run = {"id": 1, "ir_file": str(p), "market": "xau", "second_market": "xag", "kind": "official", "period": "all"}
    r = testruns.result_of(run, bench_dir=bdir)
    assert r["trades"] == 24 and r["verdict"] == "did_not_hold_up"
    exp = json.loads(p.read_text())
    exp["ir"]["target"]["params"]["r"] = 2  # a changed rule is a different strategy: no reuse
    p.write_text(json.dumps(exp))
    with pytest.raises(AssertionError, match="sealed months"):
        testruns.result_of(run, bench_dir=bdir)


def test_live_mode_keeps_an_order_waiting_and_a_trade_open_until_their_minutes_come():
    from bots.tradegenome_sentinel.strategies import ir_eval
    mins, t0 = _random_minutes(seed=3)
    done = ir_eval.past_ir(SAMPLE_IR, mins, since_ms=t0)["setups"]
    x = done[0]
    cut_open = {t: v for t, v in mins.items() if t <= x["entry_ms"]}  # data ends at the fill minute
    live = ir_eval.past_ir(SAMPLE_IR, cut_open, since_ms=t0, live=True)["setups"]
    assert live[-1]["status"] == "open" and live[-1]["entry_ms"] == x["entry_ms"] and live[-1]["exit"] is None
    cut_wait = {t: v for t, v in mins.items() if t < x["conf_ms"]+ 60_000 and t < x["entry_ms"]}
    if x["entry_ms"] > x["conf_ms"]:  # the order had to wait at least a minute
        w = ir_eval.past_ir(SAMPLE_IR, cut_wait, since_ms=t0, live=True)["setups"]
        assert w[-1]["status"] == "pending" and w[-1]["conf_ms"] == x["conf_ms"] and w[-1]["entry"]
    again = ir_eval.past_ir(SAMPLE_IR, mins, since_ms=t0, live=True)["setups"]
    assert [y for y in again if y["status"] in ("win", "loss")][: len(done) - 1] == done[: len(done) - 1]


def test_paper_cards_go_once_per_step_and_the_record_has_fees(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.alerts import irpaper
    monkeypatch.setattr(tracker, "session", lambda ms: "London")
    p = _export(tmp_path, vid=41)
    mins, t0 = _random_minutes(seed=3)
    row = {"version_id": 41, "ir_file": str(p), "market": "xau", "stage": "paper",
           "since": datetime_iso(t0)}
    sent = []
    state = {}
    out = irpaper.step(state, row, mins, None, lambda step, x, e: sent.append((step, x["conf_ms"])), tmp_path / "paper")
    assert out and {s for s, _ in sent} <= {"ready", "entered", "result"} and ("result", sent[-1][1]) in sent
    assert irpaper.step(state, row, mins, None, lambda *a: sent.append(a), tmp_path / "paper") == []  # same minute: nothing
    rec = json.loads((tmp_path / "paper" / "v41__xau.json").read_text())
    n = sum(1 for s, _ in sent if s == "result")
    assert rec["summary"]["trades"] == n and len(rec["trades"]) == n and rec["since"].startswith("2026-01-04T18:30")  # IST midnight in UTC
    t = rec["trades"][0]
    assert float(t["net_pts"]) < abs(float(t["exit"]) - float(t["entry"])) + 1e-9  # fees taken off
    assert irpaper.stages(now_s=1e12, runner=lambda *a: [[row, {**row, "stage": "paused"}]]) == [row]


def datetime_iso(ms):
    from datetime import datetime as _d, timezone as _tz
    return _d.fromtimestamp(ms / 1000, _tz.utc).isoformat()


def test_a_paper_trade_of_a_block_rule_has_a_story_of_numbered_steps():
    from bots.tradegenome_sentinel.strategies import ir_eval
    mins, t0 = _random_minutes(seed=3)
    x = ir_eval.past_ir(SAMPLE_IR, mins, since_ms=t0)["setups"][0]
    st = ir_eval.story(SAMPLE_IR, mins, x["conf_ms"], key=f"v1|{x['conf_ms']}")
    names = [s["step"] for s in st["steps"]]
    assert names[:3] == ["Trend", "Pullback", "Candle"] and names[3:] == ["Order placed", "In the trade", "Result"]
    assert [s["n"] for s in st["steps"]] == list(range(1, len(names) + 1)) or all("phase" in s for s in st["steps"])
    assert {lv["kind"] for lv in st["levels"]} >= {"entry", "sl", "tp", "exit"} and st["lines"]
    assert ir_eval.story(SAMPLE_IR, mins, x["conf_ms"] + 60_000) is None


def test_block_rules_join_the_strategies_page_with_backtest_and_paper(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.strategies import ir_eval
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    _export(tmp_path, vid=51, key="ldn-blocks")
    monkeypatch.setattr(tracker, "IR_PAPER", tmp_path / "paper")
    (tmp_path / "paper").mkdir()
    t = {"side": "long", "entry_ms": NOW - 3 * DAY, "exit_ms": NOW - 3 * DAY + 3_600_000, "status": "win", "net_pts": "1.5",
         "risk_pts": "1", "entry": "100", "stop": "99", "target": "101", "exit": "101.5", "r": 1.5}
    (tmp_path / "paper" / "v51__xau.json").write_text(json.dumps({"since": "2026-12-10T00:00:00+00:00", "summary": {}, "trades": [t]}))
    st = tracker.find("ldn-blocks")
    assert st and st["markets"]["xau"]["status"] == "paper" and st["engine"] == "ir:51"
    from datetime import datetime as _d, timezone as _tz
    d = tracker.detail("ldn-blocks", "xau", _d.fromtimestamp(NOW / 1000, _tz.utc), None, None)
    assert d["paper"]["stats"]["trades"] == 1 and d["baseline"] is None and d["backtest_trades"] == []


def test_candle_pair_then_break_reads_the_traffic_light():
    """Owner 15 Dec 2026 ("Go"): the general 'candle pair' piece: two candles side by side, one red and one green."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    t9 = ir_eval.Day({}, ir_eval.date(2026, 1, 5), {"tz": "Asia/Kolkata"}).at("09:15")
    bars = [(100, 101, 99, 100.5), (100.5, 100.8, 99.6, 100.2), (100.2, 100.9, 100.0, 100.7),  # skipped, red, green → pair
            (100.7, 100.8, 100.3, 100.4), (100.4, 101.3, 100.3, 101.2), (101.2, 102.4, 101.1, 102.3)]  # inside, break up
    mins = {}
    for k, (o, h, lo, c) in enumerate(bars):
        mins[t9 + k * 60_000] = tuple(Decimal(str(v)) for v in (o, h, lo, c))
    for k in range(6, 40):
        mins[t9 + k * 60_000] = tuple(Decimal(str(v)) for v in (102.3, 102.5, 102.2, 102.4))
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "tl", "name": "Traffic light", "market": "nifty", "tf": "1m",
          "tz": "Asia/Kolkata", "days": ["mon"], "max_trades_per_day": 1, "side": "both", "direction_from": "b",
          "setup": [{"id": "p", "block": "candle_pair", "window": {"from": "09:15", "to": "15:00"}, "params": {"tf": "1m", "skip_first": 1}},
                    {"id": "b", "block": "break", "window": {"from": "09:15", "to": "15:00"}, "params": {"level": "p", "by": "close", "tf": "1m"}}],
          "entry": {"block": "order", "params": {"type": "close"}},
          "stop": {"block": "stop", "params": {"at": "level", "level": "p.near"}},
          "target": {"block": "target", "params": {"kind": "r", "r": 1}},
          "exit": [{"block": "time_exit", "params": {"at": "15:15"}}]}
    assert ir_eval.coverage(ir) == []
    rows = ir_eval.past_ir(ir, mins, since_ms=t9 - 3_600_000)["setups"]
    assert len(rows) == 1
    x = rows[0]
    assert x["side"] == "long" and x["conf_ms"] == t9 + 5 * 60_000  # the close above the pair's high (100.9)
    assert float(x["stop"]) == pytest.approx(99.6)  # the pair's low
    assert x["entry_ms"] == t9 + 5 * 60_000 and float(x["entry"]) == pytest.approx(101.2)  # the next minute's open


def test_nifty_is_private_never_published(monkeypatch):
    from bots.tradegenome_sentinel.publiclab import draft
    assert "nifty" in bench.PRIVATE and bench.fee_rate("nifty") == 0.0001
    d = draft.to_draft({"transcript": [{"at": "7:06", "text": "mark the high and low of the red and green pair"}, {"text": ""}]},
                       None, "https://www.youtube.com/watch?v=djC2hSdNo74", "m", NOW)
    assert d["transcript"] == [{"at": "7:06", "text": "mark the high and low of the red and green pair"}]


def _pair_ir(**kw):
    return {"ir_version": 1, "vocabulary_version": 1, "key": "tl", "name": "Traffic light", "market": "xau", "tf": "1m",
            "tz": "Europe/London", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 6, "side": "both",
            "direction_from": "b",
            "setup": [{"id": "p", "block": "candle_pair", "window": {"from": "08:00", "to": "20:00"}, "params": {"tf": "1m"}},
                      {"id": "b", "block": "break", "within_bars": 30, "params": {"level": "p", "by": "close", "tf": "1m"}}],
            "entry": {"block": "order", "params": {"type": "close"}},
            "stop": {"block": "stop", "params": {"at": "level", "level": "p.near"}},
            "target": {"block": "target", "params": {"kind": "r", "r": 2}},
            "exit": [{"block": "time_exit", "params": {"at": "20:30"}}], **kw}


def test_day_limits_stop_the_day_or_move_it_to_another_chart():
    """Owner 15 Dec 2026 ("Ok do it"): the 'after stop losses' piece (day_limits)."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    mins, t0 = _random_minutes(days=10, seed=11)
    base = ir_eval.past_ir(_pair_ir(), mins, since_ms=t0)["setups"]
    by_day = {}
    for x in base:
        by_day.setdefault(x["entry_ms"] // DAY, []).append(x)
    assert any(sum(y["status"] == "loss" for y in v) >= 2 for v in by_day.values())  # the data has days with 2+ losses
    one = ir_eval.past_ir(_pair_ir(day_limits={"max_losses": 1}), mins, since_ms=t0)["setups"]
    for v in {x["entry_ms"] // DAY: None for x in one}:
        day = [x for x in one if x["entry_ms"] // DAY == v]
        losses = [i for i, x in enumerate(day) if x["status"] == "loss"]
        assert not losses or losses[0] == len(day) - 1  # nothing after the first loss
    row = ir_eval.past_ir(_pair_ir(day_limits={"max_consecutive_losses": 2}), mins, since_ms=t0)["setups"]
    for v in {x["entry_ms"] // DAY for x in row}:
        st = [x["status"] for x in row if x["entry_ms"] // DAY == v]
        assert "loss,loss" not in ",".join(st[:-2]) if len(st) > 2 else True
    sw = ir_eval.past_ir(_pair_ir(day_limits={"after_losses": {"count": 1, "tf": "5m"}}), mins, since_ms=t0)["setups"]
    for v in {x["entry_ms"] // DAY for x in sw}:
        day = [x for x in sw if x["entry_ms"] // DAY == v]
        first_loss = next((i for i, x in enumerate(day) if x["status"] == "loss"), None)
        for x in day[first_loss + 1:] if first_loss is not None else []:
            assert x["conf_ms"] % 300_000 == 0  # after the first loss: signals on 5-minute candle closes
    assert ir_eval.on_tf(_pair_ir(), "5m")["setup"][0]["params"]["tf"] == "5m"
    # max_wins (owner 29 Dec 2026, video 84 "once 1:2 is hit, no more trades"): nothing after the day's first winning trade
    assert any(ir_eval.net_r_after_fees(y, _pair_ir()) > 0 for v in by_day.values() for y in v[:-1])  # a win with trades after it
    won = ir_eval.past_ir(_pair_ir(day_limits={"max_wins": 1}), mins, since_ms=t0)["setups"]
    for v in {x["entry_ms"] // DAY for x in won}:
        day = [x for x in won if x["entry_ms"] // DAY == v]
        wins = [i for i, x in enumerate(day) if ir_eval.net_r_after_fees(x, _pair_ir()) > 0]
        assert not wins or wins[0] == len(day) - 1
    assert len(won) < len(base)
    # max_loss_r (owner 29 Dec 2026, "Lost 3 × your risk today"): no trade after the day's R after fees reaches −N
    cut = ir_eval.past_ir(_pair_ir(day_limits={"max_loss_r": 1.5}), mins, since_ms=t0)["setups"]
    for v in {x["entry_ms"] // DAY for x in cut}:
        day = [x for x in cut if x["entry_ms"] // DAY == v]
        run_r, stopped = 0.0, None
        for i, x in enumerate(day):
            run_r += ir_eval.net_r_after_fees(x, _pair_ir())
            if run_r <= -1.5:
                stopped = i
                break
        assert stopped is None or stopped == len(day) - 1  # nothing after the day reached −1.5R
    assert len(cut) < len(base)


def test_the_job_entry_point_names_no_local_run():
    """15 Dec 2026: a local variable named 'run' in main() shadowed the job loop and crashed the public-lab job."""
    import ast
    from pathlib import Path as _P
    src = (_P(__file__).resolve().parents[1] / "publiclab" / "__main__.py").read_text()
    main = next(n for n in ast.parse(src).body if isinstance(n, ast.FunctionDef) and n.name == "main")
    assert "run" not in {n.id for n in ast.walk(main) if isinstance(n, ast.Name) and isinstance(n.ctx, ast.Store)}


def test_india_charges_per_segment_and_broker():
    """Owner 15 Dec 2026: NSE/BSE and MCX charges, brokerage Rs 10 (Kotak) / Rs 20 (Fyers, others)."""
    from bots.tradegenome_sentinel.options import charges
    k = charges.segment_order_inr("nse_index_future", 25000.0, 65, True, "kotak")
    turnover = 25000 * 65
    assert k["brokerage"] == 10 and k["stt"] == pytest.approx(0.0005 * turnover, abs=0.01) and k["stamp"] == 0
    # the owner's Kotak screen records, 15 Dec 2026 (kept, not applied: Zerodha's rates are the standard for every broker)
    # NIFTY FUT at 26016.20, lot 65: buy Rs 82.32, sell Rs 893.85
    fb = charges.segment_order_inr("nse_index_future", 26016.20, 65, False, "kotak", record="nse-fut-2026-12-15-kotak")
    assert (fb["exchange"], fb["sebi"], fb["stamp"], fb["gst"], fb["total"]) == (29.26, 1.69, 34.0, 7.37, 82.32)
    fs = charges.segment_order_inr("nse_index_future", 26016.20, 65, True, "kotak", record="nse-fut-2026-12-15-kotak")
    assert (fs["stt"], fs["total"]) == (845.53, 893.85)
    ob = charges.segment_order_inr("nse_index_option", 183.30, 65, False, "kotak", record="nse-opt-2026-12-15-kotak")
    assert (ob["exchange"], ob["sebi"], ob["stamp"], ob["gst"], ob["total"]) == (4.17, 0.01, 0.0, 2.55, 16.73)
    # NIFTY 26000 CALL at 183.30: buy Rs 16.73 (the screen rounds stamp duty 0.36 to 0.00), sell Rs 34.61
    os_ = charges.segment_order_inr("nse_index_option", 183.30, 65, True, "kotak", record="nse-opt-2026-12-15-kotak")
    assert (os_["stt"], os_["total"]) == (17.88, 34.61)
    assert charges.segment("bse_index_option")["stt_sell_pct"] == charges.segment("nse_index_option")["stt_sell_pct"]
    b = charges.segment_order_inr("nse_index_future", 25000.0, 65, False, "kotak")
    assert b["stt"] == 0 and b["stamp"] == 33.0  # Rs 32.50 stamp duty, rounded half up to the rupee
    f = charges.segment_order_inr("nse_index_future", 100.0, 1, False, "zerodha")
    assert f["brokerage"] == pytest.approx(0.03)  # Zerodha futures: Rs 20 or 0.03 %, whichever is lower
    # MCX CRUDEOIL, Kotak screens 15 Dec 2026 (lot 100 BBL; the price moved between the screens, so each one is
    # checked at the price its transaction line implies)
    m = charges.segment_order_inr("mcx_future", 7047.62, 100, False, "kotak", record="mcx-fut-2026-12-15-kotak")
    assert (m["estimate"], m["exchange"], m["sebi"], m["stamp"], m["gst"], m["total"]) == (False, 14.80, 0.70, 14.0, 4.59, 44.09)
    ms = charges.segment_order_inr("mcx_future", 7038.0, 100, True, "kotak", record="mcx-fut-2026-12-15-kotak")
    assert (ms["exchange"], ms["stt"], ms["sebi"], ms["gst"], ms["total"]) == (14.78, 70.38, 0.70, 4.59, 100.45)
    ob2 = charges.segment_order_inr("mcx_option", 73.92, 100, False, "kotak", record="mcx-opt-2026-12-15-kotak")
    assert (ob2["exchange"], ob2["stamp"], ob2["gst"], ob2["total"]) == (3.09, 0.0, 2.36, 15.46)
    os2 = charges.segment_order_inr("mcx_option", 74.16, 100, True, "kotak", record="mcx-opt-2026-12-15-kotak")
    assert (os2["exchange"], os2["stt"], os2["gst"], os2["total"]) == (3.10, 3.71, 2.36, 19.18)
    pts = charges.round_trip_pts("nse_index_future", 25000, 25010, 1, 65, "kotak")
    assert pts == pytest.approx((b["total"] + charges.segment_order_inr("nse_index_future", 25010.0, 65, True, "kotak")["total"]) / 65, rel=1e-3)
    assert bench.cost_pts("nifty", 25000, 25010, 1) > bench.cost_pts("xau", 25000, 25010, 1) * 0  # India pays its own charges
    assert charges.current()["id"] == "nse-opt-charges-2026-12-06"  # the option record used by paper / RSI 52/32 is unchanged


def test_equity_round_trip_charges():
    """Owner 15 Dec 2026: equity from Zerodha's charges page (exchange, STT, stamp, SEBI are the same at every broker)."""
    from bots.tradegenome_sentinel.options import charges
    buy = charges.segment_order_inr("nse_equity_intraday", 1000.0, 100, False, "kotak")  # turnover Rs 1,00,000, Kotak Rs 10
    assert (buy["brokerage"], buy["exchange"], buy["stt"], buy["sebi"], buy["stamp"]) == (10.0, 3.07, 0.0, 0.1, 3.0)
    assert buy["gst"] == round(0.18 * (10 + 3.07 + 0.1), 2) and buy["total"] == round(10 + 3.07 + 0.1 + 3.0 + buy["gst"], 2)
    sell = charges.segment_order_inr("nse_equity_intraday", 1000.0, 100, True, "kotak")
    assert sell["stt"] == 25.0 and sell["stamp"] == 0.0
    d = charges.segment_order_inr("bse_equity_delivery", 1000.0, 100, False, "kotak")
    assert (d["exchange"], d["stt"], d["stamp"]) == (3.75, 100.0, 15.0)
    assert charges.segment_order_inr("nse_equity_intraday", 100.0, 10, False, "zerodha")["brokerage"] == 0.3  # 0.03 % of Rs 1,000 < Rs 20


def test_zerodha_charges_for_every_broker_only_the_brokerage_differs():
    """Owner 15 Dec 2026: 'Kotak brokerage is 10 and Fyers 20; rest always Zerodha as default charges'."""
    from bots.tradegenome_sentinel.options import charges
    z = charges.segment_order_inr("nse_index_future", 26016.20, 65, False)  # no broker named → Zerodha
    k = charges.segment_order_inr("nse_index_future", 26016.20, 65, False, "kotak")
    f = charges.segment_order_inr("nse_index_future", 26016.20, 65, False, "fyers")
    assert z["broker"] == "zerodha" and z["exchange"] == round(0.0000183 * 26016.20 * 65, 2) == k["exchange"] == f["exchange"]
    assert (z["brokerage"], k["brokerage"], f["brokerage"]) == (20.0, 10.0, 20.0)
    assert {x["stamp"] for x in (z, k, f)} == {34.0} and {x["sebi"] for x in (z, k, f)} == {1.69}
    assert charges.segment_order_inr("nse_index_future", 100.0, 1, False, "fyers")["brokerage"] == 20.0  # flat, no 0.03 % cap
    assert charges.segment_order_inr("nse_equity_delivery", 1000.0, 10, False)["brokerage"] == 0.0  # Zerodha delivery
    assert charges.segment_order_inr("nse_equity_delivery", 1000.0, 10, False, "kotak")["brokerage"] == 10.0
    assert charges.segment_order_inr("bse_index_future", 80000.0, 20, False)["exchange"] == 0.0


def test_a_broker_without_a_profile_pays_rs_20_an_order():
    """Owner 15 Dec 2026: 'if brokerage is not defined for any broker then it will be 20 rs by default'."""
    from bots.tradegenome_sentinel.options import charges
    for seg in ("nse_index_future", "nse_index_option", "mcx_future", "nse_equity_intraday", "nse_equity_delivery"):
        assert charges.segment_order_inr(seg, 1000.0, 10, False, "angel")["brokerage"] == 20.0


def _ema_touch_day(zigzag: bool = False):
    """60 quiet 1M candles under 100, a run up to 102.4 in one go, a pullback, then a doji whose low reaches the EMA."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    t0 = ir_eval.Day({}, ir_eval.date(2026, 1, 5), {"tz": "UTC"}).at("08:00")
    quiet = [(99.9, 100.0, 99.8, 99.9)] * 60
    if zigzag:
        quiet = quiet[:50] + [(99.9, 100.6, 99.8, 100.5), (100.5, 100.6, 99.5, 99.6)] * 5
    bars = quiet + [(99.9, 100.8, 99.9, 100.7), (100.7, 101.6, 100.6, 101.5), (101.5, 102.4, 101.4, 102.3),
                    (102.3, 102.4, 101.6, 101.7), (101.7, 101.8, 99.5, 101.6)]  # up in one go, pullback, the doji touch
    bars += [(101.6, 101.7, 101.5, 101.6)] * 30
    bars = [quiet[0]] * 100 + bars  # history before 08:00: EMA 16 is used after 5 × 16 candles, ATR 14 after 10 × 14
    mins = {t0 + (k - 100) * 60_000: tuple(Decimal(str(v)) for v in b) for k, b in enumerate(bars)}
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "tlm", "name": "TLM", "market": "xau", "tf": "1m", "tz": "UTC",
          "days": ["mon"], "max_trades_per_day": 1, "side": "both", "direction_from": "e",
          "setup": [{"id": "e", "block": "ema", "window": {"from": "08:00", "to": "20:00"},
                     "params": {"tf": "1m", "period": 16, "condition": "touch_with_direction", "patterns": ["doji", "hammer", "strong"],
                                "min_away_atr": 1, "cross_bars": 30, "max_crosses": 2}}],
          "entry": {"block": "order", "params": {"type": "close"}},
          "stop": {"block": "stop", "params": {"at": "signal_candle"}},
          "target": {"block": "target", "params": {"kind": "r", "r": 10}}}
    return ir_eval, t0, mins, ir


def test_ema_touch_after_a_run_in_one_go_with_a_doji_or_hammer_reads_the_tlm_video():
    """Owner 16 Dec 2026 ("implement this on builder", TLM Strategy Pro): price runs away from EMA 16 in one go, pulls
    back, and a doji / hammer / strong candle touches the EMA: trade on its side, stop at the candle's other end."""
    ir_eval, t0, mins, ir = _ema_touch_day()
    assert ir_eval.coverage(ir) == []
    rows = ir_eval.past_ir(ir, mins, since_ms=t0 - 3_600_000)["setups"]
    assert len(rows) == 1 and rows[0]["side"] == "long" and rows[0]["conf_ms"] == t0 + 65 * 60_000
    assert float(rows[0]["stop"]) == pytest.approx(99.5)
    # the same touch with no run in one go before it (needs 50 ATR) is no trade
    far = json.loads(json.dumps(ir))
    far["setup"][0]["params"]["min_away_atr"] = 50
    assert ir_eval.past_ir(far, mins, since_ms=t0 - 3_600_000)["setups"] == []
    # a red-bodied candle that is not a doji, hammer or strong candle is no trade either
    plain = json.loads(json.dumps(ir))
    plain["setup"][0]["params"]["patterns"] = ["engulfing"]
    assert ir_eval.past_ir(plain, mins, since_ms=t0 - 3_600_000)["setups"] == []


def test_ema_touch_skips_a_zigzag_market():
    ir_eval, t0, mins, ir = _ema_touch_day(zigzag=True)
    assert ir_eval.past_ir(ir, mins, since_ms=t0 - 3_600_000)["setups"] == []
    loose = json.loads(json.dumps(ir))
    del loose["setup"][0]["params"]["cross_bars"], loose["setup"][0]["params"]["max_crosses"]
    assert len(ir_eval.past_ir(loose, mins, since_ms=t0 - 3_600_000)["setups"]) == 1


def test_doji_hammer_and_strong_candle_shapes():
    from bots.tradegenome_sentinel.strategies.ir_eval import _pattern
    assert _pattern("doji", (10, 11, 9, 10.2), None, -1) and not _pattern("doji", (10, 10, 9, 10), None, 1)  # needs a body
    assert _pattern("hammer", (10, 10.05, 8, 9.9), None, 1) and not _pattern("hammer", (10, 10.05, 8, 9.9), None, -1)
    assert _pattern("strong", (10, 11.1, 9.9, 11), (9, 9.5, 8.9, 9.4), 1) and not _pattern("strong", (10, 11.1, 9.9, 11), None, 1)
    assert not _pattern("strong", (11, 11.1, 9.9, 10), (9, 9.5, 8.9, 9.4), 1)  # a red candle is no strong buy


class _FakeRedis:
    def __init__(self, jobs=()):
        self.list = [json.dumps(j) for j in jobs]
        self.kv = {}

    def lpop(self, key):
        return self.list.pop(0) if self.list else None

    def set(self, key, value, ex=None):
        self.kv[key] = json.loads(value)


def test_builder_preview_shows_examples_from_the_last_30_days_and_names_the_step_no_day_passed():
    """Owner 16 Dec 2026 (SB-3 §4f): the rule on screen, drawn on our candles while it is being built."""
    from bots.tradegenome_sentinel.publiclab import builder
    ir_eval, t0, mins, ir = _ema_touch_day()
    now = t0 + 2 * 3600_000
    res = builder.preview(ir, now_ms=now, minutes_of=lambda mk, lo, hi: mins)
    assert res["ok"] and res["setups"] == 1 and len(res["examples"]) == 1
    ex = res["examples"][0]
    assert ex["story"]["steps"][0]["step"] == "EMA" and ex["story"]["series"][0]["name"].startswith("EMA 16")
    assert ex["bars"][0][0] <= t0 + 65 * 60_000 <= ex["bars"][-1][0]
    far = json.loads(json.dumps(ir))
    far["setup"][0]["params"]["min_away_atr"] = 50
    res = builder.preview(far, now_ms=now, minutes_of=lambda mk, lo, hi: mins)
    assert res["ok"] and res["setups"] == 0 and res["stuck_at"] == 0 and res["examples"] == []


def test_builder_keeps_only_each_persons_newest_preview_and_examples_pick_win_loss_newest():
    from bots.tradegenome_sentinel.publiclab import builder
    r = _FakeRedis([{"id": "b", "kind": "preview", "user": 1}, {"id": "v", "kind": "video", "user": 1},
                    {"id": "c", "kind": "preview", "user": 2}, {"id": "d", "kind": "preview", "user": 1}])
    keep = builder.take(r, "p-", {"id": "a", "kind": "preview", "user": 1})
    assert [j["id"] for j in keep] == ["v", "c", "d"]
    assert r.kv["p-builder:result:a"] == {"ok": False, "superseded": True} and "p-builder:result:d" not in r.kv
    ts = [{"entry_ms": i, "status": s} for i, s in enumerate(["win", "loss", "win", "loss", "loss"])]
    assert [t["entry_ms"] for t in builder.pick(ts)] == [4, 3, 2]  # newest win, newest loss, then the newest other
    assert builder.prefix({"APP_NAME": "TradeGenome"}) == "tradegenome-database-" and builder.prefix({"REDIS_PREFIX": ""}) == ""


def test_the_story_of_a_second_trade_after_a_window_step_is_found():
    """16 Dec 2026 (builder chart, draft 11): story() must follow run_day's 'never before the last exit' rule, or a
    window step (box) resets the clock and the second trade of a day has no story."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    t8 = ir_eval.Day({}, ir_eval.date(2026, 1, 5), {"tz": "UTC"}).at("08:00")
    mins = {}
    for k in range(60):  # the box: 100–101
        mins[t8 + k * 60_000] = (100.5, 101.0, 100.0, 100.5)
    seq = [(100.5, 101.4, 100.4, 100.8), (100.8, 100.9, 100.4, 100.5), (100.5, 100.6, 99.9, 100.1)] + [(100.1, 100.3, 100.0, 100.2)] * 7
    seq = seq + [(100.2, 100.6, 100.1, 100.5)] * 5 + seq
    for k, b in enumerate(seq):
        mins[t8 + (60 + k) * 60_000] = b
    for k in range(60 + len(seq), 300):
        mins[t8 + k * 60_000] = (100.2, 100.3, 100.1, 100.2)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "asia", "name": "Asia sweep", "market": "xau", "tf": "1m", "tz": "UTC",
          "days": ["mon"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
          "setup": [{"id": "box", "block": "box", "window": {"from": "08:00", "to": "09:00"}, "params": {"tf": "1m"}},
                    {"id": "s", "block": "sweep", "window": {"from": "09:00", "to": "12:00"}, "params": {"tf": "1m", "level": "box.high"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
          "target": {"block": "target", "params": {"kind": "level", "level": "box.low"}}}
    rows = ir_eval.past_ir(ir, mins, since_ms=t8 - 3_600_000)["setups"]
    assert len(rows) >= 2
    for x in rows[:2]:
        assert ir_eval.story(ir, mins, x["conf_ms"]) is not None


def test_a_named_session_window_follows_its_city_clock():
    """THUMB RULE (owner 17 Dec 2026): a step's window may name a catalog session; the evaluator resolves it per day."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    ir = {"tz": "America/New_York"}
    winter = ir_eval.Day({}, ir_eval.date(2026, 12, 16), ir)
    summer = ir_eval.Day({}, ir_eval.date(2026, 7, 15), ir)
    s = {"id": "b", "block": "box", "window": {"session": "pre_tokyo"}}
    assert [ir_eval._hm(x, winter.tz) for x in winter.window(s, 1)] == ["18:00", "19:00"]
    assert [ir_eval._hm(x, summer.tz) for x in summer.window(s, 1)] == ["18:00", "20:00"]
    ib = {"id": "i", "block": "box", "window": {"session": "tokyo_ib", "minutes": 30}}
    assert [ir_eval._hm(x, winter.tz) for x in winter.window(ib, 1)] == ["19:00", "19:30"]
    # 19 Dec 2026: a rule day is the market's trading day (the CME day opens 18:00 New York the evening before)
    assert ir_eval._hm(winter.window(s, 1)[0], winter.tz) == "18:00" and winter.window(s, 1)[0] < winter.at("00:00")
    saturday = ir_eval.Day({}, ir_eval.date(2026, 12, 19), ir)
    lo, hi = saturday.window(s, 1)
    assert lo == hi  # no trading day on a Saturday: no window


def test_a_trade_after_midnight_in_a_session_window_has_its_story():
    """17 Dec 2026: the Asia session runs past midnight New York; since 19 Dec the trade belongs to the trading day
    (Monday evening = Tuesday's CME day)."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    t0 = ir_eval.Day({}, ir_eval.date(2026, 1, 5), {"tz": "America/New_York"}).at("18:00")  # Monday: Globex open
    mins = {t0 + k * 60_000: (100.5, 101.0, 100.0, 100.5) for k in range(60)}  # pre-Tokyo box 100–101
    for k in range(60, 390):  # quiet inside the box until 00:30
        mins[t0 + k * 60_000] = (100.5, 100.8, 100.2, 100.5)
    seq = [(100.5, 101.4, 100.4, 100.8), (100.8, 100.9, 100.4, 100.5), (100.5, 100.6, 99.9, 100.1)]
    for k, b in enumerate(seq):
        mins[t0 + (390 + k) * 60_000] = b
    for k in range(393, 600):
        mins[t0 + k * 60_000] = (100.2, 100.3, 100.1, 100.2)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "asia", "name": "Asia sweep", "market": "xau", "tf": "1m",
          "tz": "America/New_York", "days": ["tue"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
          "setup": [{"id": "box", "block": "box", "window": {"session": "pre_tokyo"}, "params": {"tf": "1m"}},
                    {"id": "s", "block": "sweep", "window": {"session": "asia"}, "params": {"tf": "1m", "level": "box.high"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
          "target": {"block": "target", "params": {"kind": "level", "level": "box.low"}}}
    rows = ir_eval.past_ir(ir, mins, since_ms=t0 - 3_600_000)["setups"]
    assert len(rows) == 1 and rows[0]["side"] == "short"
    assert ir_eval._hm(rows[0]["conf_ms"], ir_eval.ZoneInfo("America/New_York")) == "00:31"
    st = ir_eval.story(ir, mins, rows[0]["conf_ms"])
    assert st is not None and st["steps"][0]["text"].startswith("Pre-Tokyo range (Globex range) 18:00–19:00")


def test_global_levels_previous_session_day_and_week():
    """SB-4 P1 (owner 18 Dec 2026): named levels from the level registry, windows only from the session catalog."""
    from bots.tradegenome_sentinel.strategies import ir_eval, levels
    ny = "America/New_York"
    day = lambda d: ir_eval.Day({}, ir_eval.date(2026, 1, d), {"tz": ny})  # noqa: E731  Jan 2026: Mon 5 … Fri 9
    f = {}
    for d, hi, lo in ((5, 110.0, 100.0), (6, 120.0, 105.0), (7, 130.0, 125.0)):  # NY cash 09:30–16:00 each day
        a = day(d).at("09:30")
        for k in range(390):
            f[a + k * 60_000] = (lo + 1, hi if k == 100 else lo + 2, lo if k == 200 else lo + 1, lo + 1.5)
    at = day(7).at("19:00")  # the Asian evening of Wed 7 Jan: the previous NY cash session ended 16:00 that day
    assert levels.value("lvl:prev:ny_cash", f, "xau", ny, at) == {"high": 130.0, "low": 125.0, "mid": 127.5, "range": 5.0}
    assert levels.value("lvl:prev:ny_cash", f, "xau", ny, day(7).at("09:00"))["high"] == 120.0  # before Wed's session: Tue's
    assert levels.value("lvl:prev:tokyo_ib", f, "xau", ny, at) is None  # no candles there: no level
    assert levels.value("lvl:prev:nope", f, "xau", ny, at) is None and levels.parse("lvl:prev") is None
    assert levels.words("lvl:prev:ny_cash.high") == "the previous New York cash session (stocks)'s high"
    assert levels.words("lvl:prev_week.low") == "the previous week's low"
    nxt = ir_eval.Day({}, ir_eval.date(2026, 1, 12), {"tz": ny}).at("19:00")  # Mon 12 Jan: last week = 5–9 Jan
    wk = levels.value("lvl:prev_week", f, "xau", ny, nxt)
    assert (wk["high"], wk["low"]) == (130.0, 100.0)


def test_a_rule_sweeps_the_previous_ny_session_high():
    from bots.tradegenome_sentinel.strategies import ir_eval
    ny = "America/New_York"
    d7 = ir_eval.Day({}, ir_eval.date(2026, 1, 7), {"tz": ny})
    f = {}
    a = d7.at("09:30")
    for k in range(390):  # Wed's NY cash session: 100–110
        f[a + k * 60_000] = (105.0, 110.0 if k == 50 else 106.0, 100.0 if k == 60 else 104.0, 105.0)
    t19 = d7.at("19:00")
    for k in range(0, 300):  # Asian evening: quiet, one poke above 110 at 20:00 that closes back inside
        o, h, lo, c = (105.0, 106.0, 104.0, 105.0)
        if k == 60:
            o, h, lo, c = (108.0, 111.0, 107.5, 108.0)
        f[t19 + k * 60_000] = (o, h, lo, c)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "prev-ny", "name": "Previous NY sweep", "market": "xau", "tf": "1m",
          "tz": ny, "days": ["thu"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
          "setup": [{"id": "s", "block": "sweep", "window": {"session": "asia"}, "params": {"tf": "1m", "level": "lvl:prev:ny_cash.high"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
          "target": {"block": "target", "params": {"kind": "level", "level": "lvl:prev:ny_cash.low"}}}
    rows = ir_eval.past_ir(ir, f, since_ms=a - 3_600_000)["setups"]
    assert len(rows) == 1 and rows[0]["side"] == "short" and float(rows[0]["target"]) == 100.0
    st = ir_eval.story(ir, f, rows[0]["conf_ms"])
    assert st is not None and any("previous New York cash session (stocks) high 110" in ln["label"] for ln in st["lines"])


def test_mark_levels_globex_range_and_tokyo_ib_either_one_is_swept():
    """SB-4 (owner 18 Dec 2026 "it must mark Globex and Tokyo IB"): one step marks today's pre-Tokyo (Globex) range and
    the Tokyo initial balance, each with its own name; a sweep of ANY of them trades, and its target is the far side
    of the level that was swept. Winter: Globex 18:00–19:00, Tokyo IB 19:00–20:00 New York (04:30–06:30 IST)."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    ny = "America/New_York"
    d = ir_eval.Day({}, ir_eval.date(2026, 1, 13), {"tz": ny})  # Tue 13 Jan 2026
    f = {}
    t18 = d.at("18:00")
    for k in range(600):  # 18:00–04:00: Globex 100–104, Tokyo IB 101–106, later one poke above 106 that closes back
        o, h, lo, c = 102.0, 102.5, 101.5, 102.0
        if k == 10:
            h = 104.0
        if k == 20:
            lo = 100.0
        if k == 70:  # the IB's high, closing above the Globex high (no sweep of it)
            o, h, lo, c = 105.0, 106.0, 104.5, 105.5
        if k == 80:
            lo = 101.0
        if k == 150:  # 20:30: pokes 106.8, closes 105.5 → sell; the Tokyo IB's far side = its low 101
            o, h, lo, c = 105.8, 106.8, 105.2, 105.5
        f[t18 + k * 60_000] = (o, h, lo, c)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "marks", "name": "Asia sweep", "market": "xau", "tf": "1m",
          "tz": ny, "days": ["wed"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
          "setup": [{"id": "m", "block": "marks", "params": {"items": ["session:pre_tokyo", "session:tokyo_ib"]}},
                    {"id": "s", "block": "sweep", "window": {"session": "asia"}, "params": {"tf": "1m", "level": "m"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
          "target": {"block": "target", "params": {"kind": "level", "level": "m.far"}}}
    rows = ir_eval.past_ir(ir, f, since_ms=t18 - 3_600_000)["setups"]
    assert len(rows) == 1 and rows[0]["side"] == "short"
    assert float(rows[0]["stop"]) == 106.8 and float(rows[0]["target"]) == 101.0
    assert rows[0]["conf_ms"] == d.at("20:31")
    st = ir_eval.story(ir, f, rows[0]["conf_ms"])
    labels = [ln["label"] for ln in st["lines"]]
    assert "Pre-Tokyo range (Globex range) high 104" in labels and "Tokyo initial balance low 101" in labels
    # owner 18 Dec 2026 "see those marks when market moves": each session a named box shown once it has ended, then
    # its high / low as named lines from there through the trade and after it
    ib = next(b for b in st["boxes"] if b["label"] == "Tokyo initial balance")
    assert (ib["from_ms"], ib["to_ms"], ib["show_ms"], ib["high"], ib["low"]) == (d.at("19:00"), d.at("20:00"), d.at("20:00"), 106.0, 101.0)
    hi = next(ln for ln in st["lines"] if ln["label"] == "Tokyo initial balance high 106")
    assert hi["kind"] == "level" and hi["points"][0][0] == d.at("20:00") and hi["points"][1][0] > rows[0]["exit_ms"]
    text = " ".join(x["text"] for x in st["steps"])
    assert "18:00–19:00 New York (04:30–05:30 IST)" in text and "at the Tokyo initial balance" in text
    # before the Tokyo IB has ended only the Globex range counts: a poke above 104 at 19:30 is no sweep of the IB yet
    early = json.loads(json.dumps(ir))
    early["setup"][0]["params"]["items"] = ["session:tokyo_ib"]
    f2 = dict(f)
    f2[d.at("19:30")] = (103.0, 106.5, 102.8, 103.0)
    assert [r["conf_ms"] for r in ir_eval.past_ir(early, f2, since_ms=t18 - 3_600_000)["setups"]] == [d.at("20:31")]


def test_many_rules_in_one_pass_give_the_same_trades_as_one_by_one():
    """SB-4 P2 (owner 18 Dec 2026 "Go P2"): the shared feature store changes speed, never trades."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    _, t0, mins, ema_rule = _ema_touch_day()
    loose = json.loads(json.dumps(ema_rule))
    del loose["setup"][0]["params"]["cross_bars"], loose["setup"][0]["params"]["max_crosses"]
    bad = json.loads(json.dumps(ema_rule))
    bad["setup"][0]["block"] = "volume_profile"
    one = [ir_eval.past_ir(r, mins, since_ms=t0 - 3_600_000)["setups"] for r in (ema_rule, loose)]
    many = ir_eval.past_irs([ema_rule, loose, bad], mins, since_ms=t0 - 3_600_000)
    assert [m["setups"] for m in many[:2]] == one and len(one[0]) == 1
    assert many[2]["setups"] == [] and "volume_profile" in many[2]["error"]
    assert ir_eval._STORE is None  # the store is only bound while it is evaluated


def test_the_factory_tests_every_reading_and_counts_the_tries(tmp_path):
    """SB-4 P3 (owner 18 Dec 2026 "go P3"): one video -> its reading set tested in one pass -> best reading through the
    full bench -> a verdict that raises the bar for every reading tried. No AI call here."""
    from bots.tradegenome_sentinel.publiclab import factory
    ir_eval, t0, mins, ir = _ema_touch_day()  # one EMA touch trade on Mon 5 Jan 2026 (UTC)
    loose = json.loads(json.dumps(ir))
    del loose["setup"][0]["params"]["cross_bars"], loose["setup"][0]["params"]["max_crosses"]
    far = json.loads(json.dumps(ir))
    far["setup"][0]["params"]["min_away_atr"] = 50  # never trades
    readings = [{"key": "A", "label": "AI reading", "ir": ir, "errors": []},
                {"key": "B", "label": "no zigzag filter", "ir": loose, "errors": []},
                {"key": "C", "label": "run 50 ATR first", "ir": far, "errors": []},
                {"key": "D", "label": "broken", "ir": ir, "errors": ["setup[0].params.level: must name an earlier step"]}]
    calls, sent = [], []

    def art(*a):
        calls.append(a)
        return [{"draft_id": 9, "family": "trend_pullback", "source_url": "https://youtu.be/x", "readings": readings}] if a[1] == "readings" else [{"stored": True}]

    shifted = {t + 2 * 86_400_000: v for t, v in mins.items()}  # Wed 7 Jan: inside the bench's development window
    for r in readings:
        r["ir"]["days"] = ["wed"]
    now = int(ir_eval.datetime(2026, 12, 1, tzinfo=ir_eval.ZoneInfo("UTC")).timestamp() * 1000)
    v = factory.run(9, now_ms=now, artisan=art, minutes_of=lambda mk, lo, hi: shifted, send=sent.append, out=tmp_path)
    assert v["tries"] == 3 and [s["key"] for s in v["skipped"]] == ["D"]
    assert [r["trades"] for r in v["readings"]] == [1, 1, 0]
    assert v["result"] in ("failed", "promising") and "readings" in sent[0] and "draft #9" in sent[0]
    assert calls[-1][:3] == ("lab:factory", "verdict", "9") and (tmp_path / "draft-9.json").is_file()
    ok, why = factory.decide({"verdict": "held_up", "full": {"trades": 40, "net_r": 12.0}, "test": {"random_beaten_pct": 98.0, "sealed": {"net_r": 2.0}}}, 8)
    assert ok == "promising" and "99.4 % needed for 8 tries" in why  # one try would have passed at 95 %
    assert factory.decide({"verdict": "held_up", "full": {"trades": 40, "net_r": 12.0}, "test": {"random_beaten_pct": 98.0, "sealed": {"net_r": 2.0}}}, 1)[0] == "passed"


def test_a_verdict_without_a_random_comparison_still_reads():
    # live 23 Dec 2026: a crypto gold rule's official test failed with "unsupported format string passed to
    # NoneType.__format__" because the random control had nothing to compare (random_pct None)
    from bots.tradegenome_sentinel.strategies import bench
    code, basis = bench.verdict({"trades": 3, "net_r": 1.5}, {"net_r": 0.5}, None, None)
    assert code == "did_not_hold_up" and "no random comparison" in basis


def test_builder_rules_stay_off_the_public_site_until_the_owner_marks_them_public(eng, tmp_path, monkeypatch):
    """Owner 11 Dec 2026: nothing goes public without his "publish". A rule version exported from the builder (no visitor
    request) is his own: the publisher leaves it out and removes any file it wrote before, so the next push
    (rsync --delete-after) takes it off the server. A rule from a visitor's request, or one he marked public, stays."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    for sid in ("asked", "mine", "marked"):
        _sheet(tmp_path, monkeypatch, sid)
    exports = tmp_path / "exports"
    exports.mkdir()
    for vid, key, extra in ((11, "asked", {"request_id": 8}), (12, "mine", {}), (13, "marked", {"public": True})):
        ir = {"key": key, "name": key.title(), "market": "xau", "tf": "15m"}
        (exports / f"{key}.v{vid}.json").write_text(json.dumps({"version_id": vid, "ir": ir, **extra}))
    entries = ir_eval.registry_entries(folder=exports)
    assert {e["id"]: e["public"] for e in entries} == {"asked": True, "marked": True, "mine": False}
    out = tmp_path / "pub"
    for old in ("strategy/mine__xau.json", "replay/mine__xau__1.json", "sessions/mine__xau__2026-12-01.json", "gallery/mine__xau/gallery.json",
                "strategy/mine-too__xau.json"):
        (out / old).parent.mkdir(parents=True, exist_ok=True)
        (out / old).write_text("{}")
    res = publish.build(now_ms=START + 121 * DAY, out=out, cfg=CFG, conn=object(), answers=lambda *a: None,
                        get_story=story, get_bars=bars, registry={"strategies": entries}, get_bias=lambda *a: {})
    assert res["written"] == [] and sorted(x["id"] for x in res["refused"]) == ["asked", "marked"]  # reached the sheet check (none in this fixture)
    assert not any(p.name.startswith("mine__") for p in out.rglob("*"))
    assert (out / "strategy/mine-too__xau.json").exists()  # another strategy whose id only starts the same is untouched
    assert all(s["id"] != "mine" for s in json.loads((out / "index.json").read_text())["strategies"])
def test_a_tested_trades_story_is_made_by_the_builder_job_and_jumps_the_queue():
    """Owner 24 Dec 2026 (speed rule: no strategy maths in the viewers): a test run's Story link asks the builder job for
    that one trade (warm library lines, its candles), before any preview waiting in the queue, and keeps it a day."""
    from bots.tradegenome_sentinel.publiclab import builder
    ir_eval, t0, mins, ir = _ema_touch_day()
    x = ir_eval.past_ir(ir, mins)["setups"][0]
    res = builder.story(7, int(x["conf_ms"]), now_ms=t0 + 2 * 3600_000, minutes_of=lambda mk, lo, hi: mins, load=lambda v: {"ir": ir})
    assert res["ok"] and res["story"]["steps"][0]["step"] == "EMA" and res["bars"] and res["engine"] == ir_eval.ENGINE_VERSION
    assert res["story"]["series"][0]["name"].startswith("EMA 16")
    assert builder.story(7, 1, minutes_of=lambda mk, lo, hi: mins, load=lambda v: {"ir": ir})["ok"] is False
    gone = builder.story(8, 1, load=lambda v: (_ for _ in ()).throw(SystemExit("no export")))
    assert gone == {"ok": False, "why": "That rule version is not on this machine yet."}
    r = _FakeRedis([{"id": "s", "kind": "story", "user": 1, "version": 7, "conf_ms": 1}])
    assert [j["id"] for j in builder.take(r, "p-", {"id": "a", "kind": "preview", "user": 1})] == ["s", "a"]


def test_a_running_test_tells_the_page_only_what_it_has_done(tmp_path, eng):
    """The waiting screen (mockup 127): a file of the trades priced so far, gone when the run ends."""
    from bots.tradegenome_sentinel.publiclab import progress, testruns
    t = [0.0]
    p = progress.Progress(9, tmp_path, clock=lambda: t[0])
    p.start()
    seen = lambda: json.loads((tmp_path / "progress-9.json").read_text())  # noqa: E731
    assert seen() == {"phase": "reading", "day_ms": None, "share": None, "trades": []}
    p.trade(START, 812.456)
    assert seen()["trades"] == [], "at most one write a second"
    t[0] = 1.5
    p.trade(START + DAY, -300)
    assert seen() == {"phase": "trades", "day_ms": None, "share": None, "trades": [[START, 812.46], [START + DAY, -300.0]]}
    p.end()
    p.end()
    assert not list(tmp_path.iterdir())

    told = []

    class Tell(progress.Progress):
        def _write(self, force=False):
            told.append((self.now["phase"], len(self.now["trades"]), self.now["share"]))
    r = bench.bench(st(), "xau", None, now_ms=START + 120 * DAY, minutes_of=lambda mk, lo, hi: minutes(lo, hi), runs=5, progress=Tell(1, tmp_path))
    n = len(r["trades"])
    assert told[0] == ("trades", n, None) and told[1] == ("checking", n, 0.0) and len(told) == n + 1
    assert r["trades"] == bench.bench(st(), "xau", None, now_ms=START + 120 * DAY, minutes_of=lambda mk, lo, hi: minutes(lo, hi), runs=5)["trades"]

    during = []
    testruns.child({"id": 4, "ir_file": str(tmp_path / "gone.json"), "market": "xau"}, lambda *a: during.append((tmp_path / "progress-4.json").exists()) or [{}], folder=tmp_path)
    assert during == [True] and not (tmp_path / "progress-4.json").exists()


def test_a_later_trade_can_be_held_to_the_first_trades_way():
    """re-entry-1 (owner's video 2, 30 Dec 2026: "if stopped out, re-enter … in the original direction"): same_side keeps every
    later trade of the day on the first one's side; the other way waits for a start that fits."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    mins, t0 = _random_minutes(days=10, seed=11)
    base = ir_eval.past_ir(_pair_ir(), mins, since_ms=t0)["setups"]
    days = lambda xs: {x["entry_ms"] // DAY: [y["side"] for y in xs if y["entry_ms"] // DAY == x["entry_ms"] // DAY] for x in xs}  # noqa: E731
    assert any(len(set(v)) > 1 for v in days(base).values())  # the data has days with buys and sells
    same = ir_eval.past_ir(_pair_ir(day_limits={"same_side": True}), mins, since_ms=t0)["setups"]
    assert same and all(len(set(v)) == 1 for v in days(same).values())
    assert {d: v[0] for d, v in days(same).items()} == {d: v[0] for d, v in days(base).items()}  # each day's first trade unchanged
