"""Ladder Backtest report (text), trade CSV and rule snapshot. Every figure is read from the canonical engine's final
snapshots; the rulebook version, its full rules and the assumptions are recorded with every report so a run can be
reproduced — a later change of the active version never changes a written report."""
from __future__ import annotations

import csv
import json
from collections import Counter
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.history import validation_lines
from bots.xau_screenshot.backtest.ladder import policy_title
from bots.xau_screenshot.backtest.ladder_backtest import (
    END_CLOSED,
    ENDS,
    EXIT_REASONS,
    SIDES,
    TP2_TITLES,
    LadderResult,
    LadderTrade,
    realized,
    unrealized,
)
from bots.xau_screenshot.backtest.ladder_journey import journey_report
from bots.xau_screenshot.backtest.ladder_journey import report_text as journey_text
from bots.xau_screenshot.rulebook.model import RuleError
from bots.xau_screenshot.rulebook.store import Version, parse_document

TITLE = "LADDER BACKTEST — canonical rulebook, price points × lots (historical simulation, no orders)"
NOT_COMPARABLE = ("Not comparable with the LEGACY Phase 1 pip strategy (v0: one 100% position, 1 pip = 0.01, 1.00 "
                  "stop, 0.05/0.15 bookings). Never read the two results as equivalent.")


def usdt_note(rules) -> str:
    return (f"USDT and INR are not reported: 1.00 lot = {rules.contract_size} troy oz comes from the CoinDCX instrument "
            "API but is not reconciled with a real fill, so 1 point-lot ≈ 1 USDT and ₹"
            f"{rules.usdt_inr}/USDT are illustrative conventions only.")


def rule_set_line(result: LadderResult) -> str:
    v = result.version
    return f"Rule set: {v.id} · {v.hash}{' (built-in)' if v.builtin else ''} — full rules in rules_{v.id}.json"


def pl(value: Decimal) -> str:
    return f"{value:+.4f}"


def _pct(k: int, n: int) -> str:
    return f"{k}/{n} ({k * 100 / n:.1f}%)" if n else f"{k}/0"


def _ref(v) -> str:
    return f"reference {'+' if v >= 0 else '−'} {abs(v):.2f}"


def configuration_lines(result: LadderResult) -> list[str]:
    c, r = result.config, result.data.rules
    return [
        "Configuration (reproducible):",
        f"  {rule_set_line(result)}",
        f"  Engine: backtest/ladder.py via ladder_inputs.run_signal (the Trade Simulator's engine)",
        f"  Stop policy: {policy_title(c.policy, r)} ({c.policy}) · TP2: {TP2_TITLES[c.tp2]} ({c.tp2})",
        f"  Signals: six-rule engine with Rule 5 room ≥ {r.min_room:.2f} price points",
        f"  Entries: E1 {r.e1_qty} at the next 15-minute open; E2 {r.e2_qty} / E3 {r.e3_qty} limits at "
        f"{r.e2_offset:.2f} / {r.e3_offset:.2f} adverse from E1; fixed stop {r.initial_stop:.2f} from E1",
        f"  Milestones from the weighted-average filled entry (frozen as the reference at +{r.m1_points:.2f}): "
        f"+{r.m1_points:.2f} book {r.m1_book_pct}%, cancel E2/E3, stop {_ref(r.m1_stop)} (BUY; mirrored for SELL); "
        f"TP1 +{r.m2_points:.2f} book {r.m2_book_pct}%, stop {_ref(r.m2_stop)}; TP2 +{r.m3_points:.2f} "
        f"{TP2_TITLES[c.tp2]}",
        "  D1: stops never loosen — at each stop movement the more protective of the proposed level and the active "
        "stop is kept (both logged)",
        f"  Replay limit: {r.replay_days} days per trade; one position at a time; quantities round down to "
        f"{r.lot_step}",
        "Assumptions:",
        "  Inside a 1-minute candle: open first (a passed stop fills at the open), then the adverse leg (limits, "
        "stop), then the favourable leg; a moved stop applies from the next minute; ambiguous minutes are counted.",
        "  Data: only 1-minute bars inside fully verified 15-minute candles (1m→15m parity); the first unverified or "
        "missing candle ends a replay as incomplete — no exit is invented. (The Phase 1 Backtest uses every clean "
        "1-minute bar, including those of candles that fail parity.)",
        "  Gross P&L in point-lots (price points × lots): no fees, spread, slippage or funding.",
        f"  {usdt_note(r)}",
        "  A signal decided while a trade is open is skipped. A trade open at its replay-window limit blocks signals "
        "until that limit; an incomplete replay blocks them until the data gap.",
    ]


