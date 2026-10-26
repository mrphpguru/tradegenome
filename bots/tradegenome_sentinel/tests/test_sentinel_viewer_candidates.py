"""P5 acceptance (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §10 P5): the read-only candidate overlay of the P4 ledger.

- The server-side reader serves each candidate's own ledger records at their ledger times, for both modules, and
  invents nothing (synthetic ledger from the P4 fixtures; the real P4 run when present).
- The page's causality (static/candidates.js under Node): nothing after the replay time is shown, stepping back
  removes it, a future terminal state stays hidden, fact markers pass through untouched.
- Missing, tampered, malformed or unsupported ledgers are refused with a stated reason; the HTTP routes answer 503.
- Verdicts are new files in reviews/candidates/ only: the ledger, its summary, facts, snapshots, fact reviews and the
  module specs are byte-identical afterwards; minor / wrong only flag the spec for follow-up.
- The page keeps every existing control, the fact-marker legend and the session overlay.
"""
from __future__ import annotations

import hashlib
import json
import shutil
import subprocess
import threading
import urllib.error
import urllib.request
from datetime import date, datetime, timedelta, timezone
from http.server import ThreadingHTTPServer
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.tests import p4_fixtures as fx
from bots.tradegenome_sentinel.tests.p4_fixtures import e1, e1_at
from bots.tradegenome_sentinel.viewer import candidates as cv

PKG = Path(__file__).resolve().parents[1]
REPO = PKG.parents[1]
STATIC = PKG / "viewer" / "static"
CANDIDATES_JS = STATIC / "candidates.js"
FACTS = "0" * 64  # the fixture snapshot's facts hash
NODE = shutil.which("node")
needs_node = pytest.mark.skipif(NODE is None, reason="node not installed")


def write_run(root: Path, name: str = "p4_fixture") -> tuple[Path, object]:
    run = root / name
    run.mkdir(parents=True)
    e, _, _ = fx.run(e1(), e1_at("04:00"), e1_at("06:00"), ledger_path=run / "ledger.jsonl")
    summary = {"period": [e1_at("04:00").isoformat(), e1_at("06:00").isoformat()], "versions": e.versions,
               "ledger_sha256": hashlib.sha256((run / "ledger.jsonl").read_bytes()).hexdigest()}
    (run / "summary.json").write_text(json.dumps(summary, default=str), encoding="utf-8")
    return run, e


@pytest.fixture(scope="module")
def fixture_run(tmp_path_factory):
    root = tmp_path_factory.mktemp("research")
    run, e = write_run(root)
    return root, run, e, cv.CandidateLedger.load(run, FACTS)


def day_payload(ledger) -> dict:
    return json.loads(json.dumps(ledger.day(date(2026, 3, 4)), default=str))


def node(payload: dict, body: str):
    # evaluated as a classic script, as the browser loads it (the repo's package.json makes .js files ES modules)
    script = ('const C = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Candidates;")();'
              "const D = JSON.parse(require('fs').readFileSync(0, 'utf8'));"
              "const at = (s) => Date.parse(s + ':00Z') / 1000;" + body)
    out = subprocess.run([NODE, "-e", script, str(CANDIDATES_JS)], input=json.dumps(payload), capture_output=True,
                         encoding="utf-8",
                         text=True, check=True).stdout
    return json.loads(out)


# ---- the reader serves ledger records, both modules, at their times ------------------------------------------------

def test_both_modules_candidates_are_served_with_their_ledger_records_at_ledger_times(fixture_run):
    _, _, e, ledger = fixture_run
    d = ledger.day(date(2026, 3, 4))
    assert {c["module_id"] for c in d["candidates"]} == {"sweep_reclaim", "breakout_retest"}
    for c in e.candidates():
        served = next(x for x in d["candidates"] if x["id"] == c.id)
        moves = [(h["t"], h["state"], h["phase"], h["reason"]) for h in served["history"] if h["kind"] != "stay"
                 and h["kind"] != "held"]
        assert moves == [(int(h.at.timestamp()), h.state, h.phase, h.reason) for h in c.history]  # nothing invented
        assert served["detected"] == int(c.detected_at.timestamp()) and served["direction"] == c.direction
    ledger_lines = (fixture_run[1] / "ledger.jsonl").read_text(encoding="utf-8").splitlines()
    kinds = [json.loads(x)["type"] for x in ledger_lines]
    served_records = sum(len(c["history"]) for c in ledger.candidates.values())
    assert served_records == kinds.count("candidate") + kinds.count("transition") + kinds.count("stay") + kinds.count("held")
    assert len(d["assessments"]) == kinds.count("assessment")


