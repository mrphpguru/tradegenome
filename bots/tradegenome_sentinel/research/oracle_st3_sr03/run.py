"""Run the oracle over the development period and compare it with the authoritative ledger (doc 19 §4).

    python -I -c "import runpy,sys; sys.argv=['x', 'run']; runpy.run_module('bots.tradegenome_sentinel.research.oracle_st3.run', run_name='__main__')"

Writes `storage/bot-sentinel/research/oracle_st3_bt3/report.json` (write-once directory) and verdicts.jsonl.
"""
from __future__ import annotations

import hashlib
import json
import sys
import time
from collections import Counter, defaultdict
from copy import copy
from dataclasses import dataclass, field, replace
from decimal import Decimal
from pathlib import Path

from . import derived as dv
from . import engine as en
from . import facts as fx
from . import inputs as io
from . import ledger as lg
from . import series as se
from .calendar import iso, parse

OUT = io.REPO / "storage/bot-sentinel/research/oracle_st3_bt3_sr03"
STATUS = ("ST-3 / BT-3 independent module oracle for sr-0.3 (13_… §19) · development period only · validation, "
          "not evidence of profit")
TOL = Decimal("1e-20")
SEED_REASON = {"sweep": "sr.TAKE_UNDECIDED", "poi": "sr.CONTEXT_CONFIRMED", "bo": "bo.RUN_UNDECIDED"}


# ------------------------------------------------------------------------------------------------- set-up

def prepare(end: int = io.DEV_TO):
    m1, stats = io.load_m1(end=end)
    series = se.build_all(m1, io.HISTORY_START, end)
    for tf, s in series.items():
        if not all(s.valid):
            raise SystemExit(f"invalid {tf} entries in the re-derived series: resets are not modelled by this run")
    derived = dv.build(series)
    facts = fx.load(io.load_snapshot(), end)
    mk = en.Market(series, derived, facts)
    return mk, stats


@dataclass
class Tally:
    counts: Counter = field(default_factory=Counter)
    detail: dict = field(default_factory=lambda: defaultdict(Counter))
    examples: dict = field(default_factory=lambda: defaultdict(list))
    findings: list = field(default_factory=list)
    reached: dict = field(default_factory=lambda: defaultdict(Counter))

    def add(self, unit: str, verdict: str, why: str = "", example=None):
        self.counts[(unit, verdict)] += 1
        if why:
            self.detail[(unit, verdict)][why] += 1
        if example is not None and len(self.examples[(unit, verdict, why)]) < 12:
            self.examples[(unit, verdict, why)].append(example)
        if verdict != "PASS" and example is not None:
            self.findings.append({"unit": unit, "verdict": verdict, "why": why, "at": _plain(example)})


def _plain(x):
    if isinstance(x, (list, tuple)):
        return [_plain(v) for v in x]
    return x if isinstance(x, (str, int, float)) or x is None else str(x)


# ------------------------------------------------------------------------------------------- evaluation

def flat_w(mk: en.Market, c: en.Cand, t: int) -> bool:
    """13_… O-14: the sweep's W judging bars (the 15M entry containing the take minute and the next two), as far as
    they have closed by t."""
    if c.anchor.path != "sweep":
        return False
    s15 = mk.s["15M"]
    i = s15.upto(c.anchor.take_minute)
    return any(mk.flat_15m(k) for k in range(i, min(i + 3, s15.upto(t))))


