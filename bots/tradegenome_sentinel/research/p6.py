"""P6 driver (15_P6_SIMULATION_SPEC_SIM_0_1.md): simulate the authoritative P4 run's SETUPs over the development
period, compute the provisional metrics and publish one immutable run directory.

    python -m bots.tradegenome_sentinel.research.p6 [--out-root DIR]

Reads: the frozen ledger `p4_fbb36b5102a1` (verified by sha256), its summary, the lq-0.5 snapshot (labels only, by
fact id) and the gated 1M cache, of which only minutes opening before the development end are kept. Writes only
`<out-root>/p6_<plan_hash>/` (plan.json, sim.jsonl, metrics.json, manifest.json, timing.json); each file is
published once with `os.link`, and an existing directory refuses the run.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import sys
import time
from datetime import datetime
from decimal import Decimal
from importlib.metadata import version
from pathlib import Path

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.context import snapshot as snapshot_mod
from bots.tradegenome_sentinel.data.bars import IST, UTC
from bots.tradegenome_sentinel.data.gate_lq02 import PERIODS
from bots.tradegenome_sentinel.engine.contracts import Levels, Target
from bots.tradegenome_sentinel.engine.ledger import dumps, jsonable
from bots.tradegenome_sentinel.engine.risk import risk_view
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.research import metrics as mx
from bots.tradegenome_sentinel.research import plan as pl
from bots.tradegenome_sentinel.research.simulate import VARIANTS, LedgerDefect, Minutes, Setup, Simulator
from bots.tradegenome_sentinel.state.indicators import atr_through

DEV_FROM, DEV_TO = (t.astimezone(UTC) for t in PERIODS["development"])
FEE_MODELS = (("coindcx-fee-1", cx.FEES), ("coindcx-fee-gst-1", cx.FEES_GST))
FORBIDDEN = ("promoted", "promising", "rejected", "edge", "profitable", "probability", "confidence")
DISCLOSURES = (
    "Development period only (2026-02-19 to 2026-06-24 IST). Validation and holdout bars are not read.",
    "Status: development, provisional, not evidence (G-27). The O-2 scratch measurement and the ST-3 / BT-3 "
    "independent module oracle are still required before any of these numbers is quoted.",
    "Sample: 7 sweep_reclaim and 38 breakout_retest SETUPs, below the 50 development trades lq-0.1 section 5 "
    "requires; under that rule both modules are inconclusive whatever the outcomes.",
    "G-2: a SETUP blocked by POSITION_OPEN or DAILY_LIMIT is not retried (a P6-only owner decision; sr O-17 text "
    "unchanged). Counts are in each book's funnel.",
    "G-1: the simulator reads the frozen eng-0.2 ledger; TRIGGERED, CANCELLED and CLOSED exist only in these records.",
    "Unknown costs, recorded as null and never as zero: spread, funding (perpetual), contract multiplier. Results are "
    "in price points per unit and R only; no currency, leverage or position size.",
    "Fee 0.01% per fill is confirmed by the trader; the 0.0118% rows are unconfirmed. Slippage rows are assumptions.",
)


def subperiod(C: datetime) -> str:
    d = C.astimezone(IST).date().isoformat()
    return next(name for name, a, b in pl.SUBPERIODS_IST if a <= d < b)


def read_ledger(path: Path):
    """Candidates, the ACTIONABLE transitions and the assessments at their instants (one streaming pass)."""
    cands, acts, want, assess = {}, [], set(), {}
    with open(path, encoding="utf-8") as f:
        for line in f:
            r = json.loads(line)
            ty = r["type"]
            if ty == "candidate":
                cands[r["candidate"]["id"]] = r
            elif ty == "transition" and r["to"][0] == "ACTIONABLE":
                acts.append(r)
                want.add(r["t"])
            elif ty == "assessment" and r["t"] in want:
                assess[r["t"]] = r
    return cands, acts, assess


def setups_from(cands, acts, assess, facts: dict, modules: dict) -> tuple[list[Setup], list[dict]]:
    """The eligible SETUPs, plus the SETUPs of modules the plan does not name (EL-1: excluded, run level)."""
    seen = {}
    out, excluded = [], []
    for a in acts:
        cid = a["candidate"]
        if cid in seen:
            raise LedgerDefect(f"EL-2: {cid} has a second ACTIONABLE transition")
        seen[cid] = a
        c = cands[cid]["candidate"]
        module = f"{c['module_id']}@{c['module_version']}"
        if modules.get(module) != c["params_hash"]:
            excluded.append({"candidate": cid, "module": module, "params_hash": c["params_hash"], "C": a["t"],
                             "codes": ["MODULE_NOT_IN_PLAN"]})
            continue
        lv = a["levels"]
        if not lv or not lv.get("targets") or "entry_ref" not in lv or "stop" not in lv:
            raise LedgerDefect(f"EL-3: {cid} has incomplete levels")
        entry, stop, target = Decimal(lv["entry_ref"]), Decimal(lv["stop"]), Decimal(lv["targets"][0]["price"])
        long = c["direction"] == "long"
        if not ((stop < entry < target) if long else (target < entry < stop)):
            raise LedgerDefect(f"EL-3: {cid} levels are on the wrong sides")
        C = datetime.fromisoformat(a["t"])
        asmt = assess[a["t"]]
        if cid not in asmt["risk"]:
            raise LedgerDefect(f"EL-5: no recorded risk for {cid} at {a['t']}")
        ranked = asmt["ranked"]
        ev = {e["code"]: e for e in a["evidence"]}
        htf = ev.get("against.htf_class", {}).get("inputs", {})
        if c["module_id"] == "sweep_reclaim":
            anchor = facts.get(c["anchors"][0])
            context_type = "sweep" if c["phase"] == "take" else "poi"  # C-5: the seed phase is the path
            anchor_kind, anchor_tf = (None, None) if anchor is None else (anchor.kind, anchor.tf)
        else:
            ak = ev.get("neutral.anchor_kind", {}).get("inputs", {})
            context_type, anchor_kind, anchor_tf = "run", ak.get("kind"), ak.get("tf")
        tfact = facts.get(lv["targets"][0]["basis"])
        same = sorted(x["candidate"] for x in acts if x["t"] == a["t"] and x["candidate"] != cid)
        out.append(Setup(
            candidate=cid, module=module, module_id=c["module_id"], params_hash=c["params_hash"],
            direction=c["direction"], C=C, ledger_seq=a["seq"], entry_ref=entry, stop=stop,
            stop_basis=lv.get("stop_basis", ""), target=target, target_basis=lv["targets"][0]["basis"],
            levels=lv, risk_at_c=asmt["risk"][cid],
            rank_position=ranked.index(cid) if cid in ranked else len(ranked),
            same_instant=tuple(same),
            decision_fact_ids=tuple(sorted({f for e in a["evidence"] for f in e["fact_ids"]})),
            labels={"setup_class": htf.get("class"), "h4_state": htf.get("h4_state"), "context_type": context_type,
                    "anchor_kind": anchor_kind, "anchor_tf": anchor_tf,
                    "target_kind": None if tfact is None else tfact.kind,
                    "target_tf": None if tfact is None else tfact.tf, "subperiod": subperiod(C)}))
    return out, excluded


def check_risk_at_c(setups, atr15, policy) -> None:
    """EL-5: the engine's recorded risk view at C is reproduced exactly (ATR included, through its detail text)."""
    for s in setups:
        lv = Levels(s.entry_ref, s.stop, s.stop_basis, (Target(s.target, s.target_basis),), s.C)
        rv = risk_view(lv, "buy" if s.direction == "long" else "sell", cx.FEES, policy, atr15(s.C),
                       pl.PRIMARY_SLIPPAGE)
        if jsonable(rv) != s.risk_at_c:
            raise LedgerDefect(f"RISK_MISMATCH: {s.candidate} at {s.C.isoformat()}")


