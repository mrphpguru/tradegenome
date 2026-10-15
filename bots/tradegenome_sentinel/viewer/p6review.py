"""P6 Trade Review (SIM-OW-1) for the replay viewer: read-only access to the immutable P6 run and append-only owner
review records (docs/AiBot/TradeGenomeSentinel/17_P6_SIM_OW_1_REVIEW_SHEET.md; 11_LIVE_VIEWER.md §9).

- Serves only the five SIM-OW-1 trades of run `p6_682c7a465b785170`, base variant, module book.
- Refuses to serve when any file hash differs from the run's `manifest.json`, when the run folder name differs from its
  plan hash, when a selected record is missing, duplicated or not a closed trade, or when any of its times lies outside
  the development period (no validation or holdout date is ever served).
- Each served trade is checked against its source P4 candidate in the P4 ledger named by the run: candidate id,
  `ledger_seq`, the SETUP instant and the levels at it.
- Review results (pass / discrepancy / unable_to_verify, plus a note) are new files under
  `storage/bot-sentinel/p6-reviews/<run>/`, outside the P5 verdict folder and outside the run. Nothing is overwritten;
  the latest record of a trade is its current result, and every earlier record stays as history.
Nothing here edits the P6 run, the P4 ledger, a summary, a verdict or a snapshot.
"""
from __future__ import annotations

import hashlib
import json
import os
import re
import threading
from datetime import datetime, timezone
from pathlib import Path

UTC = timezone.utc
REPO = Path(__file__).resolve().parents[3]
RESEARCH = REPO / "storage/bot-sentinel/research"
RUN_NAME = "p6_682c7a465b785170"
REVIEW_ROOT = REPO / "storage/bot-sentinel/p6-reviews"
SHEET = REPO / "docs/AiBot/TradeGenomeSentinel/17_P6_SIM_OW_1_REVIEW_SHEET.md"
SIM_OW_1 = ("0231caf3e4addb45", "77b7bf87dd0797ea", "605d467449395610", "2ba8090bdbdc7547", "f43e31f631d68181")
DEV_FROM = datetime(2026, 2, 18, 18, 30, tzinfo=UTC)  # development = [2026-02-19, 2026-06-24) IST (lq-0.2 §5)
DEV_TO = datetime(2026, 6, 23, 18, 30, tzinfo=UTC)
VARIANT = "base"
MODULE_BOOKS = {"sweep_reclaim": "book:sweep_reclaim", "breakout_retest": "book:breakout_retest"}
RESULTS = ("pass", "discrepancy", "unable_to_verify")
MAX_NOTES = 4000
PENDING = "Expected values from the immutable P6 run. Owner chart verification is pending; nothing here is an " \
          "accepted result."
_ID = re.compile(r"^[0-9a-f]{16}$")
_lock = threading.Lock()


class P6ReviewError(Exception):
    pass


def sha256(path: Path) -> str:
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def _sec(iso: str) -> int:
    return int(datetime.fromisoformat(iso).timestamp())


def _row(r: dict, fee_model: str = "coindcx-fee-1", slippage: str = "0.10") -> dict:
    return next(x for x in r["rows"] if x["fee_model"] == fee_model and x["slippage_per_fill"] == slippage)


def verify_run(run_dir: Path) -> dict:
    manifest_path = run_dir / "manifest.json"
    if not manifest_path.exists():
        raise P6ReviewError(f"{run_dir.name}: no manifest.json")
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    if run_dir.name != f"p6_{manifest.get('plan_hash')}":
        raise P6ReviewError(f"{run_dir.name}: the folder name does not match the manifest plan hash")
    for name in ("plan.json", "sim.jsonl", "metrics.json"):
        want = manifest.get("files", {}).get(name)
        if not want or not (run_dir / name).exists() or sha256(run_dir / name) != want:
            raise P6ReviewError(f"{run_dir.name}/{name}: sha256 differs from manifest.json; refusing to serve")
    return manifest


