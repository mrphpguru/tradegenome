"""P6 Trade Review in the replay viewer (viewer/p6review.py, viewer/static/p6review.js; 11_LIVE_VIEWER.md §9).

- The five SIM-OW-1 trades of p6_682c7a465b785170 map exactly to their P4 candidates (id, ledger_seq, SETUP, levels).
- A hash mismatch, a wrong folder name, a missing / non-trade record or a date outside development is refused.
- Search, Previous / Next, entry / exit days and candle positions, and causal visibility (under Node).
- Review records are append-only, the latest is the current result, and nothing is written outside the review folder.
- The P6 run and every frozen P4/P5 artefact are byte-identical before and after.
"""
from __future__ import annotations

import hashlib
import json
import re
import shutil
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.viewer import p6review as pr

UTC = timezone.utc
PKG = Path(__file__).resolve().parents[1]
REPO = PKG.parents[1]
P6R_JS = PKG / "viewer" / "static" / "p6review.js"
NODE = shutil.which("node")
needs_node = pytest.mark.skipif(NODE is None, reason="node not installed")
REAL_RUN = pr.RESEARCH / pr.RUN_NAME
REAL_LEDGER = pr.RESEARCH / "p4_fbb36b5102a1" / "ledger.jsonl"
needs_real = pytest.mark.skipif(not (REAL_RUN.exists() and REAL_LEDGER.exists()),
                                reason="the P6 run or the P4 ledger is not on this machine")


def iso(s: str) -> str:
    return datetime.fromisoformat(s).replace(tzinfo=UTC).isoformat()


def sim_record(cid="a" * 16, C="2026-03-03T10:00", exit_bar="2026-03-03T10:30", seq=0, module="sweep_reclaim@sr-0.2",
               direction="long", ledger_seq=7, kind="trade", variant="base", book=None):
    book = book or pr.MODULE_BOOKS[module.split("@")[0]]
    t0 = datetime.fromisoformat(C).replace(tzinfo=UTC)
    xb = datetime.fromisoformat(exit_bar).replace(tzinfo=UTC)
    return {"type": "sim", "seq": seq, "variant": variant, "book": book, "candidate": cid, "module": module,
            "direction": direction, "kind": kind, "ledger_seq": ledger_seq, "C": t0.isoformat(),
            "A": (t0 + timedelta(seconds=20)).isoformat(), "entry": {"at": (t0 + timedelta(minutes=1)).isoformat(),
                                                                    "price": "1000"},
            "exit": {"at_bar_open": xb.isoformat(), "known_at": (xb + timedelta(minutes=1)).isoformat(),
                     "price": "1020", "reason": "target", "ambiguous": False, "gap_fill": False,
                     "gap_through_target": False},
            "levels_at_C": {"entry_ref": "999", "stop": "990", "targets": [{"price": "1020", "basis": "f"}]},
            "one_r": "10", "room_at_fill": "20", "bars_held": 30, "gross": {"r": "2"},
            "rows": [{"fee_model": "coindcx-fee-1", "slippage_per_fill": "0.10", "net_r": "1.9"}], "labels": {}}


def write_run(root: Path, records, plan_hash="0123456789abcdef", ledger_run="p4_fixture", ledger_sha="0" * 64) -> Path:
    run = root / f"p6_{plan_hash}"
    run.mkdir(parents=True)
    files = {"plan.json": json.dumps({"inputs": {"ledger_run": ledger_run, "ledger_sha256": ledger_sha}}).encode(),
             "sim.jsonl": "".join(json.dumps(r) + "\n" for r in records).encode(),
             "metrics.json": b"{}\n"}
    for n, b in files.items():
        (run / n).write_bytes(b)
    manifest = {"plan_hash": plan_hash, "sim_version": "sim-0.1",
                "files": {n: hashlib.sha256(b).hexdigest() for n, b in files.items()}}
    (run / "manifest.json").write_text(json.dumps(manifest), encoding="utf-8")
    return run


def load(run, ids=("a" * 16,), root=None, **kw):
    return pr.P6Review.load(run, ids=ids, review_root=root or run.parent / "reviews_out", ledger_dir=None, **kw)


# ---- refusals ---------------------------------------------------------------------------------------------------

def test_a_valid_fixture_run_is_served(tmp_path):
    r = load(write_run(tmp_path, [sim_record()]))
    t = r.trades[0]
    assert (t["day"], t["entry"]["close"] - t["entry"]["at"], t["exit"]["reason"]) == ("2026-03-03", 60, "target")
    assert r.payload()["status"] == pr.PENDING and "pending" in pr.PENDING