def test_the_suggested_days_and_day_counts_come_from_the_ledger(fixture_run):
    _, _, e, ledger = fixture_run
    info = ledger.info()
    assert info["suggested"] == ["2026-03-04"] and info["days"][0]["setups"] == 1 and info["days"][0]["sr_setups"] == 1
    assert info["modules"]["sweep_reclaim"]["spec_doc"].endswith("13_MODULE_SWEEP_RECLAIM_SR_0_1.md")


# ---- causality on the page (candidates.js) -------------------------------------------------------------------------

@needs_node
def test_a_candidate_is_shown_only_as_the_ledger_recorded_it_at_the_replay_time(fixture_run):
    p = day_payload(fixture_run[3])
    out = node(p, '''
      const sr = D.candidates.find((c) => c.module_id === "sweep_reclaim" && c.history[0].phase === "take");
      const v = (s) => { const x = C.at(sr, at(s)); return x && [x.phase, x.state, x.levels && x.levels.entry_ref]; };
      process.stdout.write(JSON.stringify({before: v("2026-03-04T04:36"), detected: v("2026-03-04T04:39"),
        awaiting: v("2026-03-04T05:12"), actionable: v("2026-03-04T05:15"), back: v("2026-03-04T05:12"),
        err: C.validate(D)}));''')
    assert out["err"] is None
    assert out["before"] is None  # not detected yet: nothing at all
    assert out["detected"] == ["take", "DETECTED", None]
    assert out["awaiting"][:2] == ["zone_set", "AWAITING_CONFIRMATION"] and float(out["awaiting"][2]) == 4163.70
    assert out["actionable"][:2] == ["zone_retest", "ACTIONABLE"] and float(out["actionable"][2]) == 4166.0
    assert out["back"] == out["awaiting"]  # stepping back removes the later record and its levels


@needs_node
def test_a_future_terminal_state_and_its_marker_stay_hidden_until_the_replay_time(fixture_run):
    p = day_payload(fixture_run[3])
    out = node(p, '''
      const poi = D.candidates.find((c) => c.module_id === "sweep_reclaim" && c.history[0].phase !== "take");
      const m = (s) => C.markers(D.candidates, at(s)).filter((x) => x.id === poi.id).map((x) => x.text);
      const st = (s) => (C.at(poi, at(s)) || {}).state;
      process.stdout.write(JSON.stringify({early: [st("2026-03-04T04:42"), m("2026-03-04T04:42")],
        late: [st("2026-03-04T04:45"), m("2026-03-04T04:45")],
        hiddenEnded: C.visible(D.candidates, at("2026-03-04T04:45"), {sr: true, bo: true, ended: false}).some((v) => v.id === poi.id)}));''')
    assert out["early"] == ["DEVELOPING", ["sr CX"]]  # absorbed at 04:45: not known at 04:42
    assert out["late"] == ["INVALIDATED", ["sr CX", "sr ✕"]]
    assert out["hiddenEnded"] is False


@needs_node
def test_markers_and_engine_decisions_follow_play_step_and_seek_without_leaking(fixture_run):
    p = day_payload(fixture_run[3])
    out = node(p, '''
      const ts = []; for (let s = at("2026-03-04T04:00"); s <= at("2026-03-04T06:00"); s += 180) ts.push(s);
      const fwd = ts.map((t) => C.markers(D.candidates, t).length), rev = [...ts].reverse().map((t) => C.markers(D.candidates, t).length).reverse();
      const leak = ts.some((t) => C.markers(D.candidates, t).some((m) => m.t > t)
        || C.visible(D.candidates, t).some((v) => v.seen.some((h) => h.t > t)));
      const a = (s) => (C.assessmentAt(D.assessments, at(s)) || {}).decision || null;
      const times = C.eventTimes(D.candidates);
      process.stdout.write(JSON.stringify({fwd, rev, leak, d0: a("2026-03-04T00:00"), d1: a("2026-03-04T05:15"),
        d2: a("2026-03-04T05:12"), next: C.next(times, at("2026-03-04T05:06")), prev: C.prev(times, at("2026-03-04T05:06"))}));''')
    assert out["fwd"] == out["rev"]  # the same instant gives the same overlay, whichever way the clock arrived
    assert out["fwd"] == sorted(out["fwd"]) and out["fwd"][0] == 0 and not out["leak"]
    assert (out["d0"], out["d1"], out["d2"]) == (None, "SETUP", "WATCH")
    assert out["next"] == int(e1_at("05:15").timestamp()) and out["prev"] == int(e1_at("05:00").timestamp())


