"""P6-3 for the sr-0.3 P6 run: SIM-OR-1, the independent straight-line P6 simulator (`tests/p6_oracle.py`), against
the *published* records of a P6 run, record for record, with the same keys and the same book / mirror coverage as
`tests/test_sentinel_sim_p6_real.py::test_real_sim_or_1_independent_oracle_record_for_record`.

    python -I -c "import runpy,sys; sys.argv=['x','p6_<run>','sr-0.3']; runpy.run_module('bots.tradegenome_sentinel.research.p6_sr03_oracle_check', run_name='__main__')"

Reads only development bars (< the development end). Writes `sr03_validation/p6_sim_or_1_<run>.json` (write-once).
"""
from __future__ import annotations

import hashlib
import json
import sys
from collections import defaultdict

from bots.tradegenome_sentinel.research import compare_runs as cr
from bots.tradegenome_sentinel.research import p6
from bots.tradegenome_sentinel.research import plan as pl
from bots.tradegenome_sentinel.research.simulate import VARIANTS
from bots.tradegenome_sentinel.tests import p6_oracle
from bots.tradegenome_sentinel.tests.test_sentinel_sim_p6_real import _oracle_key, _sim_key


def check(run: str, profile: str) -> dict:
    run_dir = pl.RESEARCH / run
    manifest = json.loads((run_dir / "manifest.json").read_text(encoding="utf-8"))
    assert all(cr.sha256(run_dir / n) == h for n, h in manifest["files"].items()), "run files differ from manifest"
    prof = pl.PROFILES[profile]
    ledger = pl.RESEARCH / prof["ledger_run"] / "ledger.jsonl"
    assert cr.sha256(ledger) == prof["ledger_sha256"]
    inputs = p6.load_inputs(profile=profile)
    assert pl.plan_hash(inputs["plan"]) == manifest["plan_hash"], "the plan does not reproduce"
    m1 = {t: b for t, b in inputs["market"].gated_source().all_m1().items() if t < p6.DEV_TO}
    published = defaultdict(dict)
    for line in (run_dir / "sim.jsonl").read_text(encoding="utf-8").splitlines():
        r = json.loads(line)
        published[(r["variant"], r["book"])][r["candidate"]] = r
    setups = p6_oracle.load_setups(ledger)
    out, failures, compared = {}, [], 0
    for v in VARIANTS:
        ora = p6_oracle.Oracle(m1, p6.DEV_TO, v.max_hold_bars, v.trade_through, v.limits)
        books = {"book:sweep_reclaim": [s for s in setups if s["module"] == "sweep_reclaim"],
                 "book:breakout_retest": [s for s in setups if s["module"] == "breakout_retest"],
                 "book:combined": setups}
        n = 0
        for book, ss in books.items():
            got = ora.book(ss)
            mine = published[(v.id, book)]
            if set(mine) != set(got):
                failures.append([v.id, book, "candidate sets differ"])
            for cid, o in got.items():
                n += 1
                if cid not in mine or _sim_key(mine[cid]) != _oracle_key(o):
                    failures.append([v.id, book, cid])
            if book != "book:combined":
                mirror = ora.mirror(got)
                mine_m = published[(v.id, f"baseline:mirror:{book.split(':')[1]}")]
                if set(mine_m) != set(mirror):
                    failures.append([v.id, "mirror", book, "candidate sets differ"])
                for cid, o in mirror.items():
                    n += 1
                    if cid not in mine_m or _sim_key(mine_m[cid]) != _oracle_key(o):
                        failures.append([v.id, "mirror", book, cid])
        out[v.id] = n
        compared += n
    ok = not failures and all(n >= 90 + 38 for n in out.values())
    return {"run": run, "profile": profile, "ledger_sha256": prof["ledger_sha256"], "plan_hash": manifest["plan_hash"],
            "compared_per_variant": out, "compared": compared, "failures": failures,
            "code_sha256": cr.sha256(__import__("pathlib").Path(__file__)), "passed": ok}


def main(argv):
    out = cr.OUT / f"p6_sim_or_1_{argv[0]}.json"
    if out.exists():
        raise SystemExit(f"{out.name} exists")
    rep = check(argv[0], argv[1])
    out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8")
    print(json.dumps({k: rep[k] for k in ("compared_per_variant", "compared", "passed")}), len(rep["failures"]),
          "failures")
    print(out, hashlib.sha256(out.read_bytes()).hexdigest())


if __name__ == "__main__":
    main(sys.argv[1:])