@pytest.mark.parametrize("name", ["sim.jsonl", "plan.json", "metrics.json"])
def test_hash_mismatch_is_refused(tmp_path, name):
    run = write_run(tmp_path, [sim_record()])
    with open(run / name, "ab") as f:
        f.write(b" ")
    with pytest.raises(pr.P6ReviewError, match="sha256 differs"):
        load(run)


def test_a_folder_not_named_by_its_plan_hash_is_refused(tmp_path):
    run = write_run(tmp_path, [sim_record()])
    moved = run.rename(tmp_path / "p6_ffffffffffffffff")
    with pytest.raises(pr.P6ReviewError, match="folder name"):
        load(moved)


@pytest.mark.parametrize("records,match", [
    ([], "found 0"),
    ([sim_record(), sim_record(seq=1)], "found 2"),
    ([sim_record(kind="blocked")], "closed trade"),
    ([sim_record(variant="S:no_limits")], "found 0"),
    ([sim_record(book="book:combined")], "found 0"),
])
def test_missing_duplicate_or_non_trade_records_are_refused(tmp_path, records, match):
    with pytest.raises(pr.P6ReviewError, match=match):
        load(write_run(tmp_path, records))


@pytest.mark.parametrize("C,exit_bar", [("2026-06-23T18:00", "2026-06-23T18:30"),  # exit known 18:31 > dev end
                                        ("2026-06-24T03:00", "2026-06-24T03:10"),  # validation
                                        ("2026-08-20T03:00", "2026-08-20T03:10"),  # holdout
                                        ("2026-02-18T10:00", "2026-02-18T10:10")])  # warm-up
def test_dates_outside_development_are_refused(tmp_path, C, exit_bar):
    with pytest.raises(pr.P6ReviewError, match="outside the development period"):
        load(write_run(tmp_path, [sim_record(C=C, exit_bar=exit_bar)]))


def ledger_lines(cid="a" * 16, seq=7, t="2026-03-03T10:00", stop="990", direction="long"):
    cand = {"type": "candidate", "candidate": {"id": cid, "module_id": "sweep_reclaim", "module_version": "sr-0.2",
                                               "direction": direction}}
    act = {"type": "transition", "candidate": cid, "seq": seq, "t": iso(t), "to": ["ACTIONABLE", "zone_retest"],
           "levels": {"entry_ref": "999", "stop": stop, "targets": [{"price": "1020", "basis": "f"}]}}
    return [cand, act]


@pytest.mark.parametrize("change,ok", [({}, True), ({"seq": 8}, False), ({"t": "2026-03-03T10:03"}, False),
                                       ({"stop": "989"}, False), ({"direction": "short"}, False),
                                       ({"cid": "b" * 16}, False)])
def test_the_mapping_to_the_p4_candidate_is_checked(tmp_path, change, ok):
    ledger = tmp_path / "p4_fixture" / "ledger.jsonl"
    ledger.parent.mkdir()
    ledger.write_text("".join(json.dumps(x) + "\n" for x in ledger_lines(**change)), encoding="utf-8")
    sha = hashlib.sha256(ledger.read_bytes()).hexdigest()
    run = write_run(tmp_path, [sim_record()], ledger_sha=sha)
    call = lambda: pr.P6Review.load(run, ids=("a" * 16,), review_root=tmp_path / "out", ledger_dir=tmp_path)
    if ok:
        assert call().trades[0]["ledger_seq"] == 7
    else:
        with pytest.raises(pr.P6ReviewError):
            call()


def test_a_ledger_other_than_the_one_the_run_names_is_refused(tmp_path):
    ledger = tmp_path / "p4_fixture" / "ledger.jsonl"
    ledger.parent.mkdir()
    ledger.write_text("".join(json.dumps(x) + "\n" for x in ledger_lines()), encoding="utf-8")
    run = write_run(tmp_path, [sim_record()], ledger_sha="f" * 64)
    with pytest.raises(pr.P6ReviewError, match="differs from the one the P6 run names"):
        pr.P6Review.load(run, ids=("a" * 16,), review_root=tmp_path / "out", ledger_dir=tmp_path)


# ---- append-only reviews ----------------------------------------------------------------------------------------