def _block(name: str, trades: list[LadderTrade]) -> list[str]:
    closed = [t for t in trades if t.end == END_CLOSED]
    ends = Counter(t.end for t in trades)
    reasons = Counter(t.exit_reason for t in closed)
    lines = [f"{name}: {len(trades)} trades simulated"]
    lines += [f"  {end}: {ends.get(end, 0)}" for end in ENDS]
    if closed:
        results = [t.final.realized for t in closed]
        lines += [f"  Closed trades — realized total {pl(sum(results, Decimal(0)))} point-lots; mean "
                  f"{pl(sum(results, Decimal(0)) / len(results))}; above zero {_pct(sum(r > 0 for r in results), len(results))}, "
                  f"below zero {_pct(sum(r < 0 for r in results), len(results))}, zero "
                  f"{_pct(sum(r == 0 for r in results), len(results))}"]
        lines += ["  Exit reasons (closed trades):"]
        order = [*EXIT_REASONS, *sorted(set(reasons) - set(EXIT_REASONS))]
        lines += [f"    {r}: {_pct(reasons.get(r, 0), len(closed))}" for r in order]
        lines.append(f"    stop filled at a gapped 1-minute open: {sum(t.gap_fill for t in closed)}")
    open_ = [t for t in trades if t.end != END_CLOSED]
    if open_:
        lines.append(f"  Not closed ({len(open_)}): realized {pl(realized(open_))}, unrealized {pl(unrealized(open_))} "
                     "point-lots (marked at the last verified close — a mark, not an exit)")
    filled = Counter(t.final.filled_qty for t in trades)
    lines.append("  Filled quantity: " + " · ".join(f"{q}: {filled[q]}" for q in sorted(filled)))
    for n in (1, 2, 3):
        es = [t.final.entries[n - 1] for t in trades]
        why = Counter(e.reason for e in es if e.status == "cancelled")
        lines.append(f"  E{n}: filled {sum(e.status == 'filled' for e in es)}, cancelled "
                     f"{sum(e.status == 'cancelled' for e in es)}"
                     + (" (" + "; ".join(f"{r}: {k}" for r, k in why.most_common()) + ")" if why else "")
                     + f", still pending {sum(e.status == 'pending' for e in es)}")
    lines.append(f"  Ambiguous 1-minute candles: {sum(t.final.ambiguous for t in trades)} in "
                 f"{sum(t.final.ambiguous > 0 for t in trades)} trades")
    lines.append(f"  Total: realized {pl(realized(trades))} · unrealized {pl(unrealized(trades))} · combined "
                 f"{pl(realized(trades) + unrealized(trades))} point-lots")
    return lines


def report_text(result: LadderResult, header: list[str] | None = None) -> str:
    d = result.data
    lines = [TITLE, rule_set_line(result), NOT_COMPARABLE, ""]
    lines += header or []
    lines += configuration_lines(result) + [""]
    lines += [f"Data: {d.source}" + (f"; as of {d.as_of:%Y-%m-%d %H:%M}" if d.as_of else ""),
              *(f"  {line}" for line in validation_lines(d.validation)),
              f"  Verified 1-minute bars used: {len(d.minutes)}", ""]
    period = (f"{result.first_candle:%Y-%m-%d %H:%M} → {result.last_candle:%Y-%m-%d %H:%M}"
              if result.first_candle else "none")
    lines += [f"Signals (six-rule engine, replayed): candles evaluated {result.evaluated}, not evaluable "
              f"{result.not_evaluable}, WAIT {result.waits}; period {period}"]
    for side in SIDES:
        lines.append(f"  {side}: {result.signals[side]} signals · {result.skipped_open[side]} skipped while a trade "
                     f"was open · {result.refused[side]} refused by the stop policy")
    if result.refused_reasons:
        lines.append("  Refused (no other policy substituted): " +
                     "; ".join(f"{r}: {k}" for r, k in result.refused_reasons.most_common()))
    lines.append("")
    lines += _block("ALL", result.trades)
    for side in SIDES:
        lines += [""] + _block(side, [t for t in result.trades if t.side == side])
    return "\n".join(lines) + "\n"