def evaluate(mk, idx, c0: en.Cand, t: int, U: dict, flips: frozenset, held_fn):
    """One candidate at one instant: re-step until stay or end (C3), with the C4 hold and the risk gate."""
    c = copy(c0)
    c.entered = dict(c0.entered)
    trans, held, sensitive, engine_reason = [], [], set(), False
    step = en.sr_step if c.module == "sr" else en.bo_step
    u = U[c.module] or ("FLAT_DATA" if c.module == "sr" and flat_w(mk, c, t) else None)
    for _ in range(len(c.phases()) + 1):
        if u:
            c.reason = u
            break
        rd = en.Reading(flips)
        out = step(mk, idx, c, t, rd)
        sensitive |= rd.sensitive
        here = (c.state, en.phase_name(c, c.phase))
        if out.kind == "end":
            trans.append((here, (out.state, here[1]), out.reason))
            c.state, c.reason = out.state, out.reason
            break
        if out.kind == "advance":
            if held_fn(c, flips, sensitive):
                held.append(en.phase_name(c, out.phase))
                c.reason = "sr.CONFLICT_CONTEXT"
                break
            new_state = en.state_of(c, out.phase)
            if new_state == "ACTIONABLE":
                codes = en.risk_codes(mk, out.levels, t)
                if codes and out.expire_code:
                    # pass-before-expiry at a window's last entry: no SETUP, so the window ends here
                    trans.append((here, ("EXPIRED", here[1]), out.expire_code))
                    c.state, c.reason = "EXPIRED", out.expire_code
                    break
                if codes:
                    for k in range(1, len(codes)):
                        sensitive.add(("risk", k))
                    pick = next((k for k in range(len(codes)) if ("risk", k) in flips), 0)
                    c.reason, c.levels, engine_reason = codes[pick], out.levels, True
                    break
            trans.append((here, (new_state, en.phase_name(c, out.phase)), ""))
            c.phase, c.state = out.phase, new_state
            c.entered[out.phase] = t
            for k, v in out.fix.items():
                setattr(c, k, v)
            if out.levels is not None:
                c.levels = out.levels
            continue
        reason = out.reason
        if held_fn(c, flips, sensitive):
            reason = "sr.CONFLICT_CONTEXT"
        c.reason = reason
        if out.levels is not None:
            c.levels = out.levels
        break
    sig = (tuple(trans), (c.state, en.phase_name(c, c.phase), c.reason), tuple(held))
    return c, sig, sensitive


def sig_match(o, l) -> tuple[bool, bool]:
    """(matches, via an unspecified reason)."""
    if o == l:
        return True, False
    (ot, (os_, op, orr), oh), (lt, (ls, lp, lr), lh) = o, l
    if ot == lt and os_ == ls and op == lp and oh == lh and orr.startswith(en.UNSPEC):
        return True, True
    return False, False


# -------------------------------------------------------------------------------------------- the run

