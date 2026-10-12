"""python -m bots.xau_screenshot.backtest {fetch | validate | run | ladder | parity}

`ladder` is the Ladder Backtest: the canonical rulebook (active version, or `--rules <id>`) through the shared
ladder engine, price points x lots. `run` reproduces the LEGACY Phase 1 pip strategy (v0) only — not the current
rules, and never equivalent to the Ladder Backtest.

Read-only market data; writes only under storage/bot-backtest/ (gitignored). Never touches the live coach's
attempts.jsonl or auto_state.json (parity only reads attempts.jsonl).
"""
from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.history import BACKTEST_DIR, download, load_cache, validate, validation_lines
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, TRAIL
from bots.xau_screenshot.backtest.ladder_backtest import BATCH_POLICIES, LadderConfig, prepare_cache, run_points
from bots.xau_screenshot.backtest.ladder_report import SnapshotConflict, snapshot_path, write_report
from bots.xau_screenshot.backtest.legacy import LEGACY_LABEL, LEGACY_MIN_ROOM
from bots.xau_screenshot.backtest.replay import replay
from bots.xau_screenshot.backtest.report import report_text, write_trades_csv
from bots.xau_screenshot.backtest.run import simulate_all
from bots.xau_screenshot.backtest.simulate import BASELINE, PESSIMISTIC
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.rulebook import RuleError, RulebookStore, current

LIVE_LOG = REPO_ROOT / "storage" / "bot-coach" / "attempts.jsonl"  # read by `parity` only, never written


def _parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog="python -m bots.xau_screenshot.backtest",
                                description="Historical XAU-USDT 15m backtest (simulation only, no orders).")
    sub = p.add_subparsers(dest="command", required=True)
    f = sub.add_parser("fetch", help="download 15m + 1m history into the local cache (read-only GETs)")
    f.add_argument("--days", type=int, default=300, help="how far back to request (empty pages are skipped)")
    sub.add_parser("validate", help="validate the cached history and report the usable range")
    r = sub.add_parser("run", help="LEGACY Phase 1 pip strategy (v0, not the current rules): reproduce its reports")
    r.add_argument("--mode", choices=(BASELINE, PESSIMISTIC, "both"), default="both")
    r.add_argument("--fee-pct", type=Decimal, help="fee per fill, percent of notional (net results only with this)")
    r.add_argument("--qty", type=Decimal, help="XAU per trade (for USDT/INR)")
    r.add_argument("--usdt-inr", type=Decimal, help="USDT to INR rate (INR only with --qty)")
    r.add_argument("--out", type=Path, help="report directory (default storage/bot-backtest/reports/<time>)")
    lad = sub.add_parser("ladder", help="Ladder Backtest: the canonical rulebook through the shared ladder engine")
    lad.add_argument("--rules", metavar="VERSION", help="pin a saved rulebook version (default: the active version)")
    lad.add_argument("--rules-dir", type=Path, help=argparse.SUPPRESS)
    lad.add_argument("--policy", choices=BATCH_POLICIES, help="initial stop policy (default: the rule set's)")
    lad.add_argument("--tp2", choices=(CLOSE_ALL, TRAIL, "both"), default="both", help="TP2 choice")
    lad.add_argument("--out", type=Path, help="report directory (default storage/bot-backtest/ladder_reports/<time>)")
    sub.add_parser("parity", help="compare replayed decisions with the live coach's logged decisions (read-only)")
    for s in sub.choices.values():
        s.add_argument("--cache", type=Path, default=BACKTEST_DIR, help=argparse.SUPPRESS)
    return p


def _load(cache: Path):
    rows15, rows1, meta = load_cache(cache)
    as_of = min(datetime.fromisoformat(meta[r]["to"]) for r in ("15", "1"))
    v, candles, minutes = validate(rows15, rows1, as_of)
    return v, candles, minutes, meta