@needs_node
def test_fact_markers_pass_through_and_the_two_modules_look_different(fixture_run):
    p = day_payload(fixture_run[3])
    out = node(p, '''
      const facts = [{time: 5, text: "T"}, {time: 1, text: "S"}, {time: 9, text: "Z"}, {time: 5, text: "R"}, {time: 7, text: "F"}, {time: 8, text: "U"}];
      const cm = [{time: 5, text: "sr TK"}, {time: 2, text: "bo BK"}];
      const merged = C.merge(facts, cm);
      const kinds = C.markers(D.candidates, at("2026-03-04T06:00")).map((m) => [m.module_id, m.shape, m.color]);
      process.stdout.write(JSON.stringify({merged: merged.map((m) => m.text), facts: facts.map((m) => m.text),
        styles: [...new Set(kinds.map((k) => k.join("|")))].sort()}));''')
    assert out["facts"] == ["T", "S", "Z", "R", "F", "U"]  # the input list is not modified
    assert [x for x in out["merged"] if x in "TSZRFU"] == ["S", "T", "R", "F", "U", "Z"]  # every fact marker kept
    assert out["merged"] == ["S", "bo BK", "T", "R", "sr TK", "F", "U", "Z"]
    assert out["styles"] == ["breakout_retest|circle|#38bdf8", "sweep_reclaim|square|#e879f9"]


@needs_node
def test_malformed_payloads_are_refused_with_a_reason():
    out = node({}, '''
      const ok = {candidates: [], assessments: []};
      const c = (h, m = "sweep_reclaim") => ({candidates: [{id: "a", module_id: m, history: h}], assessments: []});
      process.stdout.write(JSON.stringify([C.validate(ok), C.validate(null), C.validate({error: "ledger refused"}),
        C.validate({candidates: {}}), C.validate(c([{kind: "seed", t: 1}], "trend_pullback")),
        C.validate(c([])), C.validate(c([{kind: "seed", t: 5}, {kind: "transition", t: 4}])),
        C.validate(c([{kind: "transition", t: 1}])), C.validate(c([{kind: "seed", t: 1}, {kind: "guess", t: 2}]))]));''')
    assert out[0] is None and out[2] == "ledger refused"
    assert all(isinstance(x, str) and x for x in out[1:])


# ---- refusals ------------------------------------------------------------------------------------------------------

def _copy(run: Path, tmp: Path) -> Path:
    dst = tmp / run.name
    shutil.copytree(run, dst)
    return dst


def _resign(run: Path) -> None:
    s = json.loads((run / "summary.json").read_text(encoding="utf-8"))
    s["ledger_sha256"] = hashlib.sha256((run / "ledger.jsonl").read_bytes()).hexdigest()
    (run / "summary.json").write_text(json.dumps(s), encoding="utf-8")


def _edit_line(run: Path, n: int, change) -> None:
    lines = (run / "ledger.jsonl").read_text(encoding="utf-8").splitlines()
    r = json.loads(lines[n])
    change(r)
    lines[n] = json.dumps(r)
    (run / "ledger.jsonl").write_text("\n".join(lines) + "\n", encoding="utf-8")


def test_missing_tampered_malformed_and_unsupported_ledgers_are_refused(fixture_run, tmp_path):
    root, run, _, _ = fixture_run
    with pytest.raises(cv.CandidateLedgerError, match="No P4 run"):
        cv.choose_run(FACTS, tmp_path / "empty")
    with pytest.raises(cv.CandidateLedgerError, match="snapshot"):
        cv.choose_run("f" * 64, root)
    assert cv.choose_run(FACTS, root) == run
    with pytest.raises(cv.CandidateLedgerError, match="other facts"):
        cv.CandidateLedger.load(run, "f" * 64)
    cases = {
        "tampered": (lambda r: (r / "ledger.jsonl").write_bytes((r / "ledger.jsonl").read_bytes() + b"\n"), "does not match"),
        "not_json": (lambda r: ((r / "ledger.jsonl").write_bytes(b"{oops\n"), _resign(r)), "not JSON"),
        "unknown_type": (lambda r: (_edit_line(r, 5, lambda x: x.update(type="guess")), _resign(r)), "unsupported record"),
        "missing_key": (lambda r: (_edit_line(r, 0, lambda x: x.pop("params_hash")), _resign(r)), "unsupported record"),
        "version": (lambda r: (_edit_line(r, 0, lambda x: x.update(version="sr-0.9")), _resign(r)), "Unsupported module"),
        "engine": (lambda r: (r / "summary.json").write_text(json.dumps({**json.loads((r / "summary.json").read_text()),
                   "versions": {**json.loads((r / "summary.json").read_text())["versions"], "engine": "eng-0.9"}})), "engine"),
        "no_summary": (lambda r: (r / "summary.json").write_text("{"), "cannot be read"),
    }
    for name, (break_it, msg) in cases.items():
        bad = _copy(run, tmp_path / name)
        break_it(bad)
        with pytest.raises(cv.CandidateLedgerError, match=msg):
            cv.CandidateLedger.load(bad, FACTS)