def _trade(r: dict) -> dict:
    lv = r["levels_at_C"]
    ex = r["exit"]
    return {
        "id": r["candidate"], "module": r["module"], "module_id": r["module"].split("@")[0], "book": r["book"],
        "variant": r["variant"], "direction": r["direction"], "sim_seq": r["seq"], "ledger_seq": r["ledger_seq"],
        "C": _sec(r["C"]), "A": _sec(r["A"]), "day": datetime.fromisoformat(r["C"]).date().isoformat(),
        "entry": {"at": _sec(r["entry"]["at"]), "close": _sec(r["entry"]["at"]) + 60, "price": r["entry"]["price"]},
        "exit": {"at": _sec(ex["at_bar_open"]), "known_at": _sec(ex["known_at"]), "price": ex["price"],
                 "reason": ex["reason"], "ambiguous": ex["ambiguous"], "gap_fill": ex["gap_fill"],
                 "gap_through_target": ex["gap_through_target"]},
        "stop": lv["stop"], "target": lv["targets"][0]["price"], "one_r": r["one_r"], "room_at_fill": r["room_at_fill"],
        "bars_held": r["bars_held"], "gross_r": r["gross"]["r"], "net_r_fee1_slip010": _row(r)["net_r"],
        "p4_levels_at_C": {"entry_ref": lv["entry_ref"], "stop": lv["stop"], "target": lv["targets"][0]["price"]},
        "labels": r["labels"],
    }


def verify_mapping(trades: list[dict], ledger_path: Path, ledger_sha256: str) -> None:
    """Every trade against its source P4 candidate: id, ledger_seq, SETUP instant and levels (one streaming pass)."""
    if sha256(ledger_path) != ledger_sha256:
        raise P6ReviewError("the P4 ledger differs from the one the P6 run names")
    want = {t["id"]: t for t in trades}
    found, seen = {}, set()
    with open(ledger_path, encoding="utf-8") as f:
        for line in f:
            r = json.loads(line)
            if r["type"] == "candidate" and r["candidate"]["id"] in want:
                c = r["candidate"]
                t = want[c["id"]]
                seen.add(c["id"])
                if f"{c['module_id']}@{c['module_version']}" != t["module"] or c["direction"] != t["direction"]:
                    raise P6ReviewError(f"{c['id']}: module or direction differs from the P4 candidate")
            if r["type"] == "transition" and r["candidate"] in want and r["to"][0] == "ACTIONABLE":
                found[r["candidate"]] = r
    for cid, t in want.items():
        if cid not in seen:
            raise P6ReviewError(f"{cid}: not a candidate of the P4 ledger")
        a = found.get(cid)
        if a is None:
            raise P6ReviewError(f"{cid}: no ACTIONABLE transition in the P4 ledger")
        lv = a["levels"]
        if (a["seq"], _sec(a["t"])) != (t["ledger_seq"], t["C"]) or \
                (lv["entry_ref"], lv["stop"], lv["targets"][0]["price"]) != tuple(t["p4_levels_at_C"].values()):
            raise P6ReviewError(f"{cid}: ledger_seq, SETUP time or levels differ from the P4 ledger")