def main(argv: list[str] | None = None, out=print) -> int:
    args = _parser().parse_args(argv)
    if args.command == "fetch":
        end = datetime.now(CHART_TZ).replace(second=0, microsecond=0)
        paths = download(end - timedelta(days=args.days), end, args.cache)
        for resolution, path in paths.items():
            out(f"{resolution}m history cached: {path}")
        return 0

    if args.command == "ladder":
        return _ladder(args, out)
    v, candles, minutes, meta = _load(args.cache)
    for line in validation_lines(v):
        out(line)
    if args.command == "validate":
        return 0
    if not v.valid:
        out("No valid 15m bars: nothing to simulate.")
        return 1
    if args.command == "parity":
        rules = current()
        if rules.warning:
            out(f"Warning: {rules.warning}")
        out(f"Rule set: {rules.label} (decisions logged before this version was active used the rules then in force)")
        points = replay(candles, v.valid, min_room=rules.version.rules.min_room)
        by_open = {p.candle.opened_at: p for p in points}
        rows = [json.loads(line) for line in LIVE_LOG.read_text(encoding="utf-8").splitlines()] if LIVE_LOG.exists() else []
        same = differ = missing = 0
        for row in rows:
            p = by_open.get(datetime.fromisoformat(row["candle"]))
            if p is None or p.signal is None:
                missing += 1
            elif p.signal.value == row["decision"]:
                same += 1
            else:
                differ += 1
                out(f"  differs: {row['candle']} live {row['decision']} vs replay {p.signal.value}")
        out(f"Live-log parity: {same} same, {differ} different, {missing} not in the replayed range "
            f"({len(rows)} logged live decisions)")
        return 0

    out(LEGACY_LABEL)
    points = replay(candles, v.valid, min_room=LEGACY_MIN_ROOM)  # the legacy strategy's own signals
    stamp = datetime.now(CHART_TZ).strftime("%Y%m%d_%H%M%S")
    folder = args.out or args.cache / "reports" / stamp
    header = [f"Data: downloaded {meta['15']['downloaded_at'][:19]}; valid 15m bars {len(v.valid)} in "
              f"{len(v.spans)} span(s)"]
    header += ["Data validation:", *(f"  {line}" for line in validation_lines(v))]
    modes = (BASELINE, PESSIMISTIC) if args.mode == "both" else (args.mode,)
    for mode in modes:
        result = simulate_all(points, minutes, mode)
        text = report_text(result, header, args.fee_pct, args.qty, args.usdt_inr)
        folder.mkdir(parents=True, exist_ok=True)
        (folder / f"report_{mode}.txt").write_text(text, encoding="utf-8")
        write_trades_csv(result.trades, folder / f"trades_{mode}.csv", args.fee_pct)
        out(text)
    out(f"Reports written to {folder}")
    return 0


def _ladder(args, out) -> int:
    if out is print and hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(errors="replace")  # a cp1252 console cannot print the report's arrows / dashes
    store = RulebookStore(args.rules_dir)
    if args.rules:
        try:
            version = store.get(args.rules)
        except RuleError as e:
            out(f"Rule set {args.rules!r} cannot be used: {e}")
            return 2
    else:
        active = current(store)
        if active.warning:
            out(f"Warning: {active.warning}")
        version = active.version
    out(f"Rule set: {version.id} · {version.hash}{' (built-in)' if version.builtin else ''}")
    policy = args.policy or version.rules.stop_policy
    data = prepare_cache(args.cache, version=version)
    stamp = datetime.now(CHART_TZ).strftime("%Y%m%d_%H%M%S")
    folder = args.out or args.cache / "ladder_reports" / stamp
    try:
        snapshot_path(version, folder)  # an unrelated rules file there is never overwritten
    except SnapshotConflict as e:
        out(f"Not run: {e}")
        return 2
    for tp2 in ((CLOSE_ALL, TRAIL) if args.tp2 == "both" else (args.tp2,)):
        result = run_points(data, LadderConfig(policy, tp2))
        text, trades = write_report(result, folder)
        out(text.read_text(encoding="utf-8"))
        out(f"Ladder report: {text} · trades CSV: {trades}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
