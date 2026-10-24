"""P5: the P4 opportunity ledger as a read-only overlay source for the replay viewer (12_… §10 P5).

Reads one research run (`storage/bot-sentinel/research/p4_<hash>/`, written by `research/replay.py`) and serves
each candidate's own ledger records, unchanged in meaning, so the page can show the state as of the replay time:

- the run must have a `summary.json`, and the ledger's sha256 must equal the one the summary recorded;
- its facts hash must equal the snapshot the viewer shows, or the overlay is refused (candidates from another
  dataset would sit on the wrong facts);
- every record type, key and module version is checked against the P4 ledger contract (engines `eng-0.1`,
  `eng-0.2` and `eng-0.3`, `sweep_reclaim@sr-0.1/0.2/0.3/0.4/0.5`, `breakout_retest@bo-0.1/0.2`); anything else is refused,
  never guessed.

Nothing is recomputed, reconstructed or invented: a record the ledger does not hold is not shown. The ledger,
summary, facts and snapshots are opened read-only. Candidate verdicts (`correct` / `minor` / `wrong`) are saved as
new files under `storage/bot-sentinel/reviews/candidates/`, the same write-once contract as the fact reviews but in
their own folder, so a candidate verdict never marks a fact day reviewed. A `minor` or `wrong` verdict flags the
module's spec document for follow-up; nothing edits a spec.
"""
from __future__ import annotations

import hashlib
import json
import os
import re
import threading
from bisect import bisect_right
from datetime import date, datetime, timezone
from pathlib import Path

UTC = timezone.utc
REPO = Path(__file__).resolve().parents[3]
RESEARCH = REPO / "storage/bot-sentinel/research"
REVIEWS = REPO / "storage/bot-sentinel/reviews/candidates"
ENGINES = ("eng-0.1", "eng-0.2", "eng-0.3")  # 0.2: C4 conflict code on held stays (12_… §20); 0.3: pending
# conditions in rank key 4 (12_… §23). Same record contract.
SUPPORTED = {"sweep_reclaim": ("sr-0.1", "sr-0.2", "sr-0.3", "sr-0.4", "sr-0.5"),  # sr-0.3/0.4/0.5: 13_… §19/§20/§21
             "breakout_retest": ("bo-0.1", "bo-0.2")}  # 0.2: 12_… §19
TERMINAL = {"INVALIDATED", "EXPIRED", "UNEVALUABLE", "CLOSED", "CANCELLED"}
VERDICTS = ("correct", "minor", "wrong")
REQUIRED = {
    "module": ("module_id", "version", "params_hash", "phases", "spec_doc"),
    "candidate": ("t", "candidate", "reason", "evidence"),
    "transition": ("t", "candidate", "from", "to", "reason", "levels", "evidence"),
    "stay": ("t", "candidate", "state", "phase", "reason", "engine_reason", "levels", "evidence"),
    "held": ("t", "candidate", "code", "proposal"),
    "seed_refused": ("t", "module_id", "code", "anchors", "direction", "used_by"),
    "module_defect": ("t", "module_id", "violations"),
    "assessment": ("t", "decision", "reasons", "best", "ranked", "risk", "conflicts", "available_at"),
}
CANDIDATE_KEYS = ("id", "module_id", "module_version", "params_hash", "direction", "anchors", "secondary_anchors",
                  "detected_at", "state", "phase")
ID_RE = re.compile(r"^[0-9a-f]{16}$")
DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")


class CandidateLedgerError(Exception):
    """The overlay cannot be shown; the message says why, in words the page displays as is."""


class VerdictExists(ValueError):
    """A verdict is already recorded for this candidate in this run; an ordinary save never replaces it."""


class VerdictSupersede(ValueError):
    """A superseding verdict that does not replace exactly the candidate's effective verdict in this run."""


def _t(s: str) -> int:
    return int(datetime.fromisoformat(s).timestamp())


def runs(root: Path = RESEARCH) -> list[Path]:
    return sorted(p for p in root.glob("p4_*") if (p / "summary.json").exists() and (p / "ledger.jsonl").exists())