def frozen_files() -> list[Path]:
    root = pl.REPO / "storage/bot-sentinel"
    files = sorted((root / "research").glob("p4_*/ledger.jsonl")) + sorted((root / "research").glob("p4_*/summary.json"))
    files += [pl.SNAPSHOT] + sorted(p for p in (root / "reviews").rglob("*") if p.is_file())
    return files


def hash_files(files) -> dict:
    return {p.relative_to(pl.REPO).as_posix(): pl.sha256_file(p) for p in files}


def load_inputs(ledger_dir: Path | None = None, profile: str = pl.DEFAULT_PROFILE) -> dict:
    prof = pl.PROFILES[profile]
    ledger_dir = ledger_dir or pl.RESEARCH / prof["ledger_run"]
    ledger_path = ledger_dir / "ledger.jsonl"
    summary = json.loads((ledger_dir / "summary.json").read_text(encoding="utf-8"))
    if pl.sha256_file(ledger_path) != prof["ledger_sha256"] or summary["ledger_sha256"] != prof["ledger_sha256"]:
        raise pl.PlanRefused("LEDGER_SHA: the authoritative ledger does not match")
    snap = snapshot_mod.load(pl.SNAPSHOT)
    if snap.facts_sha256 != summary["versions"]["context"]["facts_sha256"]:
        raise pl.PlanRefused("SNAPSHOT: facts differ from the run's")
    facts = {fid: f for fid, f in snap.facts}
    market = cx.CoinDcxXau()
    src = market.gated_source()
    m1 = {t: b for t, b in src.all_m1().items() if t < DEV_TO}  # C-4: nothing at or after the development end is kept
    source_end = min(DEV_TO, src.data_end)
    series = market.calendar.build_series(m1, source_end)
    a15 = atr_through(series["15M"])

    def atr15(C):
        upto = series["15M"].upto(C)
        return a15.get(upto[-1].closes_at) if upto else None

    cands, acts, assess = read_ledger(ledger_path)
    setups, excluded = setups_from(cands, acts, assess, facts, prof["modules"])
    for s in setups:
        if not (DEV_FROM <= s.C < DEV_TO):
            raise LedgerDefect(f"EL-4: {s.candidate} lies outside the development period")
    check_risk_at_c(setups, atr15, market.risk_policy)
    plan = pl.build(summary=summary, gated_identity=src.identity(definition.LQ05), tzdata=version("tzdata"),
                    period=(DEV_FROM, DEV_TO), calendar_version=market.calendar.version, spec=market.spec,
                    policy=market.risk_policy, delay=cx.DECISION_DELAY, fee_models=FEE_MODELS,
                    snapshot_facts_sha256=snap.facts_sha256, profile=profile)
    pl.verify(plan, ledger_path=ledger_path, summary=summary, validation_start=PERIODS["validation"][0])
    return {"plan": plan, "summary": summary, "setups": setups, "excluded": excluded, "market": market,
            "minutes": Minutes(series["1M"], DEV_TO, src.data_end), "atr15": atr15}


