"""Test now (mockup 115 phase 1; SB-3 §4c; owner 14 Dec 2026): the owner queues a test of an approved rule version on
the admin page; the public-lab job asks Laravel every minute (`php artisan strategy:test-runs due`) and runs each one
in a separate low-priority process, so the publisher loop never waits (speed rule). Sentinel never writes Laravel
tables: it reports with `start`, `finish <id> <result.json>` or `fail <id> <reason>`.

* official (period all): the bench's whole window with the sealed months, 1,000 random runs and the second market, once
  per version: when the nightly bench (or an earlier run) already tested this version + ir_hash, that same stored
  result is reported, so the sealed months are never looked at twice. Its result is written like the nightly one
  (public-bench/) unless the key belongs to a hand-coded strategy in registry.json (then reported only).
* explore (3m / 6m / custom): bench.explore, ending where the sealed months begin; no verdict.
* change (mockup 128): the version before with one single change, to show what each change did on its own; run like an
  explore over the whole window, after every other test, never an official result.

    python -m bots.tradegenome_sentinel.publiclab testrun <run json>    (the child process; the job starts it)
"""
from __future__ import annotations

import json
import subprocess
import sys
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import publish, wake

IST = timezone(timedelta(hours=5, minutes=30))
DAY_MS = 86_400_000
PERIOD_DAYS = {"3m": 91, "6m": 182}
CHILDREN: list[subprocess.Popen] = []
SEARCHES: list[subprocess.Popen] = []
MAX_CHILDREN = 1
# Hard caps on one test (22 Dec 2026: an MCX test reached 6.6 GB and the T40 swapped until the charts nearly stopped).
# Memory: the child's own address-space limit, so Python raises MemoryError and the run fails with a plain reason.
# Time: the job stops a child after MAX_MINUTES; a run 'running' for STALE_MINUTES with no child here (job restarted,
# process killed by hand) is marked failed, so no run hangs as 'running' and none is ever picked up twice.
MAX_MEMORY_MB = 2500
MAX_MINUTES = 30
STALE_MINUTES = 45


def artisan(*args: str) -> list[dict]:
    from bots.tradegenome_sentinel.publiclab import draft
    return draft.artisan("strategy:test-runs", *args)


def due(runner=artisan) -> list[dict]:
    out = runner("due")
    if out and isinstance(out[0], list):
        return out[0]
    return [r for r in out if isinstance(r, dict) and r.get("id")] if out and "error" not in out[0] else []


def _ms(day: str | None) -> int | None:
    if not day:
        return None
    y, m, d = (int(x) for x in day.split("-"))
    return int(datetime(y, m, d, tzinfo=IST).timestamp() * 1000)


