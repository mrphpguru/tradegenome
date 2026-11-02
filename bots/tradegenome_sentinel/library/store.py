"""Read, check and update the strategy library files (doc 48 §3).

    strategy_library/entries/<entry>/entry.json
    strategy_library/entries/<entry>/versions/<version>/version.json      rules frozen by a fingerprint
    strategy_library/entries/<entry>/versions/<version>/chart.json        optional, shared by the runs
    strategy_library/entries/<entry>/versions/<version>/reviews/<who>.json
    strategy_library/entries/<entry>/versions/<version>/runs/<run>/run.json + trades.json
"""
from __future__ import annotations

import hashlib
import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3] / "docs/AiBot/TradeGenomeSentinel/strategy_library"
KINDS = {"strategy", "engine"}
STATUSES = {
    "strategy": ["idea", "specced", "testing", "tested", "promising", "parked", "rejected", "validation", "shadow",
                 "live", "retired"],
    "engine": ["idea", "specced", "experiment", "display", "live", "superseded", "rejected"],
}
PERIODS = {"development", "validation", "holdout", "forward", "live"}
SEALED = {"validation", "holdout"}
RESULTS = {"win", "loss", "other"}
ID = re.compile(r"^[a-z0-9][a-z0-9._-]{0,63}$")
TIME = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$")


def read(p):
    return json.loads(Path(p).read_text(encoding="utf-8"))