def simulator(inputs) -> Simulator:
    market = inputs["market"]
    return Simulator(inputs["minutes"], market.calendar, market.risk_policy, inputs["atr15"], market.spec.tick_size,
                     FEE_MODELS, pl.SLIPPAGE_ROWS, cx.DECISION_DELAY, pl.PRIMARY_SLIPPAGE)


def simulate_all(inputs) -> dict[str, dict[str, list[dict]]]:
    sim = simulator(inputs)
    setups = inputs["setups"]
    sr = [s for s in setups if s.module_id == "sweep_reclaim"]
    bo = [s for s in setups if s.module_id == "breakout_retest"]
    out = {}
    for v in VARIANTS:
        books = {"book:sweep_reclaim": sim.run_book("book:sweep_reclaim", sr, v),
                 "book:breakout_retest": sim.run_book("book:breakout_retest", bo, v),
                 "book:combined": sim.run_book("book:combined", setups, v)}
        books["baseline:mirror:sweep_reclaim"] = sim.mirror_book("baseline:mirror:sweep_reclaim",
                                                                 books["book:sweep_reclaim"], v)
        books["baseline:mirror:breakout_retest"] = sim.mirror_book("baseline:mirror:breakout_retest",
                                                                   books["book:breakout_retest"], v)
        out[v.id] = books
    return out


def cross_checks(results, setups, ledger_seqs) -> list[str]:
    bad = []
    ids = {s.candidate for s in setups}
    for vid, books in results.items():
        for book in ("book:sweep_reclaim", "book:breakout_retest", "book:combined"):
            got = [r["candidate"] for r in books[book]]
            if len(got) != len(set(got)):
                bad.append(f"{vid} {book}: a SETUP appears twice")
        if {r["candidate"] for r in books["book:combined"]} != ids:
            bad.append(f"{vid}: the combined book does not hold every SETUP exactly once")
        if {r["candidate"] for b in ("book:sweep_reclaim", "book:breakout_retest") for r in books[b]} != ids:
            bad.append(f"{vid}: the module books do not hold every SETUP exactly once")
        for recs in books.values():
            for r in recs:
                if r["ledger_seq"] not in ledger_seqs:
                    bad.append(f"{vid}: {r['candidate']} points to no ACTIONABLE transition")
    n_sr = sum(1 for s in setups if s.module_id == "sweep_reclaim")
    if (n_sr, len(setups) - n_sr) != (7, 38):
        bad.append(f"SETUP split is {n_sr} / {len(setups) - n_sr}, not 7 / 38")
    return bad