def simulate(mk: en.Market, led: lg.Ledger, tally: Tally, trace=None, limit=None, setups=None):
    """With `led.by_key` empty the oracle never follows a ledger choice (primary readings only): the documents-only
    run, whose candidate verdicts are meaningless but whose decisions and SETUPs are the documents' own."""
    sr_anchors, bo_anchors = en.build_anchors(mk)
    first_dev = mk.instants[0]
    fe_cache = {}

    def fe(a, clamp):
        k = (a.path, a.id, a.vis)
        if k not in fe_cache:
            fe_cache[k] = mk.first_instant_ge(a.vis)
        v = fe_cache[k]
        return max(v, first_dev) if clamp else v

    idx = {"poi": {"long": [], "short": []}, "sweep": {"long": [], "short": []}, "fe": fe}
    for a in sr_anchors:
        idx["poi" if a.path == "poi" else "sweep"][a.direction].append(a)
    anchors = sorted(sr_anchors + bo_anchors, key=lambda a: a.vis)
    cands: dict[tuple, en.Cand] = {}
    refused, oracle_refused = set(), []
    lstate: dict[str, tuple] = {}
    llevels: dict[str, dict] = {}
    seen_ledger = set()
    ptr, active = 0, []
    decisions = Counter()
    for t in (mk.instants if limit is None else mk.instants[:limit]):
        U = {m: en.evaluability(mk, m, t) for m in ("sr", "bo")}
        for m, code in U.items():
            if code:
                lead = led.assessments[t]["decision"]
                tally.add("evaluability", "ORACLE_U_LEDGER_" + lead, f"{m}:{code}", iso(t))
        while ptr < len(anchors) and anchors[ptr].vis <= t:
            active.append(anchors[ptr])
            ptr += 1
        active = [a for a in active if t < a.end]
        start = {k: (c.state, c.phase) for k, c in cands.items()}
        # seeds (12_… §16: seeds before steps; rule 5 refusal logged once)
        for a in active:
            if U[a.module]:
                continue
            ident = a.id
            if len(a.admissible_primaries) > 1:
                ident = a.chosen if hasattr(a, "chosen") else None
                if ident is None:
                    hit = [x for x in a.admissible_primaries if (a.module, a.direction, x) in led.by_key
                           and led.by_key[(a.module, a.direction, x)].detected_at == t]
                    ident = hit[0] if hit else a.id
                    object.__setattr__(a, "chosen", ident)
            key = (a.module, a.direction, ident)
            if key in cands:
                if not cands[key].open and key not in refused:
                    refused.add(key)
                    oracle_refused.append((a.module, a.direction, ident, t))
                continue
            anc = a if ident == a.id else replace(a, fact=mk.by_id[ident],
                                                  members=tuple(sorted(set(a.members + (a.id,)) - {ident})))
            if a.path == "poi":
                c = en.Cand("sr", anc, a.direction, t, 1, "DEVELOPING", SEED_REASON["poi"], entered={1: t})
            else:
                c = en.Cand(a.module, anc, a.direction, t, 0, "DETECTED", SEED_REASON[a.path], entered={0: t})
            cands[key] = c
            lc = led.by_key.get(key)
            if lc is None:
                tally.add("candidate", "DISCREPANCY", "missing_in_ledger", (key, iso(t)))
            else:
                seen_ledger.add(lc.id)
                ok = (lc.detected_at == t and lc.seed_phase == en.phase_name(c, c.phase) and lc.seed_reason ==
                      c.reason and set(lc.secondary) == set(anc.members))
                verdict = "AMBIGUOUS" if len(a.admissible_primaries) > 1 else ("PASS" if ok else "DISCREPANCY")
                if not ok:
                    verdict = "DISCREPANCY"
                why = "" if ok else f"seed fields differ: ledger ({iso(lc.detected_at)}, {lc.seed_phase}, " \
                                    f"{lc.seed_reason}, {sorted(lc.secondary)})"
                if verdict == "AMBIGUOUS":
                    why = "POI group primary: lq-0.1 §1.8 confluence key underdetermined"
                tally.add("candidate", verdict, why, (key, iso(t)))
                lstate[lc.id] = (lc.seed_state, lc.seed_phase, lc.seed_reason)
        order = sorted((c for c in cands.values() if c.open), key=lambda c: (c.detected_at, c.key))
        pool = [c.key for c in order if c.module == "sr"]
        done = set()
        for c0 in order:
            key = c0.key

            def make_held(me, x0, nested=False):
                def held_fn(c, flips, sens):
                    """C4 at this proposal (12_… §20): partners already stepped this instant are seen as they are
                    now, the others as at the instant's start. A partner with the same detection instant may be on
                    either side of the id order (S-2): the alternative evaluates it first, from its own start state."""
                    if c.module != "sr" or c.phase < 1:
                        return False
                    res = alt = False
                    for k in pool:
                        y = cands[k]
                        if k == me or y.direction == c.direction:
                            continue
                        now = y.open and y.phase >= 1
                        st = start.get(k)
                        before = now if st is None else (st[0] not in en.TERMINAL and st[1] >= 1)
                        if k in done:
                            a, b = (now, now) if y.detected_at < x0.detected_at else (now, before)
                        elif y.detected_at == x0.detected_at and not nested:
                            yc, _, _ = evaluate(mk, idx, y, t, U, frozenset(), make_held(k, y, nested=True))
                            a, b = before, yc.open and yc.phase >= 1
                        else:
                            a = b = before
                        res, alt = res or a, alt or b
                    if res != alt:
                        sens.add("hold_order")
                    return alt if "hold_order" in flips else res
                return held_fn

            held_fn = make_held(key, c0)

            nc, sig, sens = evaluate(mk, idx, c0, t, U, frozenset(), held_fn)
            outs = {sig: nc}
            for flag in sorted((f for f in sens if f not in en.DEVIATIONS), key=str):
                ac, asig, _ = evaluate(mk, idx, c0, t, U, frozenset({flag}), held_fn)
                outs.setdefault(asig, ac)
                tally.detail[("reading_sensitive", "")][str(flag)] += 1
            lc = led.by_key.get(key)
            chosen, verdict, why = nc, "DISCREPANCY", ""
            if lc is not None:
                prev = lstate.get(lc.id)
                lsig = lg.instant_signature(lc, t, prev)
                matches = [(s, sig_match(s, lsig)) for s in outs]
                ok = sorted(((s, via) for s, (m, via) in matches if m), key=lambda x: x[1])
                if ok:
                    s, via = ok[0]
                    chosen = outs[s]
                    verdict = "UNEVALUABLE" if via else ("PASS" if len(outs) == 1 else "AMBIGUOUS")
                    for fr, to, rs in s[0]:
                        tally.reached[key[0]][f"{fr[1]} -> {to[1] if to[0] not in en.TERMINAL else to[0]}"
                                              f"{' ' + rs if rs else ''}"] += 1
                    if not via:
                        tally.reached[key[0]]["reason " + s[1][2]] += 1
                    for h in s[2]:
                        tally.reached[key[0]]["held -> " + h] += 1
                    why = "reason undetermined by the sources: " + sig[1][2][len(en.UNSPEC) + 1:] if via else (
                        "" if len(outs) == 1 else "readings: " + ",".join(sorted(str(f) for f in sens)))
                else:
                    why = f"oracle {sig} | ledger {lsig}"
                    for dev in sorted(d for d in sens if d in en.DEVIATIONS):
                        dc, dsig, _ = evaluate(mk, idx, c0, t, U, frozenset({dev}), held_fn)
                        if sig_match(dsig, lsig)[0]:
                            chosen, why = dc, f"cause {dev}"
                            break
                lstate[lc.id] = lsig[1]
                llevels[lc.id] = lg.levels_at(lc, t, llevels.get(lc.id))
                compare_levels(tally, chosen, llevels[lc.id], key, t)
            else:
                why = "candidate not in ledger"
            ledger_reason = lsig[1][2] if lc is not None else None
            tally.add("candidate_instant", verdict, why.split(" | ")[0][:120] if verdict == "DISCREPANCY" else why,
                      (key, iso(t), why, ledger_reason) if verdict != "PASS" else None)
            if trace is not None and verdict == "DISCREPANCY":
                trace.append((key, iso(t), why))
            if setups is not None and chosen.state == "ACTIONABLE" and c0.state != "ACTIONABLE":
                setups.append((key, iso(t)))
            cands[key] = chosen
            done.add(key)
        decide(mk, led, tally, cands, U, t, decisions)
    # ledger candidates never created by the oracle
    grouped = {x: a for a in sr_anchors if a.path == "poi" for x in (a.id,) + a.members}
    for lc in led.cands.values():
        if lc.id not in seen_ledger:
            a = grouped.get(lc.anchor) if lc.module == "sr" else None
            if a is not None and (lc.module, lc.direction, getattr(a, "chosen", a.id)) in cands:
                why = "cause D2_poi_group_reranked: a second candidate for an already-seeded POI group"
            else:
                why = "missing_in_oracle"
            tally.add("candidate", "DISCREPANCY", why, (lc.key, iso(lc.detected_at)))
    lref = {(MODS[r["module_id"]], r["direction"], r["anchors"][0], parse(r["t"])) for r in led.refused}
    oref = set(oracle_refused)
    for x in oref & lref:
        tally.add("seed_refused", "PASS")
    d2 = {x for a in sr_anchors if a.path == "poi" and len(a.admissible_primaries) > 1 for x in (a.id,) + a.members}
    for x in sorted(oref - lref):
        tally.add("seed_refused", "DISCREPANCY", "oracle_only" + (" (consequence of D2)" if x[2] in d2 else ""),
                  (x[:3], iso(x[3])))
    for x in sorted(lref - oref):
        tally.add("seed_refused", "DISCREPANCY", "ledger_only" + (" (consequence of D2)" if x[2] in d2 else ""),
                  (x[:3], iso(x[3])))
    return cands, decisions


