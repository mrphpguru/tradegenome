"""O-2 pre-P7 scratch measurement (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §18 "P5 close-out", Decision 2;
18_O2_SCRATCH_MEASUREMENT.md). Impact measurement only: the approved O-2 rule (a), sr-0.2, bo-0.2 and eng-0.2 are
unchanged, and nothing here is used by any approved run.

Counts how many of the absorptions into an already-ended survivor in the authoritative run `p4_fbb36b5102a1` would
reach SETUP under a candidate alternative rule "absorb only into an open survivor", by replaying the development
period with one decision swapped. Rules:

- `approved`              the wrapper with no change: a control that must reproduce the frozen ledger byte for byte;
- `open_at_step`          absorb only if the survivor candidate is open in the engine when the absorbed candidate is
                          stepped (the engine state at the decision instant, so an end earlier in the same instant counts);
- `open_at_instant_start` absorb only if the survivor was open at the start of the instant (an end at this same
                          instant still counts as open).

A candidate that is not absorbed is its own context: an ended earlier partner contributes nothing to it, and later
partners are absorbed into it as rule (a) says. Writes only `storage/bot-sentinel/research/o2_scratch/<rule>/`
(write-once). Development period only.

    python -m bots.tradegenome_sentinel.research.o2_scratch run <rule>
    python -m bots.tradegenome_sentinel.research.o2_scratch report
"""
from __future__ import annotations

import hashlib
import json
import sys
import time
from collections import Counter
from pathlib import Path

from bots.tradegenome_sentinel.engine.contracts import ACTIONABLE, TERMINAL
from bots.tradegenome_sentinel.engine.ledger import dumps
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.modules.breakout_retest.module import BreakoutRetest02
from bots.tradegenome_sentinel.modules.sweep_reclaim import module as sr
from bots.tradegenome_sentinel.research import replay

FROZEN_RUN = "p4_fbb36b5102a1"
FROZEN_SHA256 = "232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345"
FROZEN_LEDGER = replay.OUT / FROZEN_RUN / "ledger.jsonl"
OUT = replay.OUT / "o2_scratch"
RULES = ("approved", "open_at_step", "open_at_instant_start")
ALTERNATIVES = RULES[1:]
ABSORBED = "sr.CONFLUENCE_ABSORBED"
STATUS = "scratch · impact measurement only · development · not evidence · no rule change"


class SweepReclaim02O2Alt(sr.SweepReclaim02):
    """sr-0.2 with only the O-2 absorption decision swapped. Same manifest, so candidate ids equal the frozen run's."""

    def __init__(self, rule: str) -> None:
        if rule not in RULES:
            raise ValueError(f"unknown rule {rule}")
        self.rule = rule
        self.engine = None  # set after registration; read-only use of the engine's candidate table

    def _context(self, cand, ctx, anchor, params):
        c = super()._context(cand, ctx, anchor, params)
        if self.rule == "approved" or c.absorbed_by is None:
            return c
        own = sr.seed_instant(ctx, c.start)
        order = {sr.SWEEP: 0, sr.POI: 1}
        earlier = [p for p in c.partners if p[2] < own or (p[2] == own and order[p[0]] < order[c.path])]
        live = [p for p in earlier if self._open(p[1].id, ctx.t)]
        if live:
            c.absorbed_by = min(live, key=lambda p: (p[2], order[p[0]], p[1].id))
            return c
        c.absorbed_by = None
        c.absorbs = [p for p in c.partners if p not in earlier]
        for path, view, _ in c.absorbs:
            s = sr.cm.event(view, "taken" if path == sr.SWEEP else "touch").at
            conf = sr.cm.event(view, "sweep").at if path == sr.SWEEP else s
            c.start = min(c.start, s)
            c.confirmed = conf if c.confirmed is None else max(c.confirmed, conf)
        return c

    def _open(self, fact_id: str, t) -> bool:
        survivor = next((x for x in self.engine._candidates.values()
                         if x.module_id == self.manifest.module_id and x.anchors == (fact_id,)), None)
        if survivor is None:
            return False
        if survivor.state not in TERMINAL:
            return True
        return self.rule == "open_at_instant_start" and survivor.history[-1].at == t