def test_reviews_are_append_only_and_the_latest_is_current(tmp_path):
    run = write_run(tmp_path, [sim_record()])
    root = tmp_path / "p6-reviews"
    r = load(run, root=root)
    run_before = {p.name: p.read_bytes() for p in run.iterdir()}
    a = r.save({"run": run.name, "candidate": "a" * 16, "result": "pass", "notes": "entry bar open matches"})
    first = (root / run.name / a["saved"]).read_bytes()
    b = r.save({"run": run.name, "candidate": "a" * 16, "result": "discrepancy", "notes": "exit bar differs"})
    h = b["history"]
    assert [x["result"] for x in h["records"]] == ["pass", "discrepancy"] and h["latest"]["result"] == "discrepancy"
    assert (root / run.name / a["saved"]).read_bytes() == first  # the earlier record is untouched
    assert len(list((root / run.name).glob("*.json"))) == 2 and not list((root / run.name).glob("*.tmp"))
    assert {p.name: p.read_bytes() for p in run.iterdir()} == run_before  # nothing written into the P6 run
    rec = json.loads(first)
    assert rec["expected"]["exit"]["price"] == "1020" and rec["sim_sha256"] == r.manifest["files"]["sim.jsonl"]
    (root / run.name / f"{'a' * 16}_zzzz.json").write_text("not json", encoding="utf-8")
    h2 = r.history("a" * 16)
    assert h2["latest"]["result"] == "discrepancy" and h2["errors"][0]["record"].endswith("_zzzz.json")


@pytest.mark.parametrize("body,match", [
    ({"result": "maybe"}, "result must be"),
    ({"candidate": "b" * 16}, "unknown trade"),
    ({"candidate": "../etc"}, "unknown trade"),
    ({"run": "p6_other"}, "must name run"),
    ({"notes": "x" * 4001}, "notes must be"),
])
def test_invalid_reviews_are_refused_and_write_nothing(tmp_path, body, match):
    run = write_run(tmp_path, [sim_record()])
    root = tmp_path / "p6-reviews"
    r = load(run, root=root)
    with pytest.raises(ValueError, match=match):
        r.save({"run": run.name, "candidate": "a" * 16, "result": "pass", "notes": "", **body})
    assert not list(root.rglob("*.json"))


def test_review_storage_is_outside_the_p5_verdicts_and_the_run():
    assert pr.REVIEW_ROOT.name == "p6-reviews" and pr.REVIEW_ROOT.parent.name == "bot-sentinel"
    assert "reviews" not in pr.REVIEW_ROOT.relative_to(pr.REPO).parts[:-1]
    assert pr.RESEARCH not in pr.REVIEW_ROOT.parents


# ---- the real run ----------------------------------------------------------------------------------------------

def frozen_hashes() -> dict:
    root = pr.REPO / "storage/bot-sentinel"
    files = sorted(REAL_RUN.iterdir()) + sorted((root / "research").glob("p4_*/ledger.jsonl")) \
        + sorted((root / "research").glob("p4_*/summary.json")) + sorted((root / "observer/0c6c9a4616ea").glob("*.json")) \
        + sorted(p for p in (root / "reviews").rglob("*") if p.is_file())
    return {p.as_posix(): pr.sha256(p) for p in files}


@pytest.fixture(scope="module")
def real(tmp_path_factory):
    before = frozen_hashes()
    real_reviews = sorted(p.name for p in pr.REVIEW_ROOT.rglob("*")) if pr.REVIEW_ROOT.exists() else []
    root = tmp_path_factory.mktemp("p6-reviews")
    r = pr.P6Review.load(review_root=root)
    return {"r": r, "root": root, "before": before, "real_reviews": real_reviews}


@needs_real
def test_real_the_five_trades_map_exactly_to_the_p6_run_and_the_p4_ledger(real):
    r = real["r"]
    assert [t["id"] for t in r.trades] == list(pr.SIM_OW_1)
    sim = {}
    for line in open(REAL_RUN / "sim.jsonl", encoding="utf-8"):
        x = json.loads(line)
        if x["variant"] == "base" and x["candidate"] in pr.SIM_OW_1 and x["book"] in pr.MODULE_BOOKS.values():
            sim[x["candidate"]] = x
    p4 = {}
    for line in open(REAL_LEDGER, encoding="utf-8"):
        x = json.loads(line)
        if x["type"] == "transition" and x["candidate"] in pr.SIM_OW_1 and x["to"][0] == "ACTIONABLE":
            p4[x["candidate"]] = x
    for t in r.trades:
        s, a = sim[t["id"]], p4[t["id"]]
        assert (t["sim_seq"], t["ledger_seq"], t["book"]) == (s["seq"], a["seq"], s["book"])
        assert t["C"] == int(datetime.fromisoformat(a["t"]).timestamp()) and s["levels_at_C"] == a["levels"]
        assert (t["stop"], t["target"]) == (a["levels"]["stop"], a["levels"]["targets"][0]["price"])
        assert (t["entry"]["price"], t["exit"]["price"], t["exit"]["reason"]) == (
            s["entry"]["price"], s["exit"]["price"], s["exit"]["reason"])
    assert {t["book"] for t in r.trades} == {"book:sweep_reclaim", "book:breakout_retest"}