def test_the_http_routes_answer_503_with_the_reason_when_the_ledger_is_refused(fixture_run):
    from bots.tradegenome_sentinel.viewer import server

    class Refused:
        def ledger(self, name=None):
            raise cv.CandidateLedgerError("No P4 run with a ledger under X")

    class Loaded:
        def ledger(self, name=None):
            return fixture_run[3]

    for state, expect in ((Refused(), 503), (Loaded(), 200)):
        handler = type("H", (server.Handler,), {"state": state})
        httpd = ThreadingHTTPServer(("127.0.0.1", 0), handler)
        threading.Thread(target=httpd.serve_forever, daemon=True).start()
        try:
            for path in ("/api/candidates/meta", "/api/candidates/day?date=2026-03-04"):
                try:
                    r = urllib.request.urlopen(f"http://127.0.0.1:{httpd.server_port}{path}")
                    code, body = r.status, json.loads(r.read())
                except urllib.error.HTTPError as e:
                    code, body = e.code, json.loads(e.read())
                assert code == expect, (path, body)
                assert ("No P4 run" in body["error"]) if expect == 503 else "error" not in body
            js = urllib.request.urlopen(f"http://127.0.0.1:{httpd.server_port}/candidates.js").read()
            assert js == CANDIDATES_JS.read_bytes()
        finally:
            httpd.shutdown()


# ---- verdicts: new files only, nothing else changes ----------------------------------------------------------------

def _digest(paths) -> dict:
    return {str(p): hashlib.sha256(p.read_bytes()).hexdigest() for p in paths if p.is_file()}


def test_a_verdict_is_a_new_file_and_changes_no_ledger_fact_snapshot_review_or_spec(fixture_run, tmp_path):
    _, run, e, ledger = fixture_run
    protected = [run / "ledger.jsonl", run / "summary.json",
                 REPO / "docs/AiBot/TradeGenomeSentinel/13_MODULE_SWEEP_RECLAIM_SR_0_1.md",
                 REPO / "docs/AiBot/TradeGenomeSentinel/14_MODULE_BREAKOUT_RETEST_BO_0_1.md",
                 *(REPO / "storage/bot-sentinel/observer").rglob("*.json"),
                 *(REPO / "storage/bot-sentinel/reviews").glob("*.json"),
                 *(REPO / "storage/bot-sentinel/research").rglob("*.json")]
    before = _digest(protected)
    fact_reviews = sorted(p.name for p in (REPO / "storage/bot-sentinel/reviews").glob("*.json"))
    sr = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take")
    body = {"candidate_id": sr.id, "date": "2026-03-04", "notes": "zone looks right",
            "as_of_utc": e1_at("05:15").isoformat(), "mode": "replay"}
    root = tmp_path / "reviews" / "candidates"
    bo = next(c for c in e.candidates() if c.module_id == "breakout_retest")
    ok = cv.save_review({**body, "candidate_id": bo.id, "as_of_utc": e1_at("04:45").isoformat(), "verdict": "correct"},
                        ledger, root)
    minor = cv.save_review({**body, "verdict": "minor"}, ledger, root)
    with pytest.raises(cv.VerdictExists, match="write-once"):  # one verdict per candidate and run; no correction
        cv.save_review({**body, "verdict": "correct"}, ledger, root)
    assert ok["saved"] != minor["saved"] and len(list(root.glob("*.json"))) == 2
    assert (ok["spec_follow_up"], minor["spec_follow_up"]) == (False, True)
    rec = json.loads((root / minor["saved"]).read_text(encoding="utf-8"))
    assert rec["kind"] == "candidate_review" and rec["module"] == "sweep_reclaim@sr-0.1" and \
        rec["spec_doc"].endswith("13_MODULE_SWEEP_RECLAIM_SR_0_1.md") and rec["state_at_review"][:2] == ["ACTIONABLE", "zone_retest"]
    r = cv.reviews(root, ledger.run.name)
    assert r["latest"][sr.id]["verdict"] == "minor" and list(r["spec_follow_up"]) == [rec["spec_doc"]]
    assert cv.reviews(root)["latest"] == {}  # verdicts belong to a run
    poi = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.id != sr.id)
    for bad, msg in (({"verdict": "maybe"}, "verdict"), ({"verdict": "wrong", "mode": "live"}, "Replay"),
                     ({"verdict": "wrong", "candidate_id": "0" * 16}, "unknown"),
                     ({"verdict": "wrong", "candidate_id": poi.id, "as_of_utc": e1_at("04:00").isoformat()},
                      "not visible")):
        with pytest.raises(ValueError, match=msg):
            cv.save_review({**body, **bad}, ledger, root)
    assert len(list(root.glob("*.json"))) == 2
    assert _digest(protected) == before
    assert sorted(p.name for p in (REPO / "storage/bot-sentinel/reviews").glob("*.json")) == fact_reviews