def run(rule: str, out: Path | None = None, progress=print) -> dict:
    out = out or OUT / rule
    out.mkdir(parents=True, exist_ok=False)  # write-once
    market = cx.CoinDcxXau()
    hist = replay.history(market)
    alt = SweepReclaim02O2Alt(rule)
    mods = (alt, BreakoutRetest02())
    ledger = replay.Ledger(out / "ledger.jsonl")
    e = replay.engine(market, hist, ledger, mods)
    alt.engine = e
    start, end = replay.DEVELOPMENT
    decisions, reasons, module_u = Counter(), Counter(), Counter()
    u_instants, n, began = 0, 0, time.time()
    for t in replay.instants(hist, market.calendar, start, end):
        ctx = hist.at(t)
        a = e.evaluate(ctx)
        decisions[a.decision] += 1
        reasons[a.reasons[0] if a.reasons else "-"] += 1
        unevaluable = [f"{m.manifest.module_id}:{c}" for m in mods for c in m.unevaluable(ctx)]
        if unevaluable:
            u_instants += 1
            module_u.update(unevaluable)
        n += 1
        if n % 5000 == 0:
            progress(f"{rule} {t.isoformat()} instants={n} {time.time() - began:.0f}s")
    summary = replay.summarise(e, ledger, start, end, n, decisions, reasons, module_u, u_instants)
    summary["seconds"] = round(time.time() - began)
    summary["ledger_sha256"] = hashlib.sha256((out / "ledger.jsonl").read_bytes()).hexdigest()
    summary["o2_scratch"] = {"rule": rule, "status": STATUS}
    (out / "summary.json").write_text(json.dumps(json.loads(dumps(summary)), indent=1, sort_keys=True) + "\n",
                                      encoding="utf-8", newline="\n")
    return summary


# ---- reading ledgers (read-only) ---------------------------------------------------------------------------------
def load(path: Path) -> dict:
    """Candidates, their transitions in ledger order, held / refused counts and assessment decisions."""
    cands, trans, held, refused, decisions = {}, {}, Counter(), Counter(), Counter()
    with open(path, encoding="utf-8") as f:
        for line in f:
            r = json.loads(line)
            k = r["type"]
            if k == "candidate":
                c = r["candidate"]
                cands[c["id"]] = {"module": c["module_id"], "anchor": c["anchors"][0], "direction": c["direction"],
                                  "seed_phase": c["phase"], "detected_at": c["detected_at"]}
                trans[c["id"]] = []
            elif k == "transition":
                trans[r["candidate"]].append(r)
            elif k == "held":
                held[r["candidate"]] += 1
            elif k == "seed_refused":
                refused[(r["code"], tuple(r["anchors"]), r["direction"])] += 1
            elif k == "assessment":
                decisions[r["decision"]] += 1
    return {"cands": cands, "trans": trans, "held": held, "refused": refused, "decisions": decisions}


def _end(led, cid):
    last = led["trans"][cid][-1] if led["trans"][cid] else None
    return (last["t"], last["seq"], last["to"][0], last["reason"]) if last and last["to"][0] in TERMINAL else None


def outcome(led, cid) -> dict:
    tr = led["trans"][cid]
    end = _end(led, cid)
    return {"phases": list(dict.fromkeys([led["cands"][cid]["seed_phase"]] + [r["to"][1] for r in tr])),
            "setup_at": [r["t"] for r in tr if r["to"][0] == ACTIONABLE],
            "end": None if end is None else {"t": end[0], "state": end[2], "reason": end[3]}}


def classify(led) -> list[dict]:
    """Every absorption, linked to the survivor (the sr candidate whose anchor the link names) and classed by when
    that survivor ended relative to the absorption record: open, earlier instant, or earlier in the same instant."""
    by_anchor = {}
    for cid, c in led["cands"].items():
        if c["module"] == "sweep_reclaim":
            by_anchor.setdefault(c["anchor"], []).append(cid)
    out = []
    for cid, tr in led["trans"].items():
        if not tr or tr[-1]["reason"] != ABSORBED:
            continue
        r = tr[-1]
        link = next(e for e in r["evidence"] if e["code"] == "sr.absorbed_into")["fact_ids"][0]
        sids = by_anchor.get(link, [])
        if len(sids) > 1:
            raise ValueError(f"anchor {link} has {len(sids)} sr candidates")
        sid = sids[0] if sids else None
        end = _end(led, sid) if sid else None
        if sid is None:
            cls = "no_survivor"
        elif end is None or (end[0], end[1]) > (r["t"], r["seq"]):
            cls = "open"
        elif end[0] < r["t"]:
            cls = "ended_earlier_instant"
        else:
            cls = "ended_same_instant"
        c = led["cands"][cid]
        out.append({"candidate": cid, "absorbed_at": r["t"], "path": "sweep" if c["seed_phase"] == "take" else "poi",
                    "direction": c["direction"], "anchor": c["anchor"], "survivor": sid,
                    "survivor_anchor": link, "survivor_end": None if end is None else
                    {"t": end[0], "state": end[2], "reason": end[3]}, "class": cls})
    return sorted(out, key=lambda x: (x["absorbed_at"], x["candidate"]))