def result_of(run: dict, minutes_of=None, now_ms: int | None = None, bench_dir: Path | None = None, chain=None, progress=None) -> dict:
    """The result JSON (SB-3 §4c) for one queued run, stamped with the rule engine's version (an older engine's official
    test can be run once more, config/strategy_stages.json › rule_engine)."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    return {**_result_of(run, minutes_of, now_ms, bench_dir, chain, progress), "engine": ir_eval.ENGINE_VERSION}


def _result_of(run: dict, minutes_of=None, now_ms: int | None = None, bench_dir: Path | None = None, chain=None, progress=None) -> dict:
    from bots.tradegenome_sentinel.strategies import bench, ir_eval, tracker
    exp = json.loads(Path(run["ir_file"]).read_text(encoding="utf-8"))
    st = ir_eval.entry_of(exp)
    if exp.get("check"):  # one single change of a version (mockup 128): its rule is in no list, so it is handed in
        st["engine_obj"] = ir_eval.engine_of(exp)
    mk = ir_eval.MARKET.get(run["market"], run["market"])
    second = ir_eval.MARKET.get(run.get("second_market") or "", run.get("second_market")) or None
    st["markets"] = {mk: {**(next(iter(st["markets"].values()))), "bench": {"second": second}}}
    kw = {"minutes_of": minutes_of} if minutes_of else {}
    if ((exp["ir"].get("position") or {}).get("instrument")) == "options":  # option legs: rupees on the stored chain (M3)
        from bots.tradegenome_sentinel.options import position
        w = bench.windows(now_ms)
        if run.get("period") in PERIOD_DAYS:
            lo, hi = w["sealed_from"] - PERIOD_DAYS[run["period"]] * DAY_MS, w["sealed_from"]
        else:
            lo, hi = _ms(run.get("from")) or w["start"], (_ms(run.get("to")) or w["sealed_from"]) + DAY_MS
        return position.explore({**exp["ir"], "market": run["market"]}, lo, hi, minutes_of=minutes_of, chain=chain, progress=progress)
    if run.get("kind") != "official":
        w = bench.windows(now_ms)
        if run.get("period") in PERIOD_DAYS:
            lo, hi = w["sealed_from"] - PERIOD_DAYS[run["period"]] * DAY_MS, w["sealed_from"]
        else:
            lo, hi = _ms(run.get("from")) or w["start"], (_ms(run.get("to")) or w["sealed_from"]) + DAY_MS
        if run.get("kind") == "change":
            kw["runs"] = 0  # only its trades are compared: no random control
        return bench.explore(st, mk, lo, hi, now_ms=now_ms, progress=progress, **kw)  # carries "trade_list"
    if bench.done(st, mk, bench_dir):  # already tested at this version + hash: the same result, no second sealed look
        b = json.loads(bench.path_of(st["id"], mk, bench_dir).read_text(encoding="utf-8"))
        return _official(b["public"], (b["baseline"].get("stats") or {}), b["baseline"].get("trades"))
    same = equivalent_code_result(exp["ir"], mk, bench_dir)
    if same is not None:  # the same rule as a hand-coded strategy already benched: its result, no second sealed look
        return same
    res = bench.bench(st, mk, second, now_ms, progress=progress, **kw)
    if st["id"] not in {x["id"] for x in tracker.registry()["strategies"]}:  # a hand-coded entry keeps its own file
        bench.write(st, mk, res, bench_dir)
    return _official({"verdict": res["verdict"], "verdict_basis": res["verdict_basis"],
                      "random_beaten_pct": res["test"]["random_beaten_pct"], "test": res["test"]}, res["full"], res["trades"])


RULE_KEYS = ("market", "tf", "tz", "days", "max_trades_per_day", "side", "direction_from", "setup", "entry", "stop",
             "target", "manage", "exit")


def equivalent_code_result(ir: dict, mk: str, bench_dir: Path | None = None) -> dict | None:
    """When a registry.json strategy names an IR file proven to give its own trades (`ir_equivalent`, a unit test
    holds the proof) and this IR has exactly those rules, that strategy's stored bench result."""
    from bots.tradegenome_sentinel.strategies import bench, tracker
    st = tracker.find(ir.get("key", ""))
    ref = (st or {}).get("ir_equivalent")
    if not ref:
        return None
    try:
        proven = json.loads((publish.REPO / ref).read_text(encoding="utf-8"))
        b = json.loads(bench.path_of(st["id"], mk, bench_dir).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None
    if any(ir.get(k) != proven.get(k) for k in RULE_KEYS) or b.get("version") != str(st["version"]):
        return None
    return _official(b["public"], (b["baseline"].get("stats") or {}), b["baseline"].get("trades"))


TRADE_KEYS = ("entry_ms", "exit_ms", "conf_ms", "side", "entry", "stop", "target", "exit", "exit_kind", "status", "r", "ses", "net_pts", "level", "mfe_r",
              "ctx_session", "ctx_session_move", "ctx_candle_atr", "ctx_trend", "ctx_vol", "ctx_vol_x")  # strategies/trade_context.KEYS


def trades_of(ts: list[dict] | None) -> list[dict]:
    """Every trade of a run for the panel's full result (net after fees; conf_ms = the signal candle, the story key)."""
    from bots.tradegenome_sentinel.strategies import tracker
    out = []
    for t in ts or []:
        row = {k: t.get(k) for k in TRADE_KEYS} | {k: t[k] for k in ("roll_pts", "rolls") if t.get(k)}
        if row["ses"] is None and row["entry_ms"]:
            row["ses"] = tracker.session(int(row["entry_ms"]))
        out.append(row)
    return out


def _official(pub: dict, full: dict, trades: list[dict] | None = None) -> dict:
    t = pub.get("test") or {}
    sec = t.get("second_market")
    return {"trades": int(full.get("trades") or 0), "net_r": full.get("net_r"), "win_pct": full.get("win_pct"),
            "random_beaten_pct": pub.get("random_beaten_pct"),
            "sealed": {"trades": (t.get("sealed") or {}).get("trades"), "net_r": (t.get("sealed") or {}).get("net_r")},
            "second_market": {"market": sec["market"], "trades": sec["trades"], "net_r": sec["net_r"]} if sec else None,
            "verdict": pub.get("verdict"), "verdict_basis": pub.get("verdict_basis"),
            "from_ms": t.get("from_ms"), "to_ms": t.get("to_ms"), "trade_list": trades_of(trades),
            "short_history": t.get("short_history") or [], "funnel": t.get("funnel")}


RESULTS = publish.REPO / "storage" / "bot-sentinel" / "strategy-test-runs"


def save(run_id: int, res: dict, folder: Path | None = None) -> Path:
    """Every run's full result kept as run-<id>.json (the panel's "Open the full result": every trade)."""
    folder = folder or RESULTS
    folder.mkdir(parents=True, exist_ok=True)
    p = folder / f"run-{int(run_id)}.json"
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(res), encoding="utf-8")
    tmp.replace(p)
    return p


