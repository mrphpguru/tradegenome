"""P5 review register: every candidate of a run with its verdict, read from the run's ledger and the write-once
verdict files (viewer/candidates.py `register`, `reviews`, `save_review`; `/api/candidates/register`).

- the register lists exactly the run's ledger candidates; reviewed / unreviewed / verdict counts follow the files;
- verdicts and notes belong to one run: the same candidate id in another run never shows them;
- a verdict is write-once per candidate and run (409 over HTTP); unsupported verdicts are refused;
- an empty or missing review directory and a run with no verdicts render as all `unreviewed`;
- the page carries the register, its filters and its navigation; existing controls are unchanged.
Synthetic runs from the P4 fixtures; no network, no database.
"""
from __future__ import annotations

import hashlib
import json
import threading
import urllib.error
import urllib.request
from http.server import ThreadingHTTPServer
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.research import replay as rp
from bots.tradegenome_sentinel.tests import p4_fixtures as fx
from bots.tradegenome_sentinel.viewer import candidates as cv

STATIC = Path(__file__).resolve().parents[1] / "viewer" / "static"
FACTS = "0" * 64


def make_run(root: Path, name: str, version: str = "0.2"):
    run = root / name
    run.mkdir(parents=True)
    e, _, _ = fx.run(fx.e1(), fx.e1_at("04:00"), fx.e1_at("06:00"), mods=rp.modules(version),
                     ledger_path=run / "ledger.jsonl")
    (run / "summary.json").write_text(json.dumps({
        "versions": e.versions, "period": ["2026-03-04", "2026-03-05"],
        "ledger_sha256": hashlib.sha256((run / "ledger.jsonl").read_bytes()).hexdigest()}, default=str), encoding="utf-8")
    return cv.CandidateLedger.load(run, FACTS), e


@pytest.fixture(scope="module")
def runs(tmp_path_factory):
    root = tmp_path_factory.mktemp("research")
    a, e = make_run(root, "p4_00000000000a")
    b, _ = make_run(root, "p4_00000000000b")  # the same modules and data: the same candidate ids as run a
    return root, a, b, e


def body(cid, verdict, notes="", at="05:30"):
    return {"candidate_id": cid, "date": "2026-03-04", "verdict": verdict, "notes": notes,
            "as_of_utc": fx.e1_at(at).isoformat(), "mode": "replay"}


def test_the_register_lists_exactly_the_runs_ledger_candidates_and_all_start_unreviewed(runs, tmp_path):
    _, a, _, e = runs
    reg = cv.register(a, tmp_path / "missing")  # no review directory at all
    assert [r["id"] for r in reg["rows"]] == [c.id for c in sorted(e.candidates(), key=lambda c: (c.detected_at, c.id))]
    assert reg["counts"]["total"] == len(a.candidates) == len(e.candidates())
    assert (reg["counts"]["reviewed"], reg["counts"]["unreviewed"]) == (0, len(e.candidates()))
    assert {r["verdict"] for r in reg["rows"]} == {"unreviewed"} and reg["modules"] == {"sweep_reclaim": "sr-0.2",
                                                                                         "breakout_retest": "bo-0.2"}
    (tmp_path / "empty").mkdir()
    assert cv.register(a, tmp_path / "empty")["counts"]["reviewed"] == 0
    sr = next(r for r in reg["rows"] if r["module_id"] == "sweep_reclaim" and r["setup_at"] is not None)
    assert (sr["final_state"], sr["verdict"], sr["notes"], sr["saved_at"]) == ("ACTIONABLE", "unreviewed", "", None)
    assert reg["counts"]["setups"] == sum(r["setup_at"] is not None for r in reg["rows"]) == 1


def test_counts_verdicts_and_notes_follow_the_files_and_stay_in_their_run(runs, tmp_path):
    _, a, b, e = runs
    root = tmp_path / "candidates"
    ids = [r["id"] for r in cv.register(a, root)["rows"]]
    assert ids == [r["id"] for r in cv.register(b, root)["rows"]]  # identical candidate ids across the two runs
    cv.save_review(body(ids[0], "correct", "matches the spec"), a, root)
    cv.save_review(body(ids[1], "minor", "zone edge looks off"), a, root)
    cv.save_review(body(ids[2], "wrong"), a, root)
    ra, rb = cv.register(a, root), cv.register(b, root)
    c = ra["counts"]
    assert (c["reviewed"], c["unreviewed"], c["correct"], c["minor"], c["wrong"]) == (3, len(ids) - 3, 1, 1, 1)
    row = {r["id"]: r for r in ra["rows"]}
    assert (row[ids[1]]["verdict"], row[ids[1]]["notes"]) == ("minor", "zone edge looks off") and row[ids[1]]["saved_at"]
    assert rb["counts"]["reviewed"] == 0 and {r["verdict"] for r in rb["rows"]} == {"unreviewed"}  # no leakage
    assert cv.reviews(root, b.run.name)["latest"] == {} and len(cv.reviews(root, a.run.name)["latest"]) == 3
    cv.save_review(body(ids[0], "wrong", "seen differently in run b"), b, root)  # the same id, another run: allowed
    assert cv.register(a, root)["counts"]["wrong"] == 1 and cv.register(b, root)["counts"]["wrong"] == 1
    assert {r["id"]: r["verdict"] for r in cv.register(a, root)["rows"]}[ids[0]] == "correct"
    assert sum(r["module_id"] == "sweep_reclaim" for r in ra["rows"]) == ra["counts"]["by_module"]["sweep_reclaim"]["total"]


