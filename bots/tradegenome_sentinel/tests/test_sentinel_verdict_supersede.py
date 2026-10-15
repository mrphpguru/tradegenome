"""Superseding candidate verdicts (viewer/candidates.py `supersede_review`, `_chain`, `_published`).

A correction is a new record that names the record it replaces (`supersedes`) and why (`supersede_reason`); the
original is never touched. The effective verdict is the end of the explicit chain; an inconsistent history (two first
verdicts, an orphan, a cycle, a verdict superseded twice) is a stated `conflict`, never an arbitrary pick. Names are
deterministic and published by os.link, so neither two first verdicts nor two successors of one record can exist,
whatever the concurrency. Synthetic runs from the P4 fixtures; no network, no database.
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

FACTS = "0" * 64
REPO = Path(__file__).resolve().parents[3]


def make_run(root: Path, name: str):
    run = root / name
    run.mkdir(parents=True)
    e, _, _ = fx.run(fx.e1(), fx.e1_at("04:00"), fx.e1_at("06:00"), mods=rp.modules("0.2"),
                     ledger_path=run / "ledger.jsonl")
    (run / "summary.json").write_text(json.dumps({
        "versions": e.versions, "period": ["2026-03-04", "2026-03-05"],
        "ledger_sha256": hashlib.sha256((run / "ledger.jsonl").read_bytes()).hexdigest()}, default=str), encoding="utf-8")
    return cv.CandidateLedger.load(run, FACTS)


@pytest.fixture(scope="module")
def runs(tmp_path_factory):
    root = tmp_path_factory.mktemp("research")
    return make_run(root, "p4_0000000000aa"), make_run(root, "p4_0000000000bb")  # identical candidate ids


def body(cid, verdict, notes="", **kw):
    return {"candidate_id": cid, "date": "2026-03-04", "verdict": verdict, "notes": notes,
            "as_of_utc": fx.e1_at("05:30").isoformat(), "mode": "replay", **kw}


def sup(cid, verdict, target, reason="the zone was misread", notes="", **kw):
    return body(cid, verdict, notes, supersedes=target, supersede_reason=reason, confirm=True, **kw)


def files(root):
    return {p.name: p.read_bytes() for p in sorted(root.iterdir())} if root.exists() else {}


def test_a_superseding_verdict_is_a_new_record_and_the_original_stays_byte_for_byte(runs, tmp_path):
    a, _ = runs
    root = tmp_path / "c"
    cid = sorted(a.candidates)[0]
    first = cv.save_review(body(cid, "correct", "looked fine"), a, root)["saved"]
    original = (root / first).read_bytes()
    out = cv.supersede_review(sup(cid, "minor", first, notes="zone edge off by a tick"), a, root)
    assert out["supersedes"] == first and out["saved"] != first and (root / first).read_bytes() == original
    rec = json.loads((root / out["saved"]).read_text(encoding="utf-8"))
    assert (rec["supersedes"], rec["supersede_reason"], rec["verdict"], rec["notes"]) == (
        first, "the zone was misread", "minor", "zone edge off by a tick")
    orig = json.loads(original)
    for k in ("candidate_id", "ledger_run", "module", "direction", "params_hash", "kind"):
        assert rec[k] == orig[k], k
    assert set(rec) - set(orig) == {"supersedes", "supersede_reason"}  # the whole schema change
    state = cv.reviews(root, a.run.name)["latest"][cid]
    assert (state["status"], state["verdict"], state["file"]) == ("ok", "minor", out["saved"])
    assert [h["id"] for h in state["history"]] == [first, out["saved"]]
    reg = cv.register(a, root)
    row = next(r for r in reg["rows"] if r["id"] == cid)
    assert (row["verdict"], row["history_len"], row["notes"]) == ("minor", 2, "zone edge off by a tick")
    c = reg["counts"]
    assert (c["reviewed"], c["correct"], c["minor"], c["superseded"], c["conflict"]) == (1, 0, 1, 1, 0)
    third = cv.supersede_review(sup(cid, "wrong", out["saved"], reason="second look"), a, root)["saved"]
    assert [h["id"] for h in cv.reviews(root, a.run.name)["latest"][cid]["history"]] == [first, out["saved"], third]
    assert cv.register(a, root)["counts"]["wrong"] == 1 and cv.register(a, root)["counts"]["reviewed"] == 1
    assert not [p for p in root.iterdir() if p.name.endswith(".tmp")]


def test_supersession_is_scoped_to_its_run_and_candidate_and_to_the_effective_record(runs, tmp_path):
    a, b = runs
    root = tmp_path / "c"
    cid, other = sorted(a.candidates)[:2]
    fa = cv.save_review(body(cid, "correct"), a, root)["saved"]
    fb = cv.save_review(body(cid, "wrong"), b, root)["saved"]  # the same id in another run: its own verdict
    fo = cv.save_review(body(other, "correct"), a, root)["saved"]
    before = files(root)
    with pytest.raises(cv.VerdictSupersede, match="not a verdict of this candidate"):
        cv.supersede_review(sup(cid, "minor", fb), a, root)  # another run's record
    with pytest.raises(cv.VerdictSupersede, match="not a verdict of this candidate"):
        cv.supersede_review(sup(cid, "minor", fo), a, root)  # another candidate's record
    with pytest.raises(cv.VerdictSupersede, match="no verdict in this run"):
        cv.supersede_review(sup(sorted(a.candidates)[2], "minor", fa), a, root)
    assert files(root) == before  # a refusal writes nothing
    s1 = cv.supersede_review(sup(cid, "minor", fa), a, root)["saved"]
    with pytest.raises(cv.VerdictSupersede, match="no longer the effective verdict"):
        cv.supersede_review(sup(cid, "wrong", fa), a, root)  # already superseded, not current
    assert cv.reviews(root, b.run.name)["latest"][cid]["verdict"] == "wrong"  # run b untouched
    assert cv.reviews(root, a.run.name)["latest"][cid]["file"] == s1


def test_a_correction_needs_a_reason_confirmation_a_named_record_and_a_supported_verdict(runs, tmp_path):
    a, _ = runs
    root = tmp_path / "c"
    cid = sorted(a.candidates)[0]
    first = cv.save_review(body(cid, "correct"), a, root)["saved"]
    before = files(root)
    for change, msg in (({"supersede_reason": ""}, "non-empty explanation"), ({"supersede_reason": "   "}, "non-empty"),
                        ({"supersede_reason": None}, "non-empty"), ({"confirm": False}, "confirmed explicitly"),
                        ({"confirm": "yes"}, "confirmed explicitly"), ({"supersedes": ""}, "record id"),
                        ({"supersedes": "../x.json"}, "record id"), ({"verdict": "maybe"}, "verdict must be one of"),
                        ({"verdict": "unreviewed"}, "verdict must be one of"), ({"mode": "live"}, "Replay")):
        with pytest.raises(ValueError, match=msg):
            cv.supersede_review({**sup(cid, "minor", first), **change}, a, root)
    assert files(root) == before


def test_ordinary_saves_stay_write_once_before_and_after_a_correction(runs, tmp_path):
    a, _ = runs
    root = tmp_path / "c"
    cid = sorted(a.candidates)[0]
    first = cv.save_review(body(cid, "correct"), a, root)["saved"]
    with pytest.raises(cv.VerdictExists, match="ordinary save never replaces"):
        cv.save_review(body(cid, "wrong"), a, root)
    cv.supersede_review(sup(cid, "minor", first), a, root)
    with pytest.raises(cv.VerdictExists, match="ordinary save never replaces"):
        cv.save_review(body(cid, "wrong"), a, root)
    assert len(files(root)) == 2


def test_concurrent_attempts_leave_exactly_one_successor_and_one_first_verdict(runs, tmp_path):
    a, _ = runs
    root = tmp_path / "c"
    cid, fresh = sorted(a.candidates)[:2]
    first = cv.save_review(body(cid, "correct"), a, root)["saved"]
    results, barrier = [], threading.Barrier(12)

    def attempt(fn, payload):
        barrier.wait()
        try:
            results.append(("ok", fn(payload, a, root)["saved"]))
        except (cv.VerdictExists, cv.VerdictSupersede) as e:
            results.append(("refused", type(e).__name__))
    threads = [threading.Thread(target=attempt, args=(cv.supersede_review, sup(cid, v, first, reason=f"r{i}")))
               for i, v in enumerate(["minor", "wrong"] * 3)]
    threads += [threading.Thread(target=attempt, args=(cv.save_review, body(fresh, v)))
                for v in ["correct", "minor", "wrong"] * 2]
    for t in threads:
        t.start()
    for t in threads:
        t.join()
    oks = [r for r in results if r[0] == "ok"]
    assert len(results) == 12 and len(oks) == 2  # one successor of `first`, one first verdict of `fresh`
    state = cv.reviews(root, a.run.name)["latest"]
    assert state[cid]["status"] == "ok" and len(state[cid]["history"]) == 2
    assert state[fresh]["status"] == "ok" and len(state[fresh]["history"]) == 1
    assert sorted(p.name for p in root.iterdir()) == sorted([first] + [r[1] for r in oks])  # no stray or temp file
    name = f"{a.run.name}_{fresh}.json"  # even with validation bypassed, publishing a taken name is refused
    kept = (root / name).read_bytes()
    with pytest.raises(cv.VerdictExists, match="same time"):
        cv._published(root, name, {"kind": "candidate_review", "verdict": "wrong"})
    assert (root / name).read_bytes() == kept and not [p for p in root.iterdir() if p.name.endswith(".tmp")]


def _write(root, name, run, cid, verdict, supersedes=None, saved="2026-10-14T10:00:00+00:00"):
    root.mkdir(parents=True, exist_ok=True)
    r = {"kind": "candidate_review", "saved_at": saved, "date": "2026-03-04", "candidate_id": cid,
         "module": "sweep_reclaim@sr-0.2", "params_hash": "x", "direction": "long", "verdict": verdict, "notes": "",
         "as_of_utc": "2026-03-04T05:30:00+00:00", "state_at_review": ["A", "b", "c"], "spec_doc": "13_x.md",
         "spec_follow_up": False, "ledger_run": run, "ledger_sha256": "x"}
    if supersedes:
        r.update(supersedes=supersedes, supersede_reason="test")
    (root / name).write_text(json.dumps(r), encoding="utf-8")


@pytest.mark.parametrize("shape, problem", [
    ("two_roots", "2 first verdicts"),
    ("orphan", "does not exist"),
    ("double_successor", "superseded by more than one"),
    ("cycle", "no first verdict"),
    ("cycle_beside_root", "outside the supersession chain"),
])
def test_inconsistent_histories_are_reported_as_conflicts_never_resolved(runs, tmp_path, shape, problem):
    a, _ = runs
    root, run = tmp_path / "c", a.run.name
    cid = sorted(a.candidates)[0]
    w = lambda n, v, s=None: _write(root, n, run, cid, v, s)
    if shape == "two_roots":
        w("r1.json", "correct"); w("r2.json", "wrong")
    elif shape == "orphan":
        w("r1.json", "correct"); w("s1.json", "minor", "missing.json")
    elif shape == "double_successor":
        w("r1.json", "correct"); w("s1.json", "minor", "r1.json"); w("s2.json", "wrong", "r1.json")
    elif shape == "cycle":
        w("s1.json", "minor", "s2.json"); w("s2.json", "wrong", "s1.json")
    else:
        w("r1.json", "correct"); w("s1.json", "minor", "s2.json"); w("s2.json", "wrong", "s1.json")
    state = cv.reviews(root, run)["latest"][cid]
    assert state["status"] == "conflict" and problem in state["problem"] and state["verdict"] == "conflict"
    assert state["file"] is None and len(state["history"]) == len(list(root.glob("*.json")))
    reg = cv.register(a, root)
    assert next(r for r in reg["rows"] if r["id"] == cid)["verdict"] == "conflict"
    assert (reg["counts"]["conflict"], reg["counts"]["reviewed"]) == (1, 0)
    before = files(root)
    for target in [p.name for p in root.glob("*.json")]:
        with pytest.raises(cv.VerdictSupersede, match="inconsistent"):
            cv.supersede_review(sup(cid, "correct", target), a, root)
    with pytest.raises(cv.VerdictExists):
        cv.save_review(body(cid, "correct"), a, root)
    assert files(root) == before


def test_a_legacy_record_is_read_as_a_first_verdict_and_can_be_superseded(runs, tmp_path):
    a, _ = runs
    root = tmp_path / "c"
    cid = sorted(a.candidates)[0]
    legacy = f"2026-03-04_{cid}_20261014T100000000000.json"  # the pre-2026-10-14 naming
    _write(root, legacy, a.run.name, cid, "correct")
    kept = (root / legacy).read_bytes()
    assert cv.reviews(root, a.run.name)["latest"][cid]["file"] == legacy
    new = cv.supersede_review(sup(cid, "wrong", legacy), a, root)["saved"]
    assert (root / legacy).read_bytes() == kept and cv.reviews(root, a.run.name)["latest"][cid]["file"] == new


def test_the_http_route_records_corrections_and_answers_refusals(runs, tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.viewer import server
    a, _ = runs
    monkeypatch.setattr(cv, "REVIEWS", tmp_path / "c")

    class State:
        def ledger(self, name=None):
            return a

    httpd = ThreadingHTTPServer(("127.0.0.1", 0), type("H", (server.Handler,), {"state": State()}))
    threading.Thread(target=httpd.serve_forever, daemon=True).start()

    def post(path, data):
        req = urllib.request.Request(f"http://127.0.0.1:{httpd.server_port}{path}", data=json.dumps(data).encode(),
                                     headers={"Content-Type": "application/json"})
        try:
            r = urllib.request.urlopen(req)
            return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read())
    try:
        cid = sorted(a.candidates)[0]
        code, first = post("/api/candidate-review", body(cid, "correct"))
        assert code == 200
        code, out = post("/api/candidate-review/supersede", sup(cid, "minor", first["saved"]))
        assert code == 200 and out["supersedes"] == first["saved"]
        code, again = post("/api/candidate-review/supersede", sup(cid, "wrong", first["saved"]))
        assert code == 409 and again["supersede_refused"] and "no longer the effective" in again["error"]
        assert post("/api/candidate-review/supersede", sup(cid, "wrong", out["saved"], reason=""))[0] == 400
        assert post("/api/candidate-review/supersede", [1, 2])[0] == 400
        assert post("/api/candidate-review", body(cid, "wrong"))[0] == 409
    finally:
        httpd.shutdown()


def test_the_page_offers_supersession_separately_from_the_ordinary_save():
    app = (REPO / "bots/tradegenome_sentinel/viewer/static/app.js").read_text(encoding="utf-8")
    for hook in ("Supersede verdict…", "/api/candidate-review/supersede", "I confirm this new verdict replaces the current one",
                 "Why is the earlier verdict being corrected? (required)", "supReady()", "Verdict history (",
                 '<div class="${saved ? "locked" : ""}">', "verdictState(saved)", "↻"):
        assert hook in app, hook
    assert 'option value="conflict"' in (REPO / "bots/tradegenome_sentinel/viewer/static/index.html").read_text(encoding="utf-8")


FROZEN_LEDGERS = {"p4_7450d0eebdb9": "5c886295d56ecc9f27c7ece7c7d075862fda107b6d397236e7e34e77a74cbafe",
                  "p4_5578c0e3c26b": "bdbd888bf0e77d0dd3d351ac9200c1098e370c699ef4dcaf61fc6fd4596fbc63"}


def test_every_real_verdict_is_a_valid_record_of_a_real_run_and_both_development_ledgers_are_unchanged():
    """P5 review has begun, so real verdicts exist. Nothing else may sit in the folder: every file is a write-once
    `candidate_review` named after its run and candidate (or a superseding record named after its target), recorded
    against a real run's ledger hash, for a candidate of that ledger with its module version, and every candidate's
    history resolves without a conflict. A test that wrote into the real folder fails here, as before."""
    research = REPO / "storage/bot-sentinel/research"
    for run, sha in FROZEN_LEDGERS.items():
        led = research / run / "ledger.jsonl"
        if led.exists():
            assert hashlib.sha256(led.read_bytes()).hexdigest() == sha, run
            assert json.loads((research / run / "summary.json").read_text(encoding="utf-8"))["ledger_sha256"] == sha
    root = REPO / "storage/bot-sentinel/reviews/candidates"
    files = sorted(root.iterdir()) if root.exists() else []
    ledgers: dict[str, dict | None] = {}
    for p in files:
        assert p.is_file() and p.suffix == ".json" and not p.name.startswith("."), p.name
        r = json.loads(p.read_text(encoding="utf-8"))
        run, cid = r["ledger_run"], r["candidate_id"]
        assert r["kind"] == "candidate_review" and r["verdict"] in cv.VERDICTS, p.name
        assert r["spec_follow_up"] is (r["verdict"] in ("minor", "wrong")), p.name
        summary = research / run / "summary.json"
        assert summary.exists(), f"{p.name}: no run {run}"
        sha = json.loads(summary.read_text(encoding="utf-8"))["ledger_sha256"]
        assert r["ledger_sha256"] == sha and FROZEN_LEDGERS.get(run, sha) == sha, p.name
        expected = f"{run}_{cid}.json" if not r.get("supersedes") else \
            f"{run}_{cid}_s{hashlib.sha256(r['supersedes'].encode()).hexdigest()[:16]}.json"
        assert p.name == expected, p.name
        if run not in ledgers:
            led = research / run / "ledger.jsonl"
            ledgers[run] = None if not led.exists() else {
                c["candidate"]["id"]: f"{c['candidate']['module_id']}@{c['candidate']['module_version']}"
                for c in map(json.loads, led.read_text(encoding="utf-8").splitlines()) if c["type"] == "candidate"}
        if ledgers[run] is not None:
            assert ledgers[run].get(cid) == r["module"], p.name
    for run in {json.loads(p.read_text(encoding="utf-8"))["ledger_run"] for p in files}:
        latest = cv.reviews(root, run)["latest"]
        assert latest and all(v["status"] == "ok" for v in latest.values()), run