def compute(inputs) -> tuple[dict, list[dict], dict]:
    plan = inputs["plan"]
    results = simulate_all(inputs)
    fee_names = [n for n, _ in FEE_MODELS]
    metrics, failures = {}, []
    for vid, books in results.items():
        metrics[vid] = {}
        for book, recs in books.items():
            boot = {"seed": pl.BOOTSTRAP["seed"], "B": pl.BOOTSTRAP["B"]} if vid in pl.BOOTSTRAP["variants"] else None
            m = mx.book_metrics(recs, fee_names, pl.SLIPPAGE_ROWS, pl.SLICES, boot=boot, book=book)
            metrics[vid][book] = m
            failures += [f"{vid} {book}: {x}" for x in mx.reconcile(recs, m, fee_names, pl.SLIPPAGE_ROWS)]
    failures += cross_checks(results, inputs["setups"], {s.ledger_seq for s in inputs["setups"]})
    records = []
    for vid, books in results.items():
        for book in pl.BOOKS:
            records += books[book]
    records = [{"seq": i, **jsonable(r)} for i, r in enumerate(records)]
    s = inputs["summary"]
    body = {
        "status": pl.STATUS, "plan_hash": pl.plan_hash(plan), "sim_version": plan["sim_version"],
        "disclosures": list(DISCLOSURES),
        "setups": {"total": len(inputs["setups"]),
                   "by_module": {m: sum(1 for x in inputs["setups"] if x.module_id == m)
                                 for m in ("sweep_reclaim", "breakout_retest")}},
        "excluded_not_in_plan": inputs.get("excluded", []),
        "decision_instants_from_p4_summary": {k: s[k] for k in ("instants", "decisions", "first_reason",
                                                                "module_unevaluable_instants",
                                                                "module_unevaluable_codes")},
        "results": metrics,
        "reconciliation": {"failures": failures, "passed": not failures},
    }
    body = jsonable(body)
    vocab = forbidden_hits(records, body)
    body["vocabulary_guard"] = {"forbidden": list(FORBIDDEN), "hits": vocab, "passed": not vocab}
    return plan, records, body


def forbidden_hits(*objs) -> list[str]:
    pattern = re.compile(r"\b(" + "|".join(FORBIDDEN) + r")\b", re.IGNORECASE)
    hits = []

    def walk(x):
        if isinstance(x, dict):
            for k, v in x.items():
                walk(k)
                walk(v)
        elif isinstance(x, list):
            for v in x:
                walk(v)
        elif isinstance(x, str) and pattern.search(x):
            hits.append(x[:80])

    for o in objs:
        walk(o)
    return hits


def publish(out_dir: Path, files: dict[str, bytes]) -> None:
    """Write-once (§8, SIM-DT-4): the directory must not exist; each file is a temp file linked into place."""
    out_dir.mkdir(parents=True, exist_ok=False)
    for name, data in files.items():
        tmp = out_dir / f".{name}.tmp"
        with open(tmp, "xb") as f:
            f.write(data)
        os.link(tmp, out_dir / name)
        os.unlink(tmp)


def render(plan, records, body) -> dict[str, bytes]:
    sim_bytes = "".join(dumps(r) + "\n" for r in records).encode("utf-8")
    plan_bytes = pl.canonical_json(plan).encode("utf-8")
    metrics_bytes = pl.canonical_json(body).encode("utf-8")
    return {"plan.json": plan_bytes, "sim.jsonl": sim_bytes, "metrics.json": metrics_bytes}


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--out-root", default=str(pl.RESEARCH))
    ap.add_argument("--profile", default=pl.DEFAULT_PROFILE, choices=sorted(pl.PROFILES))
    args = ap.parse_args(argv)
    began = time.time()
    before = hash_files(frozen_files())
    print("loading and verifying inputs ...", flush=True)
    inputs = load_inputs(profile=args.profile)
    print(f"{len(inputs['setups'])} SETUPs; simulating {len(VARIANTS)} variants ...", flush=True)
    plan, records, body = compute(inputs)
    after = hash_files(frozen_files())
    files = render(plan, records, body)
    manifest = {"plan_hash": pl.plan_hash(plan), "sim_version": plan["sim_version"],
                "files": {n: hashlib.sha256(b).hexdigest() for n, b in files.items()},
                "records": len(records),
                "frozen_artefacts": {"files": len(before), "unchanged": before == after,
                                     "sha256_of_listing": hashlib.sha256(dumps(before).encode()).hexdigest()},
                "reconciliation_passed": body["reconciliation"]["passed"],
                "vocabulary_guard_passed": body["vocabulary_guard"]["passed"]}
    if before != after:
        raise RuntimeError("a frozen artefact changed during the run")
    files["manifest.json"] = pl.canonical_json(manifest).encode("utf-8")
    out = Path(args.out_root) / f"p6_{manifest['plan_hash']}"
    files["timing.json"] = (json.dumps({"seconds": round(time.time() - began)}) + "\n").encode("utf-8")
    publish(out, files)
    print(json.dumps({"run": out.name, "records": len(records), **manifest["files"],
                      "reconciliation_passed": manifest["reconciliation_passed"],
                      "vocabulary_guard_passed": manifest["vocabulary_guard_passed"]}), flush=True)
    print(f"-> {out}", flush=True)
    return 0 if manifest["reconciliation_passed"] and manifest["vocabulary_guard_passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