@needs_real
def test_real_the_ids_are_the_review_sheet_ids():
    text = pr.SHEET.read_text(encoding="utf-8")
    picked = re.findall(r"^\| \d \| `([0-9a-f]{16})` \|", text, flags=re.M)
    assert tuple(picked) == pr.SIM_OW_1


EXPECTED = {  # from 17_P6_SIM_OW_1_REVIEW_SHEET.md (UTC): day, entry candle open, exit candle open, reason, exit price
    "0231caf3e4addb45": ("2026-02-23", "09:04", "12:03", "time", "5155.55"),
    "77b7bf87dd0797ea": ("2026-05-05", "14:22", "14:25", "stop", "4587.30"),
    "605d467449395610": ("2026-02-27", "14:46", "15:58", "target", "5253.4"),
    "2ba8090bdbdc7547": ("2026-03-30", "13:40", "13:41", "stop", "4549.97"),
    "f43e31f631d68181": ("2026-05-11", "01:28", "04:27", "time", "4678.09"),
}


@needs_real
def test_real_entry_and_exit_days_and_candles(real):
    for t in real["r"].trades:
        day, e, x, reason, price = EXPECTED[t["id"]]
        hm = lambda s: datetime.fromtimestamp(s, UTC).strftime("%H:%M")
        assert (t["day"], hm(t["entry"]["at"]), hm(t["exit"]["at"]), t["exit"]["reason"], t["exit"]["price"]) == (
            day, e, x, reason, price)
        assert t["entry"]["close"] == t["entry"]["at"] + 60 and t["exit"]["known_at"] == t["exit"]["at"] + 60


@needs_real
def test_real_artefacts_are_unchanged_by_loading_and_reviewing(real):
    r = real["r"]
    r.save({"run": pr.RUN_NAME, "candidate": pr.SIM_OW_1[0], "result": "unable_to_verify", "notes": "test record"})
    assert list((real["root"] / pr.RUN_NAME).glob("*.json"))  # written to the test's own review root
    assert frozen_hashes() == real["before"]
    now = sorted(p.name for p in pr.REVIEW_ROOT.rglob("*")) if pr.REVIEW_ROOT.exists() else []
    assert now == real["real_reviews"]  # the owner's real review folder is untouched by the tests


# ---- the page's logic under Node (p6review.js) ------------------------------------------------------------------

def node(payload, body: str):
    script = ('const P = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return P6R;")();'
              "const D = JSON.parse(require('fs').readFileSync(0, 'utf8'));" + body)
    out = subprocess.run([NODE, "-e", script, str(P6R_JS)], input=json.dumps(payload), capture_output=True,
                         encoding="utf-8", text=True, check=True).stdout
    return json.loads(out)


def fx_trades(tmp_path):
    recs = [sim_record("a1" + "0" * 14, C="2026-03-03T10:00", exit_bar="2026-03-03T10:30", seq=0),
            sim_record("b2" + "0" * 14, C="2026-03-04T10:00", exit_bar="2026-03-04T11:00", seq=1,
                       module="breakout_retest@bo-0.2", direction="short"),
            sim_record("c3" + "0" * 14, C="2026-03-05T23:50", exit_bar="2026-03-06T00:20", seq=2)]
    r = load(write_run(tmp_path, recs), ids=tuple(x["candidate"] for x in recs))
    return json.loads(json.dumps(r.trades))


@needs_node
def test_node_search_and_previous_next(tmp_path):
    T = fx_trades(tmp_path)
    out = node(T, """process.stdout.write(JSON.stringify({
      all: P.filter(D, "").length, b2: P.filter(D, " B2 ").map(t => t.id), none: P.filter(D, "zz").length,
      next: P.step(D, D[0].id, 1), prev0: P.step(D, D[0].id, -1), end: P.step(D, D[2].id, 1),
      fromNone: P.step(D, null, 1), backNone: P.step(D, null, -1), empty: P.step([], null, 1),
      inFiltered: P.step(P.filter(D, "c3"), D[0].id, 1) }));""")
    assert out == {"all": 3, "b2": [T[1]["id"]], "none": 0, "next": T[1]["id"], "prev0": None, "end": None,
                   "fromNone": T[0]["id"], "backNone": T[2]["id"], "empty": None, "inFiltered": T[2]["id"]}