CSV_COLUMNS = ["rule_set", "rule_hash", "signal_candle", "side", "entry_at", "entry_price", "stop_policy", "tp2", "initial_stop", "stop_source",
               "stop_distance", "end", "exit_reason", "exit_at", "steps", "filled_qty", "open_qty", "realized",
               "unrealized", "combined", "gap_fill", "ambiguous_minutes", "reference_entry",
               *(f"e{n}_{k}" for n in (1, 2, 3) for k in ("price", "status", "filled_at", "reason"))]


def trade_row(t: LadderTrade, rule_set: str = "") -> dict:
    f, plan = t.final, t.final.stop_plan
    row = {"rule_set": rule_set, "rule_hash": t.rules.hash, "signal_candle": t.signal_open.isoformat(), "side": t.side, "entry_at": t.entry_at.isoformat(),
           "entry_price": str(t.input.entry_price), "stop_policy": t.config.policy, "tp2": t.config.tp2,
           "initial_stop": str(plan.selected), "stop_source": plan.selected_kind, "stop_distance": str(plan.distance),
           "end": t.end, "exit_reason": t.exit_reason, "exit_at": t.exit_at.isoformat() if t.exit_at else "",
           "steps": t.steps, "filled_qty": str(f.filled_qty), "open_qty": str(f.open_qty), "realized": str(f.realized),
           "unrealized": str(f.unrealized), "combined": str(f.combined), "gap_fill": int(t.gap_fill),
           "ambiguous_minutes": f.ambiguous, "reference_entry": "" if f.reference is None else str(f.reference)}
    for e in f.entries:
        row.update({f"e{e.number}_price": str(e.price), f"e{e.number}_status": e.status,
                    f"e{e.number}_filled_at": e.filled_at.isoformat() if e.filled_at else "",
                    f"e{e.number}_reason": e.reason})
    return row


def write_trades_csv(trades: list[LadderTrade], path: Path, rule_set: str = "") -> Path:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, CSV_COLUMNS)
        w.writeheader()
        for t in trades:
            w.writerow(trade_row(t, rule_set))
    return path


class SnapshotConflict(RuntimeError):
    """A different file already has the snapshot's name: it is never overwritten."""


def snapshot_path(version: Version, folder: Path) -> Path:
    """Where `version`'s snapshot goes in `folder`; raises SnapshotConflict if an unrelated file is already there
    (an existing snapshot of exactly the same rule-set id and fingerprint is reused, not rewritten)."""
    path = Path(folder) / f"rules_{version.id}.json"
    if path.exists():
        try:
            doc, rules = parse_document(json.loads(path.read_text(encoding="utf-8")))
        except (OSError, ValueError, RuleError) as e:
            raise SnapshotConflict(f"{path.name} already exists and is not a rule snapshot ({e}) — not overwritten; "
                                   "choose another folder") from None
        if doc.get("id") != version.id or rules.hash != version.hash:
            raise SnapshotConflict(f"{path.name} already exists with different rules ({doc.get('id')} · {rules.hash}, "
                                   f"this run used {version.id} · {version.hash}) — not overwritten; choose another "
                                   "folder")
    return path


def write_version_snapshot(version: Version, folder: Path) -> Path:
    """The full immutable rule set, in the rulebook's own JSON format (importable, hash-checked), verified after
    writing: its id and fingerprint must be exactly `version`'s."""
    path = snapshot_path(version, folder)
    if not path.exists():
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(json.dumps(version.to_document(), indent=2, ensure_ascii=False), encoding="utf-8")
    doc, rules = parse_document(json.loads(path.read_text(encoding="utf-8")))
    if doc["id"] != version.id or rules.hash != version.hash or rules != version.rules:
        raise SnapshotConflict(f"{path.name} does not match {version.id} · {version.hash}")
    return path


def write_rules_snapshot(result: LadderResult, folder: Path) -> Path:
    """The full immutable rule set the run used (see write_version_snapshot)."""
    return write_version_snapshot(result.version, folder)


def write_report(result: LadderResult, folder: Path, header: list[str] | None = None) -> tuple[Path, Path]:
    folder.mkdir(parents=True, exist_ok=True)
    slug = result.config.slug
    text = folder / f"ladder_report_{slug}.txt"
    text.write_text(report_text(result, header), encoding="utf-8")
    write_rules_snapshot(result, folder)
    (folder / f"ladder_journey_{slug}.txt").write_text(journey_text(journey_report(result)), encoding="utf-8")
    return text, write_trades_csv(result.trades, folder / f"ladder_trades_{slug}.csv", result.version.id)