MODS = {"sweep_reclaim": "sr", "breakout_retest": "bo"}


def compare_levels(tally: Tally, c: en.Cand, ll: dict | None, key, t):
    if c.levels is None or ll is None or c.state in en.TERMINAL or en.STAGE.get(c.state, 0) < 2:
        return
    o = c.levels
    fields = {
        "entry_ref": (o["entry_ref"], Decimal(ll["entry_ref"])),
        "stop": (o["stop"], Decimal(ll["stop"]) if ll.get("stop") is not None else None),
        "target": (o["target"], Decimal(ll["targets"][0]["price"]) if ll.get("targets") else None),
        "invalidation": (o["invalidation"], tuple(sorted(
            (x["tf"], Decimal(x.get("close_beyond") or x.get("close_at_or_beyond")), x["side"])
            for x in ll["invalidation"]))),
        "entry_zone": (o["entry_zone"], tuple(Decimal(v) for v in ll["entry_zone"]) if ll.get("entry_zone") else None),
    }
    for name, (a, b) in fields.items():
        same = a == b
        if not same and isinstance(a, Decimal) and isinstance(b, Decimal):
            same = abs(a - b) <= TOL
        tally.add("levels:" + name, "PASS" if same else "DISCREPANCY", "" if same else name,
                  None if same else (key, iso(t), str(a), str(b)))
    if o["basis"] and ll.get("targets") and ll["targets"][0]["basis"] not in o["basis"]:
        tally.add("levels:target_basis", "DISCREPANCY", "basis", (key, iso(t), o["basis"], ll["targets"][0]["basis"]))
    elif o["basis"]:
        tally.add("levels:target_basis", "AMBIGUOUS" if len(o["basis"]) > 1 else "PASS",
                  "equal-price targets" if len(o["basis"]) > 1 else "")
    exp = iso(o["expires_at"]) == ll["expires_at"]
    tally.add("levels:expires_at (12_… §17 item 5 convention)", "PASS" if exp else "DISCREPANCY",
              "" if exp else "expires_at", None if exp else (key, iso(t), iso(o["expires_at"]), ll["expires_at"]))