@needs_node
def test_node_jump_targets_and_candle_positions(tmp_path):
    T = fx_trades(tmp_path)
    out = node(T, """
      const barAt = (bars, at) => bars.find((b) => b.t <= at - 1 && at - 1 < b.ct);  // app.js render() rule
      const bars = (step) => { const o = []; for (let t = D[0].C - 3600; t < D[0].exit.known_at + 3600; t += step) o.push({ t, ct: t + step }); return o; };
      const t = D[0], ms = P.markers(t, t.exit.known_at);
      process.stdout.write(JSON.stringify({
        entry: P.jump(t, "entry"), exit: P.jump(t, "exit"), cross: P.jump(D[2], "exit"),
        m1: ms.map((m) => barAt(bars(60), m.at).t), m3: ms.map((m) => barAt(bars(180), m.at).t) }));""")
    t, c3 = T[0], T[2]
    assert out["entry"] == {"day": "2026-03-03", "at": t["entry"]["close"]}
    assert out["exit"] == {"day": "2026-03-03", "at": t["exit"]["known_at"]}
    assert out["cross"]["day"] == "2026-03-06" and P_day(c3["entry"]["close"]) == "2026-03-05"
    assert out["m1"] == [t["entry"]["at"], t["exit"]["at"]]  # the entry candle and the exit candle themselves
    assert out["m3"] == [t["entry"]["at"] - t["entry"]["at"] % 180, t["exit"]["at"] - t["exit"]["at"] % 180]


def P_day(sec):
    return datetime.fromtimestamp(sec - 1, UTC).date().isoformat()


@needs_node
def test_node_causal_visibility(tmp_path):
    T = fx_trades(tmp_path)
    t = T[1]  # a short
    cuts = {"before": t["C"] - 1, "C": t["C"], "pre_entry": t["entry"]["close"] - 1, "entry": t["entry"]["close"],
            "pre_exit": t["exit"]["known_at"] - 1, "exit": t["exit"]["known_at"]}
    out = node({"t": t, "cuts": cuts}, """
      const r = {}; for (const [k, s] of Object.entries(D.cuts)) {
        r[k] = { stage: P.stage(D.t, s), view: P.view(D.t, s), lines: P.lines(D.t, s).map((l) => l.title),
                 marks: P.markers(D.t, s).map((m) => m.kind) }; }
      process.stdout.write(JSON.stringify(r));""")
    hidden_exit = ("exit_at", "exit_price", "exit_reason", "bars_held", "gross_r", "net_r")
    assert out["before"]["view"]["stop"] is None and out["before"]["lines"] == [] and out["before"]["marks"] == []
    assert out["C"]["lines"] == ["P6 stop level", "P6 target"] and out["C"]["view"]["entry_price"] is None
    assert out["pre_entry"]["marks"] == [] and out["entry"]["marks"] == ["entry"]
    assert out["entry"]["lines"] == ["P6 stop level", "P6 target", "P6 fill (entry)"]
    for k in ("before", "C", "pre_entry", "entry", "pre_exit"):
        assert all(out[k]["view"][f] is None for f in hidden_exit), k
        assert "exit" not in out[k]["marks"] and not any(x.startswith("P6 exit") for x in out[k]["lines"]), k
    assert out["exit"]["marks"] == ["entry", "exit"] and out["exit"]["lines"][-1] == "P6 exit · target"
    assert out["exit"]["view"]["exit_price"] == "1020" and out["exit"]["stage"] == "exited"
    assert [out[k]["stage"] for k in cuts] == ["before_setup", "awaiting_entry", "awaiting_entry", "in_trade",
                                               "in_trade", "exited"]


def test_server_routes_stay_and_the_page_no_longer_shows_the_panel():
    # owner 16 Nov 2026: the P6 review panel is removed from the Research tab; the run, the review records, the API and
    # p6review.js stay as the research archive
    src = (PKG / "viewer" / "server.py").read_text(encoding="utf-8")
    assert '"/api/p6/trades"' in src and '"/api/p6/review"' in src and '"/p6review.js"' in src
    html = (PKG / "viewer" / "static" / "index.html").read_text(encoding="utf-8")
    app = (PKG / "viewer" / "static" / "app.js").read_text(encoding="utf-8")
    assert 'id="p6panel"' not in html and "p6review.js" not in html and "P6 Trade Review" not in html
    assert "/api/p6/" not in app and "P6R" not in app