def run_info(root: Path = RESEARCH) -> list[dict]:
    """Every P4 run with a summary: its name, module versions, facts hash and period (for the run selector)."""
    out = []
    for p in runs(root):
        try:
            s = json.loads((p / "summary.json").read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        v = s.get("versions") or {}
        out.append({"run": p.name, "modules": sorted((v.get("modules") or {}).keys()), "period": s.get("period"),
                    "facts_sha256": (v.get("context") or {}).get("facts_sha256"),
                    "mtime": (p / "summary.json").stat().st_mtime})
    return sorted(out, key=lambda r: (r["mtime"], r["run"]), reverse=True)


def choose_run(facts_sha256: str, root: Path = RESEARCH, name: str | None = None) -> Path:
    """The named P4 run, or the newest one made over the snapshot the viewer shows."""
    if name is not None:
        if not re.match(r"^p4_[0-9a-f]{12}$", name) or not (root / name / "summary.json").exists():
            raise CandidateLedgerError(f"No P4 run named {name!r}.")
        return root / name
    found = runs(root)
    if not found:
        raise CandidateLedgerError(f"No P4 run with a ledger under {root} (run "
                                   "`python -m bots.tradegenome_sentinel.research.replay`).")
    match = []
    for p in found:
        try:
            s = json.loads((p / "summary.json").read_text(encoding="utf-8"))
        except (OSError, ValueError) as e:
            raise CandidateLedgerError(f"{p.name}/summary.json cannot be read: {e}") from None
        if s.get("versions", {}).get("context", {}).get("facts_sha256") == facts_sha256:
            match.append(p)
    if not match:
        raise CandidateLedgerError(f"No P4 run was made over this viewer's snapshot (facts {facts_sha256[:12]}); "
                                   f"runs found: {', '.join(p.name for p in found)}.")
    return max(match, key=lambda p: ((p / "summary.json").stat().st_mtime, p.name))


class CandidateLedger:
    def __init__(self, run: Path, summary: dict, modules: dict, candidates: dict, assessments: list) -> None:
        self.run, self.summary, self.modules = run, summary, modules
        self.candidates = candidates  # id → {..., history: [...]} in ledger order
        self.assessments = assessments  # compact, by time
        self._times = [a["t"] for a in assessments]
        self.first = min((c["detected"] for c in candidates.values()), default=None)
        self.last = max((c["history"][-1]["t"] for c in candidates.values()), default=None)

    # ---- loading ------------------------------------------------------------------------------------------------
    @classmethod
    def load(cls, run: Path, facts_sha256: str) -> CandidateLedger:
        try:
            summary = json.loads((run / "summary.json").read_text(encoding="utf-8"))
            raw = (run / "ledger.jsonl").read_bytes()
        except (OSError, ValueError) as e:
            raise CandidateLedgerError(f"The P4 run {run.name} cannot be read: {e}") from None
        versions = summary.get("versions") or {}
        if versions.get("engine") not in ENGINES:
            raise CandidateLedgerError(f"Unsupported ledger: engine {versions.get('engine')!r}, "
                                       f"overlay reads {', '.join(ENGINES)}.")
        if (versions.get("context") or {}).get("facts_sha256") != facts_sha256:
            raise CandidateLedgerError(f"The P4 run {run.name} was made over other facts than this viewer shows.")
        digest = hashlib.sha256(raw).hexdigest()
        if digest != summary.get("ledger_sha256"):
            raise CandidateLedgerError(f"The ledger of {run.name} does not match its summary (sha256 {digest[:12]} ≠ "
                                       f"{str(summary.get('ledger_sha256'))[:12]}); it was changed or truncated.")
        modules, candidates, assessments = {}, {}, []
        expect = 0
        for n, line in enumerate(raw.decode("utf-8").splitlines(), 1):
            try:
                r = json.loads(line)
            except ValueError:
                raise CandidateLedgerError(f"Ledger line {n} is not JSON.") from None
            kind = r.get("type") if isinstance(r, dict) else None
            if kind not in REQUIRED or r.get("seq") != expect or any(k not in r for k in REQUIRED[kind]):
                raise CandidateLedgerError(f"Ledger line {n}: unsupported record (type {kind!r}, seq {r.get('seq') if isinstance(r, dict) else None}).")
            expect += 1
            if kind == "module":
                if r["version"] not in SUPPORTED.get(r["module_id"], ()):
                    raise CandidateLedgerError(f"Unsupported module {r['module_id']}@{r['version']} (overlay reads "
                                               + ", ".join(f"{k}@{v}" for k, vs in SUPPORTED.items() for v in vs) + ").")
                modules[r["module_id"]] = {"version": r["version"], "params_hash": r["params_hash"],
                                           "phases": [p for p, _ in r["phases"]], "spec_doc": r["spec_doc"]}
            elif kind == "candidate":
                c = r["candidate"]
                if any(k not in c for k in CANDIDATE_KEYS) or c["module_id"] not in modules:
                    raise CandidateLedgerError(f"Ledger line {n}: a candidate record without its fields or module.")
                candidates[c["id"]] = {
                    "id": c["id"], "module_id": c["module_id"], "version": c["module_version"],
                    "params_hash": c["params_hash"], "direction": c["direction"], "anchors": c["anchors"],
                    "secondary_anchors": c["secondary_anchors"], "detected": _t(c["detected_at"]),
                    "history": [{"t": _t(r["t"]), "kind": "seed", "state": c["state"], "phase": c["phase"],
                                 "reason": r["reason"], "levels": None, "evidence": r["evidence"]}]}
            elif kind in ("transition", "stay", "held"):
                c = candidates.get(r["candidate"])
                if c is None:
                    raise CandidateLedgerError(f"Ledger line {n}: a {kind} for an unknown candidate.")
                prev = c["history"][-1]
                if kind == "transition":
                    if [prev["state"], prev["phase"]] != r["from"]:
                        raise CandidateLedgerError(f"Ledger line {n}: a transition that does not start where the "
                                                   "candidate was.")
                    c["history"].append({"t": _t(r["t"]), "kind": "transition", "state": r["to"][0],
                                         "phase": r["to"][1], "reason": r["reason"], "levels": r["levels"],
                                         "evidence": r["evidence"]})
                elif kind == "stay":
                    c["history"].append({"t": _t(r["t"]), "kind": "stay", "state": r["state"], "phase": r["phase"],
                                         "reason": r["reason"], "engine_reason": r["engine_reason"],
                                         "levels": r["levels"], "evidence": r["evidence"]})
                else:
                    p = r["proposal"] or {}
                    c["history"].append({"t": _t(r["t"]), "kind": "held", "state": prev["state"],
                                         "phase": prev["phase"], "reason": r["code"], "levels": None, "evidence": [],
                                         "proposed": [p.get("to_state"), p.get("to_phase")]})
            elif kind == "assessment":
                risk = {cid: {k: v.get(k) for k in ("rr_gross_display", "rr_net_display", "room", "stop_distance")}
                        | {"checks": [[c.get("name"), c.get("passed"), c.get("detail")] for c in v.get("checks", [])]}
                        for cid, v in (r["risk"] or {}).items()}
                assessments.append({"t": _t(r["t"]), "available_at": _t(r["available_at"]), "decision": r["decision"],
                                    "reasons": r["reasons"], "best": r["best"], "ranked": r["ranked"], "risk": risk,
                                    "conflicts": [[c["a"], c["b"], c["kind"], c["blocking"]] for c in r["conflicts"]]})
        if set(modules) != set(SUPPORTED):
            raise CandidateLedgerError(f"The run registers {sorted(modules)}; the overlay needs {sorted(SUPPORTED)}.")
        return cls(run, summary, modules, candidates, assessments)

    # ---- views --------------------------------------------------------------------------------------------------
    def info(self) -> dict:
        s = self.summary
        return {"run": self.run.name, "period": s.get("period"), "ledger_sha256": s.get("ledger_sha256"),
                "modules": self.modules, "first": self.first, "last": self.last, "days": self.days(),
                "suggested": self.suggested()}

    def suggested(self, n: int = 10) -> list[str]:
        """~10 days to review (12_… P5): every day with an sr SETUP (sr-0.1 has few), then the days with the most
        SETUPs and candidates; listed by date. A starting point only: any day can be opened."""
        ranked = sorted(self.days(), key=lambda r: (-r["sr_setups"], -r["setups"], -r["detected"], r["date"]))
        return sorted(r["date"] for r in ranked[:n])

    def days(self) -> list[dict]:
        """Per UTC day: candidates detected, SETUP transitions and ended candidates (to pick days to review)."""
        out: dict[str, dict] = {}
        for c in self.candidates.values():
            for h in c["history"]:
                d = datetime.fromtimestamp(h["t"], UTC).date().isoformat()
                row = out.setdefault(d, {"date": d, "detected": 0, "setups": 0, "sr_setups": 0, "ended": 0, "sr": 0,
                                         "bo": 0})
                if h["kind"] == "seed":
                    row["detected"] += 1
                    row["sr" if c["module_id"] == "sweep_reclaim" else "bo"] += 1
                if h["kind"] == "transition" and h["state"] == "ACTIONABLE":
                    row["setups"] += 1
                    row["sr_setups"] += c["module_id"] == "sweep_reclaim"
                if h["kind"] == "transition" and h["state"] in TERMINAL:
                    row["ended"] += 1
        return [out[d] for d in sorted(out)]

    def day(self, d: date) -> dict:
        """Every candidate alive at some instant of the UTC day, with its whole record list (the page hides records
        after the replay time), and the engine's assessments of the day."""
        start = int(datetime.combine(d, datetime.min.time(), UTC).timestamp())
        end = start + 86400
        cands = [c for c in self.candidates.values() if c["detected"] <= end and
                 (c["history"][-1]["state"] not in TERMINAL or c["history"][-1]["t"] >= start)]
        lo, hi = bisect_right(self._times, start - 1), bisect_right(self._times, end)
        return {"date": d.isoformat(), "start": start, "end": end, "run": self.run.name,
                "covered": self.summary.get("period"), "modules": self.modules,
                "candidates": sorted(cands, key=lambda c: (c["detected"], c["id"])),
                "assessments": self.assessments[lo:hi]}


# ---- candidate verdicts (write-once files) ------------------------------------------------------------------------

# ---- candidate verdicts: write-once records, corrected only by explicit supersession ---------------------------------
#
# A verdict record is one JSON file in REVIEWS; its record id is its file name (never renamed or rewritten). Records
# written from 2026-10-14 have deterministic names, so the file system enforces uniqueness atomically, across
# threads and processes:
#   {ledger_run}_{candidate_id}.json                      the first verdict of a candidate in a run
#   {ledger_run}_{candidate_id}_s{sha256(id)[:16]}.json  the one record allowed to supersede record `id`
# A superseding record adds two fields to the ordinary ones: `supersedes` (the record id it replaces) and
# `supersede_reason` (the reviewer's explanation, required). Each record is written whole to a temporary name and
# published with os.link, which fails if the name exists, so a refused or failed write publishes nothing. Older
# records (`{date}_{candidate}_{stamp}.json`, no `supersedes`) are read unchanged as first verdicts.


def _published(root: Path, name: str, record: dict) -> None:
    root.mkdir(parents=True, exist_ok=True)
    tmp = root / f".{name}.{os.getpid()}.{threading.get_ident()}.tmp"
    with open(tmp, "x", encoding="utf-8") as f:
        json.dump(record, f, indent=1)
    try:
        os.link(tmp, root / name)
    except FileExistsError:
        raise VerdictExists("another verdict was recorded for this candidate at the same time; nothing was written. "
                            "Reload the candidate to see the effective verdict.") from None
    finally:
        tmp.unlink()


def _checked(body: dict, ledger: CandidateLedger) -> tuple[dict, dict]:
    """The validated common fields of an ordinary or superseding verdict, and the candidate."""
    cid, verdict, d = body.get("candidate_id", ""), body.get("verdict", ""), body.get("date", "")
    if body.get("mode") == "live":
        raise ValueError("candidate verdicts are saved only from Replay")
    if verdict not in VERDICTS:
        raise ValueError(f"verdict must be one of {', '.join(VERDICTS)}")
    if not isinstance(cid, str) or not ID_RE.match(cid) or cid not in ledger.candidates:
        raise ValueError("unknown candidate")
    if not isinstance(d, str) or not DATE_RE.match(d):
        raise ValueError("bad date")
    c = ledger.candidates[cid]
    as_of = body.get("as_of_utc", "")
    try:
        as_of_t = _t(as_of)
    except (TypeError, ValueError):
        raise ValueError("as_of_utc must be an ISO time") from None
    if as_of_t < c["detected"]:
        raise ValueError("the candidate is not visible at that replay time")
    seen = [h for h in c["history"] if h["t"] <= as_of_t]
    record = {"kind": "candidate_review", "saved_at": datetime.now(UTC).isoformat(), "date": d, "candidate_id": cid,
              "module": f"{c['module_id']}@{c['version']}", "params_hash": c["params_hash"],
              "direction": c["direction"], "verdict": verdict, "notes": str(body.get("notes", ""))[:4000],
              "as_of_utc": as_of, "state_at_review": [seen[-1]["state"], seen[-1]["phase"], seen[-1]["reason"]],
              "spec_doc": ledger.modules[c["module_id"]]["spec_doc"], "spec_follow_up": verdict in ("minor", "wrong"),
              "ledger_run": ledger.run.name, "ledger_sha256": ledger.summary.get("ledger_sha256")}
    return record, c


def save_review(body: dict, ledger: CandidateLedger, root: Path | None = None) -> dict:
    """The first verdict of a candidate in a run. Refused when any verdict record exists for it (write-once)."""
    root = REVIEWS if root is None else root
    record, c = _checked(body, ledger)
    existing = reviews(root, ledger.run.name)["latest"].get(c["id"])
    if existing is not None:
        raise VerdictExists(f"a verdict ({existing['verdict']}) is already recorded for this candidate in this run; "
                            "verdicts are write-once and an ordinary save never replaces it. Use 'Supersede verdict' to "
                            "record a correction.")
    name = f"{ledger.run.name}_{c['id']}.json"
    _published(root, name, record)
    return {"saved": name, "spec_follow_up": record["spec_follow_up"]}


def supersede_review(body: dict, ledger: CandidateLedger, root: Path | None = None) -> dict:
    """A correction: a new record that replaces exactly the candidate's effective verdict in this run. The body names
    the record it supersedes (`supersedes`), gives a non-empty `supersede_reason` and `confirm: true`."""
    root = REVIEWS if root is None else root
    if body.get("confirm") is not True:
        raise ValueError("a superseding verdict must be confirmed explicitly (confirm: true)")
    reason = body.get("supersede_reason")
    if not isinstance(reason, str) or not reason.strip():
        raise ValueError("a superseding verdict needs a non-empty explanation (supersede_reason)")
    target = body.get("supersedes")
    if not isinstance(target, str) or not target.endswith(".json") or "/" in target or "\\" in target:
        raise ValueError("supersedes must name the record id (file name) of the verdict being replaced")
    record, c = _checked(body, ledger)
    state = reviews(root, ledger.run.name)["latest"].get(c["id"])
    if state is None:
        raise VerdictSupersede("this candidate has no verdict in this run to supersede; record an ordinary verdict")
    if state["status"] != "ok":
        raise VerdictSupersede(f"the verdict history of this candidate is inconsistent ({state['problem']}); nothing "
                               "can supersede it until the owner resolves it")
    if target not in [h["id"] for h in state["history"]]:
        raise VerdictSupersede(f"{target} is not a verdict of this candidate in run {ledger.run.name}")
    if target != state["file"]:
        raise VerdictSupersede(f"{target} is no longer the effective verdict (it was superseded); the effective "
                               f"verdict is {state['file']}")
    record["supersedes"] = target
    record["supersede_reason"] = reason.strip()[:4000]
    name = f"{ledger.run.name}_{c['id']}_s{hashlib.sha256(target.encode()).hexdigest()[:16]}.json"
    _published(root, name, record)
    return {"saved": name, "supersedes": target, "spec_follow_up": record["spec_follow_up"]}


def _chain(records: list[tuple[str, dict]]) -> dict:
    """Resolve one candidate's records (in one run) into its effective verdict, or a stated inconsistency. Exactly one
    root (a record superseding nothing); every other record supersedes an existing record of the same candidate and
    run; no record is superseded twice; every record lies on the single chain from the root (no orphan, no cycle)."""
    by_id = dict(records)
    roots = [i for i, r in records if not r.get("supersedes")]
    successors: dict[str, list[str]] = {}
    for i, r in records:
        if r.get("supersedes"):
            successors.setdefault(r["supersedes"], []).append(i)
    problem = None
    if len(roots) != 1:
        problem = f"{len(roots)} first verdicts" if roots else "no first verdict (a cycle or only superseding records)"
    elif any(t not in by_id for t in successors):
        problem = "a record supersedes a verdict that does not exist for this candidate and run"
    elif any(len(v) > 1 for v in successors.values()):
        problem = "a verdict is superseded by more than one record"
    chain = []
    if problem is None:
        cur, seen = roots[0], set()
        while cur is not None and cur not in seen:
            seen.add(cur)
            chain.append(cur)
            nxt = successors.get(cur, [])
            cur = nxt[0] if nxt else None
        if len(chain) != len(records):
            problem = "records outside the supersession chain (an orphan or a cycle)"
    order = chain if problem is None else sorted(by_id, key=lambda i: (by_id[i].get("saved_at") or "", i))
    history = [{"id": i, "verdict": by_id[i].get("verdict"), "notes": by_id[i].get("notes", ""),
                "saved_at": by_id[i].get("saved_at"), "supersedes": by_id[i].get("supersedes"),
                "supersede_reason": by_id[i].get("supersede_reason")} for i in order]
    if problem is not None:
        first = records[0][1]
        return {"status": "conflict", "problem": problem, "verdict": "conflict", "notes": "", "saved_at": None,
                "file": None, "module": first.get("module"), "spec_doc": first.get("spec_doc"), "spec_follow_up": False,
                "history": history, "count": len(records)}
    eff = by_id[chain[-1]]
    return {"status": "ok", "problem": None, "verdict": eff["verdict"], "notes": eff.get("notes", ""),
            "saved_at": eff["saved_at"], "file": chain[-1], "module": eff["module"], "spec_doc": eff["spec_doc"],
            "spec_follow_up": bool(eff.get("spec_follow_up")), "history": history, "count": len(records)}


def reviews(root: Path | None = None, run: str | None = None) -> dict:
    """The verdicts of one run, keyed by candidate id: for each candidate its effective verdict (the end of its
    supersession chain) with the whole chain as `history`, or `status: conflict` with the problem stated. A verdict
    belongs to its `ledger_run` and candidate id together, so a candidate id repeated in another run never shows it;
    records without a run never match. Also the module specs the effective verdicts flag for follow-up."""
    root = REVIEWS if root is None else root
    found: dict[str, list] = {}
    for p in sorted(root.glob("*.json")) if root.exists() else []:
        try:
            r = json.loads(p.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        if r.get("kind") != "candidate_review" or r.get("ledger_run") is None or r.get("ledger_run") != run:
            continue
        found.setdefault(r["candidate_id"], []).append((p.name, r))
    latest = {cid: _chain(recs) for cid, recs in found.items()}
    follow: dict[str, list] = {}
    for cid, r in sorted(latest.items()):
        if r["spec_follow_up"]:
            follow.setdefault(r["spec_doc"], []).append({"candidate_id": cid, "verdict": r["verdict"],
                                                         "module": r["module"], "file": r["file"]})
    return {"latest": latest, "spec_follow_up": follow}


def register(ledger: CandidateLedger, root: Path | None = None) -> dict:
    """The P5 review register of one run: every candidate of its ledger with its outcome and its effective verdict
    (or `unreviewed`, or `conflict`), plus counts of effective verdicts. Read-only."""
    saved = reviews(root, ledger.run.name)["latest"]
    rows = []
    for c in sorted(ledger.candidates.values(), key=lambda c: (c["detected"], c["id"])):
        h = c["history"]
        setup = next((x["t"] for x in h if x["kind"] == "transition" and x["state"] == "ACTIONABLE"), None)
        last = h[-1]
        v = saved.get(c["id"])
        rows.append({"id": c["id"], "module_id": c["module_id"], "version": c["version"], "direction": c["direction"],
                     "detected": c["detected"], "setup_at": setup, "final_state": last["state"],
                     "final_phase": last["phase"], "final_reason": next((x["reason"] for x in reversed(h) if x["reason"]), ""),
                     "last_t": last["t"], "verdict": v["verdict"] if v else "unreviewed",
                     "notes": v["notes"] if v else "", "saved_at": v["saved_at"] if v else None,
                     "file": v["file"] if v else None, "history_len": len(v["history"]) if v else 0,
                     "problem": v["problem"] if v else None})
    counts = {"total": len(rows), "reviewed": sum(r["verdict"] in VERDICTS for r in rows),
              "conflict": sum(r["verdict"] == "conflict" for r in rows),
              "superseded": sum(r["history_len"] > 1 and r["verdict"] in VERDICTS for r in rows),
              "unreviewed": sum(r["verdict"] == "unreviewed" for r in rows)}
    for v in VERDICTS:
        counts[v] = sum(r["verdict"] == v for r in rows)
    counts["setups"] = sum(r["setup_at"] is not None for r in rows)
    counts["by_module"] = {m: {"total": sum(r["module_id"] == m for r in rows),
                               "reviewed": sum(r["module_id"] == m and r["verdict"] in VERDICTS for r in rows)}
                           for m in sorted(ledger.modules)}
    return {"run": ledger.run.name, "modules": {k: v["version"] for k, v in ledger.modules.items()},
            "period": ledger.summary.get("period"), "counts": counts, "rows": rows}