def cap_memory(mb: int = MAX_MEMORY_MB) -> None:
    import resource
    resource.setrlimit(resource.RLIMIT_AS, (mb * 2**20, mb * 2**20))


def child(run: dict, runner=artisan, cap=None, folder: Path | None = None, **kw) -> dict:
    """One run, in its own process (memory capped): the result, then finish (or fail with the reason). The waiting
    screen reads its progress file until then."""
    from bots.tradegenome_sentinel.publiclab.progress import Progress
    told = Progress(run["id"], folder or RESULTS)
    told.start()
    try:
        return _child(run, runner, cap, folder, progress=told, **kw)
    finally:
        told.end()


def _child(run: dict, runner, cap, folder: Path | None, **kw) -> dict:
    try:
        if cap:
            cap()
        res = result_of(run, **kw)
    except MemoryError:
        return runner("fail", str(run["id"]), f"Stopped: this test needed more than {MAX_MEMORY_MB:,} MB of memory. "
                      "Nothing else was affected.")[0]
    except (SystemExit, Exception) as e:  # noqa: BLE001 - the owner sees why on the page
        return runner("fail", str(run["id"]), str(e)[:300] or type(e).__name__)[0]
    path = save(run["id"], res, folder)
    return runner("finish", str(run["id"]), str(path))[0]


def forget(run_id: int | None) -> None:
    """The progress file of a child that was stopped before it could remove it."""
    from bots.tradegenome_sentinel.publiclab.progress import path_of
    if run_id is not None:
        path_of(run_id, RESULTS).unlink(missing_ok=True)


def tick(runner=artisan, spawn=None, now=time.monotonic, watch=wake.watch) -> list[int]:
    """The owner's tests: at every note (wake.py) and every minute from the public-lab loop."""
    return tend(CHILDREN, "testrun", "test", MAX_MINUTES, STALE_MINUTES, MAX_CHILDREN, forget, runner, spawn, now, watch)


def tick_searches(runner=None, spawn=None, now=time.monotonic, watch=wake.watch) -> list[int]:
    """"Find a better version" (search.py): one at a time in its own place, so a test never waits behind a search."""
    from bots.tradegenome_sentinel.publiclab import search
    from bots.tradegenome_sentinel.publiclab.progress import path_of
    return tend(SEARCHES, "search", "search", search.MAX_MINUTES, search.STALE_MINUTES, 1, lambda i: path_of(i, search.FOLDER).unlink(missing_ok=True),
                runner or search.artisan, spawn, now, watch)


def tend(children: list, command: str, word: str, max_minutes: int, stale: int, most: int, forget, runner, spawn, now, watch) -> list[int]:
    """Stop a child past max_minutes, fail a run whose child died without a word, fail runs left 'running' with no child,
    then start what is queued, at most `most` at once, never waiting."""
    alive = []
    for c in children:
        rid = getattr(c, "run_id", None)
        if c.poll() is None and now() - getattr(c, "started", now()) > max_minutes * 60:
            c.kill()
            c.wait()
            forget(rid)
            runner("fail", str(rid), f"Stopped: this {word} ran longer than {max_minutes} minutes.")
        elif c.poll() is None:
            alive.append(c)
        elif c.returncode != 0 and rid is not None:  # killed (memory, by hand): the run never reported
            forget(rid)
            runner("fail", str(rid), f"Stopped: the {word} process ended without a result (code {c.returncode}).")
    children[:] = alive
    runner("stale", str(stale))
    started = []
    for run in due(runner):
        if len(children) >= most:
            break
        if (runner("start", str(run["id"]))[0] or {}).get("status") != "running":
            continue
        spawn = spawn or (lambda r: subprocess.Popen(["nice", "-n", "19", sys.executable, "-m", "bots.tradegenome_sentinel.publiclab",
                                                      command, json.dumps(r)], cwd=str(publish.REPO)))
        c = spawn(run)
        try:
            c.run_id, c.started = run["id"], now()
        except AttributeError:
            pass
        children.append(c)
        watch(c)
        started.append(run["id"])
    return started