def decide(mk, led, tally, cands, U, t, decisions):
    """12_… §5.4 / §5.5: decision class from the best stage and opposite-direction conflicts at AWAITING or later.
    Whether a conflict blocks only when it involves the best candidate is not settled by the text: both readings."""
    lead = led.assessments[t]["decision"]
    if all(U.values()):
        options = {"UNEVALUABLE"}
    else:
        live = [c for c in cands.values() if c.open]
        if not live:
            options = {"WAIT"}
        else:
            top = max(en.STAGE[c.state] for c in live)
            best = [c for c in live if en.STAGE[c.state] == top]
            aw = [c for c in live if en.STAGE[c.state] >= 2]
            conflict_any = len({c.direction for c in aw}) > 1
            name = {3: "SETUP", 2: "WATCH"}.get(top, "WAIT")
            options = set()
            options.add("WAIT" if conflict_any else name)
            for b in best:
                involves = any(c.direction != b.direction for c in aw) and en.STAGE[b.state] >= 2
                options.add("WAIT" if involves else name)
    decisions[lead] += 1
    if lead in options:
        tally.add("decision", "PASS" if len(options) == 1 else "AMBIGUOUS",
                  "" if len(options) == 1 else "conflict scope: any pair vs pairs with the best candidate")
    else:
        tally.add("decision", "DISCREPANCY", f"oracle {sorted(options)} ledger {lead}", iso(t))


def code_identity() -> dict:
    here = Path(__file__).resolve().parent
    return {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(here.glob("*.py"))}