def diff(base, alt) -> dict:
    """Second-order effects: every candidate whose existence or path differs between the two ledgers."""
    new = sorted(set(alt["cands"]) - set(base["cands"]))
    gone = sorted(set(base["cands"]) - set(alt["cands"]))
    changed = sorted(cid for cid in set(base["cands"]) & set(alt["cands"]) if outcome(base, cid) != outcome(alt, cid))
    setups = lambda led: {cid for cid in led["cands"] if outcome(led, cid)["setup_at"]}
    return {"new_candidates": {cid: dict(alt["cands"][cid], **outcome(alt, cid)) for cid in new},
            "missing_candidates": gone,
            "changed_candidates": {cid: {"frozen": outcome(base, cid), "alternative": outcome(alt, cid)}
                                   for cid in changed},
            "setups_added": sorted(setups(alt) - setups(base)), "setups_lost": sorted(setups(base) - setups(alt)),
            "held_changed": sorted(cid for cid in set(base["held"]) | set(alt["held"])
                                   if base["held"][cid] != alt["held"][cid]),
            "seed_refused_changed": sorted(json.dumps(k) for k in set(base["refused"]) ^ set(alt["refused"])),
            "decisions": {"frozen": dict(base["decisions"]), "alternative": dict(alt["decisions"])}}


def report() -> dict:
    frozen_sha = hashlib.sha256(FROZEN_LEDGER.read_bytes()).hexdigest()
    if frozen_sha != FROZEN_SHA256:
        raise RuntimeError("the authoritative ledger does not match its hash")
    base = load(FROZEN_LEDGER)
    cases = classify(base)
    control = json.loads((OUT / "approved" / "summary.json").read_text(encoding="utf-8"))
    rep = {"status": STATUS, "frozen_run": FROZEN_RUN, "frozen_ledger_sha256": frozen_sha,
           "control": {"ledger_sha256": control["ledger_sha256"],
                       "reproduces_frozen": control["ledger_sha256"] == FROZEN_SHA256},
           "absorptions": dict(Counter(c["class"] for c in cases)), "rules": {}}
    affected = [c for c in cases if c["class"] != "open"]
    for rule in ALTERNATIVES:
        led = load(OUT / rule / "ledger.jsonl")
        summ = json.loads((OUT / rule / "summary.json").read_text(encoding="utf-8"))
        rows = []
        for c in affected:
            o = outcome(led, c["candidate"])
            rows.append(dict(c, alternative=o, still_absorbed=bool(o["end"] and o["end"]["reason"] == ABSORBED),
                             reached_setup=bool(o["setup_at"])))
        d = diff(base, led)
        first_order = {c["candidate"] for c in affected}
        rep["rules"][rule] = {
            "ledger_sha256": summ["ledger_sha256"],
            "affected": {"total": len(rows),
                         "changed": sum(not r["still_absorbed"] for r in rows),
                         "reached_setup": sum(r["reached_setup"] for r in rows),
                         "by_class": {k: {"total": sum(r["class"] == k for r in rows),
                                          "changed": sum(r["class"] == k and not r["still_absorbed"] for r in rows),
                                          "reached_setup": sum(r["class"] == k and r["reached_setup"] for r in rows)}
                                      for k in ("ended_earlier_instant", "ended_same_instant", "no_survivor")},
                         "end_reasons": dict(Counter((r["alternative"]["end"] or {}).get("reason", "OPEN")
                                                     for r in rows if not r["still_absorbed"])),
                         "cases": rows},
            "second_order": dict(d, changed_outside_affected=sorted(set(d["changed_candidates"]) - first_order)),
            "summary_setups": {m: v["setups"] for m, v in summ["modules"].items()},
            "summary_confluence": summ["modules"]["sweep_reclaim"]["confluence"],
        }
    return rep


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    if argv[:1] == ["run"] and len(argv) == 2:
        s = run(argv[1], progress=lambda m: print(m, flush=True))
        print(json.dumps({"rule": argv[1], "ledger_sha256": s["ledger_sha256"], "seconds": s["seconds"]}), flush=True)
        return 0
    if argv == ["report"]:
        rep = report()
        (OUT / "report.json").write_text(json.dumps(rep, indent=1, sort_keys=True) + "\n", encoding="utf-8",
                                         newline="\n")
        print(json.dumps({k: rep[k] for k in ("control", "absorptions")}), flush=True)
        for rule, v in rep["rules"].items():
            a = v["affected"]
            print(rule, {k: a[k] for k in ("total", "changed", "reached_setup", "by_class", "end_reasons")}, flush=True)
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    sys.exit(main())