def write(p, obj):
    Path(p).write_text(json.dumps(obj, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")


def fingerprint(version):
    canon = json.dumps({"rules": version.get("rules"), "parameters": version.get("parameters")}, sort_keys=True,
                       ensure_ascii=False, separators=(",", ":"))
    return hashlib.sha256(canon.encode("utf-8")).hexdigest()[:12]


def comparable_key(run):
    """Runs are like-for-like only with the same market, timeframe, period window, costs and data file."""
    c = run.get("costs", {})
    key = [run.get("market"), run.get("timeframe"), run.get("period", {}).get("from"), run.get("period", {}).get("to"),
           c.get("fee_per_fill"), c.get("slippage_pts"), c.get("spread"), run.get("data", {}).get("sha256")]
    return hashlib.sha256(json.dumps(key).encode()).hexdigest()[:10]


def entries(root=ROOT):
    base = Path(root) / "entries"
    return sorted(p for p in base.iterdir() if p.is_dir()) if base.exists() else []


def versions(entry_dir):
    base = entry_dir / "versions"
    return sorted((p for p in base.iterdir() if (p / "version.json").exists()), key=lambda p: _vkey(p.name)) if base.exists() else []


def runs(version_dir):
    base = version_dir / "runs"
    return sorted((p for p in base.iterdir() if (p / "run.json").exists()), key=lambda p: _natural(p.name)) if base.exists() else []


def _vkey(v):
    return [int(x) if x.isdigit() else x for x in re.split(r"[.]", v)]


def _natural(s):
    """b1-e1-tp2-sl2 before b1-e1-tp10-sl10"""
    return [(0, int(x), "") if x.isdigit() else (1, 0, x) for x in re.split(r"(\d+)", s)]


def check_trades(trades, where):
    errs = []
    for t in trades:
        tag = f"{where} {t.get('id', '?')}"
        for k in ("id", "side", "entry_time", "exit_time", "entry", "exit", "result", "net_pts", "net_usd"):
            if k not in t:
                errs.append(f"{tag}: missing {k}")
        if t.get("side") not in ("long", "short"):
            errs.append(f"{tag}: side must be long or short")
        if t.get("result") not in RESULTS:
            errs.append(f"{tag}: result must be one of {sorted(RESULTS)}")
        for k in ("entry_time", "exit_time"):
            if k in t and not TIME.match(t[k]):
                errs.append(f"{tag}: {k} must be UTC like 2026-03-04T05:06:00Z")
        if t.get("entry_time", "") > t.get("exit_time", "~"):
            errs.append(f"{tag}: exit before entry")
    ids = [t.get("id") for t in trades]
    if len(ids) != len(set(ids)):
        errs.append(f"{where}: trade ids repeat")
    return errs


def check(root=ROOT):
    """Returns (errors, warnings). Errors break the format; warnings are shown on the page."""
    errs, warns = [], []
    for e in entries(root):
        ep = e / "entry.json"
        if not ep.exists():
            errs.append(f"{e.name}: entry.json missing")
            continue
        ent = read(ep)
        if ent.get("id") != e.name or not ID.match(e.name):
            errs.append(f"{e.name}: id must equal the folder name (lower case, digits, . _ -)")
        if ent.get("kind") not in KINDS:
            errs.append(f"{e.name}: kind must be strategy or engine")
        elif ent.get("status") not in STATUSES[ent["kind"]]:
            errs.append(f"{e.name}: status must be one of {STATUSES[ent['kind']]}")
        if not ent.get("name"):
            errs.append(f"{e.name}: name missing")
        vids = []
        for v in versions(e):
            ver = read(v / "version.json")
            vids.append(v.name)
            if ver.get("id") != v.name:
                errs.append(f"{e.name}/{v.name}: version id must equal the folder name")
            if ver.get("parent") and not (e / "versions" / ver["parent"] / "version.json").exists():
                errs.append(f"{e.name}/{v.name}: parent version {ver['parent']} not found")
            stored, now = ver.get("fingerprint"), fingerprint(ver)
            if stored and stored != now and runs(v):
                errs.append(f"{e.name}/{v.name}: rules or parameters changed after runs were made "
                            f"({stored} → {now}); make a new version instead")
            for r in runs(v):
                run = read(r / "run.json")
                where = f"{e.name}/{v.name}/{r.name}"
                if run.get("id") != r.name or run.get("entry") != e.name or run.get("version") != v.name:
                    errs.append(f"{where}: id / entry / version must match the folders")
                per = run.get("period", {}).get("name")
                if per not in PERIODS:
                    errs.append(f"{where}: period.name must be one of {sorted(PERIODS)}")
                elif per in SEALED:
                    warns.append(f"{where}: uses the sealed {per} period")
                tp = r / "trades.json"
                if tp.exists():
                    errs += check_trades(read(tp).get("trades", []), where)
                if (run.get("code") or {}).get("uncommitted_changes"):
                    warns.append(f"{where}: made from uncommitted code")
        focus = ent.get("focus_run")
        if focus:
            fv, _, fr = focus.partition("/")
            if not (e / "versions" / fv / "runs" / fr / "run.json").exists():
                errs.append(f"{e.name}: focus_run {focus} not found")
    return errs, warns


def build(root=ROOT):
    """Check the files, then write each version's fingerprint and each run's measures and like-for-like key."""
    from bots.tradegenome_sentinel.library.metrics import measures

    errs, warns = check(root)
    if errs:
        return errs, warns, 0
    n = 0
    for e in entries(root):
        for v in versions(e):
            ver = read(v / "version.json")
            if ver.get("fingerprint") != fingerprint(ver):
                ver["fingerprint"] = fingerprint(ver)
                write(v / "version.json", ver)
            for r in runs(v):
                run = read(r / "run.json")
                tp = r / "trades.json"
                new = dict(run)
                if tp.exists():
                    new["measures"] = measures(read(tp).get("trades", []))
                new["comparable_key"] = comparable_key(run)
                if new != run:
                    write(r / "run.json", new)
                n += 1
    return errs, warns, n


def summary(root=ROOT):
    """The whole library in one object for the page: entries → versions → runs (headline measures only)."""
    out = []
    for e in entries(root):
        if not (e / "entry.json").exists():
            continue
        ent = read(e / "entry.json")
        ent["versions"] = []
        for v in versions(e):
            ver = read(v / "version.json")
            ver["runs"] = []
            for r in runs(v):
                run = read(r / "run.json")
                m = run.get("measures", {})
                ver["runs"].append({k: run.get(k) for k in ("id", "title", "primary", "market", "timeframe", "period",
                                                             "comparable_key", "created")}
                                   | {"path": r.relative_to(root).as_posix(),
                                      "measures": {k: m.get(k) for k in ("trades", "wins", "win_pct", "breakeven_win_pct",
                                                                         "total_net_usd", "avg_net_pts", "profit_factor",
                                                                         "max_drawdown_usd")}})
            ent["versions"].append(ver)
        ent["chart_reviews"] = [{"id": c.name, "title": read(c / "review.json").get("title"),
                                 "path": (c / "review.json").relative_to(root).as_posix()}
                                for c in sorted((e / "chart_reviews").glob("*/")) if (c / "review.json").exists()]
        out.append(ent)
    return out