def test_the_reader_opens_nothing_for_writing():
    """Every write goes through `_published`: an exclusive temp file, published by os.link (fails if the name exists),
    then that temp removed. Nothing else is opened for writing, renamed, replaced or deleted."""
    src = (PKG / "viewer" / "candidates.py").read_text(encoding="utf-8")
    assert src.count('open(tmp, "x"') == 1 and src.count("os.link(") == 1 and src.count(".unlink(") == 1
    assert "tmp.unlink()" in src and src.count("_published(root, name, record)") == 2
    assert '"w"' not in src and "write_text" not in src and "write_bytes" not in src
    assert ".rename(" not in src and "os.rename" not in src and "os.replace" not in src and ".replace(" not in src and "rmtree" not in src


# ---- the page keeps everything it had -------------------------------------------------------------------------------

def test_the_page_keeps_its_controls_fact_legend_and_session_overlay():
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    for el in ("modeReplay", "modeLive", "slider", "play", "back", "fwd", "cback", "cfwd", "replayHere", "toLive",
               "dayprev", "daynext", "calbtn", "days", "cfgbtn", "vol-on", "sess-on", "verdict", "save", "facts", "detail",
               "candpanel", "canddays", "candlist", "canddetail", "candprev", "candnext"):
        assert f'id="{el}"' in html, el
    assert html.index('src="/replay.js"') < html.index('src="/sessions.js"') < html.index('src="/candidates.js"') < \
        html.index('src="/app.js"')
    # doc 32: plain words on the chart (tradeview.js EVENT_WORD) with the old letters only as the no-module fallback
    assert "Markers are plain words (Taken, Swept, Run, Touched, Invalidated, Mitigated" in html
    assert 'text: TVOK ? TV.EVENT_WORD[e.kind] || e.kind : { taken: "T", sweep: "S", run: "R", sweep_failed: "F", sweep_unresolved: "U"' in app
    assert "touch: \"Z\"" in app and "candles.setMarkers(Candidates.merge(merged.map(" in app
    assert app.count("candles.setMarkers(") == 1  # fact markers are only ever set through the merge
    for hook in ('$("modeLive").onclick = enterLive', '$("play").onclick', '$("slider").oninput', '$("cfwd").onclick',
                 "initSessions();", "drawSessions()", '$("save").onclick'):
        assert hook in app, hook
    assert 'S.mode !== "live" && !!S.cands' in app  # no candidate is drawn in Live


@pytest.mark.skipif(not (REPO / "storage/bot-sentinel/research").exists(), reason="no P4 run on this machine")
def test_the_real_p4_run_loads_and_suggests_ten_review_days():
    sha = "dcd2bbfc5e78e8bf7eacbb9d4dcf0f1f0d81aef781df40f82876b6413dabb996"
    try:
        run = cv.choose_run(sha)
    except cv.CandidateLedgerError:
        pytest.skip("no P4 run over the lq-0.5 snapshot")
    ledger = cv.CandidateLedger.load(run, sha)
    info = ledger.info()
    assert len(info["suggested"]) == 10 and set(info["suggested"]) <= {d["date"] for d in info["days"]}
    assert sum(d["sr_setups"] for d in info["days"] if d["date"] in info["suggested"]) == \
        sum(d["sr_setups"] for d in info["days"])  # every sr SETUP day is among the suggestions
    d = ledger.day(date(2026, 3, 3))
    assert d["candidates"] and all(c["history"][0]["kind"] == "seed" for c in d["candidates"])
    assert all(a["t"] >= d["start"] and a["t"] <= d["end"] for a in d["assessments"])