class P6Review:
    def __init__(self, run_dir: Path, manifest: dict, plan: dict, trades: list[dict], review_root: Path) -> None:
        self.run_dir, self.manifest, self.plan, self.trades = run_dir, manifest, plan, trades
        self.review_dir = review_root / run_dir.name
        self.by_id = {t["id"]: t for t in trades}

    @classmethod
    def load(cls, run_dir: Path = RESEARCH / RUN_NAME, ids=SIM_OW_1, review_root: Path = REVIEW_ROOT,
             dev=(DEV_FROM, DEV_TO), ledger_dir: Path | None = RESEARCH) -> P6Review:
        manifest = verify_run(run_dir)
        plan = json.loads((run_dir / "plan.json").read_text(encoding="utf-8"))
        picked: dict[str, list[dict]] = {i: [] for i in ids}
        with open(run_dir / "sim.jsonl", encoding="utf-8") as f:
            for line in f:
                r = json.loads(line)
                if r["variant"] == VARIANT and r["candidate"] in picked and \
                        r["book"] == MODULE_BOOKS.get(r["module"].split("@")[0]):
                    picked[r["candidate"]].append(r)
        trades = []
        for i in ids:
            rs = picked[i]
            if len(rs) != 1 or rs[0]["kind"] != "trade":
                raise P6ReviewError(f"{i}: expected one closed trade in the module book, found {len(rs)}")
            t = _trade(rs[0])
            lo, hi = int(dev[0].timestamp()), int(dev[1].timestamp())
            if not (lo <= t["C"] and t["exit"]["known_at"] <= hi):
                raise P6ReviewError(f"{i}: lies outside the development period; validation and holdout are sealed")
            trades.append(t)
        if ledger_dir is not None:
            inputs = plan["inputs"]
            verify_mapping(trades, ledger_dir / inputs["ledger_run"] / "ledger.jsonl", inputs["ledger_sha256"])
        return cls(run_dir, manifest, plan, trades, review_root)

    # ---- serving -----------------------------------------------------------------------------------------------

    def payload(self) -> dict:
        return {"run": self.run_dir.name, "plan_hash": self.manifest["plan_hash"],
                "sim_version": self.manifest["sim_version"], "sim_sha256": self.manifest["files"]["sim.jsonl"],
                "ledger_run": self.plan["inputs"]["ledger_run"], "variant": VARIANT, "status": PENDING,
                "results": list(RESULTS), "trades": self.trades,
                "reviews": {t["id"]: self.history(t["id"]) for t in self.trades}}

    # ---- append-only review records ------------------------------------------------------------------------------

    def history(self, cid: str) -> dict:
        records, errors = [], []
        for p in sorted(self.review_dir.glob(f"{cid}_*.json")) if self.review_dir.exists() else []:
            try:
                r = json.loads(p.read_text(encoding="utf-8"))
                if r.get("candidate") != cid or r.get("run") != self.run_dir.name or r.get("result") not in RESULTS:
                    raise ValueError("record does not belong to this trade and run")
                records.append({**r, "record": p.name})
            except (ValueError, json.JSONDecodeError) as e:
                errors.append({"record": p.name, "error": str(e)})
        records.sort(key=lambda r: (r["saved_at"], r["record"]))
        return {"records": records, "latest": records[-1] if records else None, "errors": errors}

    def save(self, body: dict) -> dict:
        cid, result, notes = body.get("candidate"), body.get("result"), body.get("notes") or ""
        if body.get("run") != self.run_dir.name:
            raise ValueError(f"the review must name run {self.run_dir.name}")
        if not isinstance(cid, str) or not _ID.match(cid) or cid not in self.by_id:
            raise ValueError("unknown trade: only the SIM-OW-1 trades of this run can be reviewed")
        if result not in RESULTS:
            raise ValueError(f"result must be one of {', '.join(RESULTS)}")
        if not isinstance(notes, str) or len(notes) > MAX_NOTES:
            raise ValueError(f"notes must be text of at most {MAX_NOTES} characters")
        t = self.by_id[cid]
        now = datetime.now(UTC)
        record = {"kind": "p6_trade_review", "run": self.run_dir.name, "plan_hash": self.manifest["plan_hash"],
                  "sim_sha256": self.manifest["files"]["sim.jsonl"], "variant": VARIANT, "book": t["book"],
                  "candidate": cid, "sim_seq": t["sim_seq"], "ledger_run": self.plan["inputs"]["ledger_run"],
                  "result": result, "notes": notes, "saved_at": now.isoformat(),
                  "expected": {"entry": t["entry"], "exit": t["exit"], "stop": t["stop"], "target": t["target"]},
                  "source": "viewer P6 Trade Review"}
        data = (json.dumps(record, indent=1, sort_keys=True) + "\n").encode("utf-8")
        with _lock:
            self.review_dir.mkdir(parents=True, exist_ok=True)
            stamp = now.strftime("%Y%m%dT%H%M%S%f")
            for n in range(1000):
                path = self.review_dir / f"{cid}_{stamp}{'' if n == 0 else f'_{n}'}.json"
                tmp = path.with_suffix(".tmp")
                try:
                    with open(tmp, "xb") as f:
                        f.write(data)
                    os.link(tmp, path)  # fails if the name exists: a record is never overwritten
                    os.unlink(tmp)
                    break
                except FileExistsError:
                    if tmp.exists() and not path.exists():
                        raise
                    if tmp.exists():
                        os.unlink(tmp)
            else:
                raise ValueError("could not allocate a new review record name")
        return {"saved": path.name, "history": self.history(cid)}