def report(tally: Tally, led: lg.Ledger, stats: dict, seconds: float) -> dict:
    counts = defaultdict(dict)
    for (unit, verdict), n in sorted(tally.counts.items()):
        counts[unit][verdict] = n
    reasons = {f"{u} {v}": dict(c) for (u, v), c in sorted(tally.detail.items()) if u != "reading_sensitive"}
    d1 = [f for f in tally.findings if "D1_" in f["why"]]
    by_cand = defaultdict(list)
    for f in d1:
        by_cand[tuple(f["at"][0])].append(f["at"][1])
    roots = []
    for key, ts in sorted(by_cand.items()):
        lc = led.by_key[key]
        setup = any(r["type"] == "transition" and r["to"][0] == "ACTIONABLE" for rs in lc.by_t.values() for r in rs)
        last = max((r for rs in lc.by_t.values() for r in rs if r["type"] == "transition"), key=lambda r: r["seq"])
        roots.append({"candidate": list(key), "ledger_id": lc.id, "first": min(ts), "last": max(ts),
                      "instants": len(ts), "ledger_reached_setup": setup,
                      "ledger_end": [last["to"][0], last["to"][1], last["reason"]]})
    return {
        "status": STATUS,
        "compared_run": io.LEDGER_RUN,
        "versions": {"engine": "eng-0.2", "modules": ["sr-0.3", "bo-0.2"], "facts": "lq-0.5"},
        "inputs": io.identity() | {"m1_rows": stats},
        "code_sha256": code_identity(),
        "period": {"from_exclusive": iso(io.DEV_FROM), "to_inclusive": iso(io.DEV_TO)},
        "counts": counts,
        "reasons": reasons,
        "readings": en.READINGS,
        "deviations": en.DEVIATIONS,
        "reading_sensitivity": dict(tally.detail[("reading_sensitive", "")]),
        "d1_candidates": roots,
        "coverage": {m: dict(sorted(c.items())) for m, c in sorted(tally.reached.items())},
        "ledger": {"candidates": len(led.cands), "assessments": len(led.assessments), "seed_refused": len(led.refused),
                   "held": sum(len(v) for v in led.held.values())},
        "seconds": round(seconds),
    }


def ledger_setups(led: lg.Ledger) -> set:
    out = set()
    for lc in led.cands.values():
        for t, rs in lc.by_t.items():
            if any(r["type"] == "transition" and r["to"][0] == "ACTIONABLE" for r in rs):
                out.add((lc.key, iso(t)))
    return out


def main(argv):
    t0 = time.time()
    led = lg.load(io.LEDGER)
    if io.sha256(io.LEDGER) != io.LEDGER_SHA256:
        raise SystemExit("the authoritative ledger hash does not match")
    mk, stats = prepare()
    tally, matched = Tally(), []
    simulate(mk, led, tally, setups=matched)
    pure, free = [], Tally()
    simulate(mk, lg.Ledger(led.cands, {}, led.assessments, led.refused, led.held), free, setups=pure)
    rep = report(tally, led, stats, time.time() - t0)
    lset = ledger_setups(led)
    ps = {(tuple(k), t) for k, t in pure}
    rep["setups"] = {
        "ledger": len(lset), "oracle_compared_run": len(matched),
        "oracle_documents_only": len(ps),
        "documents_only_vs_ledger": {"same": len(ps & lset), "oracle_only": sorted(map(str, ps - lset)),
                                     "ledger_only": sorted(map(str, lset - ps))},
        "by_module_ledger": dict(Counter(k[0] for k, _ in lset)),
    }
    rep["documents_only_decisions"] = {
        "PASS": free.counts[("decision", "PASS")], "AMBIGUOUS": free.counts[("decision", "AMBIGUOUS")],
        "differ_from_ledger": free.counts[("decision", "DISCREPANCY")],
        "differences": dict(free.detail[("decision", "DISCREPANCY")]),
        "instants": [f["at"] for f in free.findings if f["unit"] == "decision"],
        "note": "primary readings only, no ledger choice; a difference here is the effect of an admissible reading "
                "or a named deviation, not a verdict"}
    out = Path(argv[0]) if argv else OUT
    out.mkdir(parents=True, exist_ok=False)
    (out / "report.json").write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8")
    with (out / "findings.jsonl").open("w", encoding="utf-8") as fh:
        for f in tally.findings:
            fh.write(json.dumps(f, sort_keys=True) + "\n")
    print(json.dumps(rep["counts"], indent=1, sort_keys=True))
    print("out", out)


if __name__ == "__main__":
    main(sys.argv[1:])