def test_a_verdict_is_write_once_and_unsupported_verdicts_are_refused(runs, tmp_path):
    _, a, _, _ = runs
    root = tmp_path / "candidates"
    cid = next(iter(a.candidates))
    first = cv.save_review(body(cid, "correct", "first look"), a, root)
    before = {p.name: p.read_bytes() for p in root.glob("*.json")}
    for v in ("wrong", "minor", "correct"):
        with pytest.raises(cv.VerdictExists, match="write-once"):
            cv.save_review(body(cid, v, "second thoughts"), a, root)
    assert {p.name: p.read_bytes() for p in root.glob("*.json")} == before  # nothing written, nothing changed
    assert cv.reviews(root, a.run.name)["latest"][cid]["file"] == first["saved"]
    other = list(a.candidates)[1]
    for v in ("", "maybe", "CORRECT", "unreviewed", None):
        with pytest.raises(ValueError, match="verdict must be one of"):
            cv.save_review(body(other, v), a, root)
    stray = dict(json.loads((root / first["saved"]).read_text(encoding="utf-8")))
    stray.pop("ledger_run")
    (root / "2026-03-04_runless.json").write_text(json.dumps(stray), encoding="utf-8")
    assert cv.register(a, root)["counts"]["reviewed"] == 1  # a record without a run matches no run


def test_the_http_routes_serve_the_register_and_refuse_a_second_verdict(runs, tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.viewer import server
    _, a, b, _ = runs
    monkeypatch.setattr(cv, "REVIEWS", tmp_path / "candidates")

    class State:
        def ledger(self, name=None):
            return {None: a, a.run.name: a, b.run.name: b}[name]

    httpd = ThreadingHTTPServer(("127.0.0.1", 0), type("H", (server.Handler,), {"state": State()}))
    threading.Thread(target=httpd.serve_forever, daemon=True).start()
    base = f"http://127.0.0.1:{httpd.server_port}"

    def call(path, data=None):
        req = urllib.request.Request(base + path, data=None if data is None else json.dumps(data).encode(),
                                     headers={"Content-Type": "application/json"})
        try:
            r = urllib.request.urlopen(req)
            return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read())
    try:
        code, reg = call(f"/api/candidates/register?run={b.run.name}")
        assert code == 200 and reg["run"] == b.run.name and reg["counts"]["total"] == len(b.candidates)
        cid = reg["rows"][0]["id"]
        assert call("/api/candidate-review", {**body(cid, "minor", "via http"), "ledger_run": b.run.name})[0] == 200
        code, again = call("/api/candidate-review", {**body(cid, "correct"), "ledger_run": b.run.name})
        assert code == 409 and again["exists"] and "write-once" in again["error"]
        _, reg = call(f"/api/candidates/register?run={b.run.name}")
        assert reg["counts"]["minor"] == 1 and reg["rows"][0]["notes"] == "via http"
        _, other = call(f"/api/candidates/register?run={a.run.name}")
        assert other["counts"]["reviewed"] == 0
        _, day = call(f"/api/candidates/day?date=2026-03-04&run={a.run.name}")
        assert day["reviews"] == {}  # the candidate panel of run a shows no verdict from run b
    finally:
        httpd.shutdown()


def test_the_page_carries_the_register_filters_and_navigation():
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    for el in ("candreg", "regpop", "regrun", "regmod", "regverd", "regsetup", "regq", "regclose", "regcounts",
               "regtable", "modeReplay", "modeLive", "slider", "play", "cfgbtn", "candrun", "canddays", "verdict", "save"):
        assert f'id="{el}"' in html, el
    for v in ("unreviewed", "correct", "minor", "wrong"):
        assert f'<option value="{v}">' in html
    for hook in ("function openRegister", "function openRegisterRow", "function loadRegister", "/api/candidates/register",
                 "S.regOpen", "Verdicts are write-once", 'e.target.id === "cregback"', "initRegister();",
                 "initSessions();", 'candles.setMarkers(Candidates.merge(', 'cmarks));'):  # trade-view chips (merged) + candidates
        assert hook in app, hook
