"""LEGACY Phase 1 pip-strategy reports (v0). Plain text and CSV; every percentage shows its numerator and
denominator. Descriptive only. Not the current rules — see backtest/legacy.py."""
from __future__ import annotations

import csv
from decimal import Decimal
from pathlib import Path
from statistics import median

from bots.xau_screenshot.backtest.history import MINUTE
from bots.xau_screenshot.backtest.run import Result
from bots.xau_screenshot.backtest.simulate import (
    DATA_GAP,
    EMA_EXIT,
    OPEN_AT_END,
    OUTCOMES,
    PESSIMISTIC,
    STOP_AFTER_T1,
    STOP_AFTER_T2,
    STOP_BEFORE_T1,
    Trade,
)
from bots.xau_screenshot.backtest.legacy import LEGACY_ID, LEGACY_LABEL, LEGACY_PIP

ASSUMPTIONS = (
    "Signals: the existing six-rule engine, evaluated per completed 15m candle on the 299 completed candles a live "
    "300-bar fetch holds, at close + 20 s.",
    "Rule 2 live price and entry price: the next 15m candle's open (history has no price from 20 s after the close).",
    "Trade rules: stop -100 pips; +5 books 30% and moves the stop to +5; +15 books 20% and moves the stop to entry; "
    "the remaining 50% exits on the EMA5 proxy or the active stop. No +10 booking. EMA5 exit inactive before +15.",
    "EMA5 exit proxy: 1-minute closes against the live EMA5 (EMA5 of the last completed 15m candle updated with the "
    "1m close). This is a 1-minute-sampled approximation, not a genuine tick-level live-price crossing.",
    "Event order inside a 1m bar is unknown: adverse first (stop before target), recorded as ambiguous. The +5 / +15 "
    "targets (0.05 / 0.15) are often smaller than one 1m bar's range, so many outcomes are decided inside the entry "
    "minute by this policy rather than by an observed price path.",
    "Moved stops: effective from the next 1m bar (baseline) or inside the booking bar (pessimistic sensitivity mode).",
    "Fills: exact levels, zero slippage, no spread. A stop already passed when it becomes active fills at that 1m "
    "bar's open.",
    "One simulated position at a time; signals generated while one is open are counted and skipped.",
    "No fees unless --fee-pct is given (applied to the entry and every exit fill). Perpetual funding is not modelled.",
    "MFE / MAE: 1m highs and lows from entry through the exit bar.",
    "Historical simulation only. It describes past data under these assumptions and does not indicate future results.",
)


CSV_COLUMNS = ("side", "signal_candle_open", "entry_at", "entry", "outcome", "resolved", "exit_at", "gross_pips",
               "net_pips", "reached_plus5", "reached_plus15", "mfe_pips", "mae_pips", "stop_at_open", "ambiguities",
               "fills")


def _pct(k: int, n: int) -> str:
    return f"{k}/{n} ({k * 100 / n:.1f}%)" if n else f"{k}/0 (n/a)"


def _p(x: Decimal | float) -> str:
    return f"{Decimal(x).quantize(Decimal('0.1')):+}"


def _summary(values: list[Decimal]) -> str:
    if not values:
        return "n=0"
    return f"total {_p(sum(values))}, mean {_p(sum(values) / len(values))}, median {_p(median(values))} (n={len(values)})"


def _distribution(values: list[Decimal]) -> str:
    buckets = [("< 0", lambda v: v < 0), ("= 0", lambda v: v == 0), ("0 to < 5", lambda v: 0 < v < 5),
               ("5 to < 10", lambda v: 5 <= v < 10), (">= 10", lambda v: v >= 10)]
    return ", ".join(f"{name}: {_pct(sum(1 for v in values if test(v)), len(values))}" for name, test in buckets)


def side_lines(result: Result, side: str, fee_pct: Decimal | None = None, qty: Decimal | None = None,
               usdt_inr: Decimal | None = None) -> list[str]:
    trades = [t for t in result.trades if t.side == side]
    done = [t for t in trades if t.resolved]
    open_ = [t for t in trades if not t.resolved]
    n, signals = len(done), result.signals[side]
    lines = [f"{side}",
             f"  Engine {side} signals: {signals}",
             f"  Skipped (a position was already open): {_pct(result.skipped_open[side], signals)}",
             f"  Simulated: {_pct(len(trades), signals)}",
             f"  Completed: {_pct(n, len(trades))}   Unresolved: {_pct(len(open_), len(trades))} "
             f"(open at end {sum(t.outcome == OPEN_AT_END for t in open_)}, data gap "
             f"{sum(t.outcome == DATA_GAP for t in open_)})",
             f"  Of completed trades (denominator {n}):"]
    for outcome in (STOP_BEFORE_T1, STOP_AFTER_T1, STOP_AFTER_T2, EMA_EXIT):
        lines.append(f"    {outcome}: {_pct(sum(t.outcome == outcome for t in done), n)}")
    lines += [f"    reached +5: {_pct(sum(t.reached_t1 for t in done), n)}",
              f"    reached +15: {_pct(sum(t.reached_t2 for t in done), n)}",
              f"    stop filled at a 1m open (stop already passed when active): "
              f"{_pct(sum(t.stop_through_open for t in done), n)}",
              f"    stop and target touched in the same 1m bar (adverse-first applied): "
              f"{_pct(sum(any(' one 1m bar' in a for a in t.ambiguities) for t in done), n)}",
              f"    moved stop also traded in its booking 1m bar: "
              f"{_pct(sum(any('moved stop' in a for a in t.ambiguities) for t in done), n)}",
              f"    exited within the entry 1m bar: {_pct(sum(t.exit_at <= t.entry_at + MINUTE for t in done), n)}"]
    gross = [t.gross_pips for t in done]
    lines.append(f"  Gross pips: {_summary(gross)}")
    lines.append(f"  Gross pips distribution: {_distribution(gross)}")
    net = None
    if fee_pct is not None:
        net = [t.gross_pips - t.fee_pips(fee_pct) for t in done]
        lines.append(f"  Net pips (fee {fee_pct}% per fill): {_summary(net)}")
    if qty is not None:
        usdt = lambda v: v * LEGACY_PIP * qty  # noqa: E731
        money = f"  USDT at {qty} XAU per trade: gross {sum(map(usdt, gross)):+.2f}"
        if net is not None:
            money += f", net {sum(map(usdt, net)):+.2f}"
        if usdt_inr is not None:
            money += f"; INR at {usdt_inr}/USDT: gross {sum(map(usdt, gross)) * usdt_inr:+.2f}"
            if net is not None:
                money += f", net {sum(map(usdt, net)) * usdt_inr:+.2f}"
        lines.append(money)
    if done:
        lines.append(f"  MFE pips: mean {_p(sum(t.mfe_pips for t in done) / n)}, median {_p(median(t.mfe_pips for t in done))}"
                     f" · MAE pips: mean {_p(sum(t.mae_pips for t in done) / n)}, median "
                     f"{_p(median(t.mae_pips for t in done))}")
    for t in open_:
        lines.append(f"  Unresolved {t.signal_candle:%Y-%m-%d %H:%M} ({t.outcome}): realized {_p(t.realized_pips)} "
                     f"pips, marked {_p(t.gross_pips)} pips at the last available price")
    return lines


def report_text(result: Result, header: list[str], fee_pct=None, qty=None, usdt_inr=None) -> str:
    mode = "PESSIMISTIC sensitivity (moved stop inside the booking bar)" if result.mode == PESSIMISTIC else \
        "BASELINE (moved stop from the next 1m bar)"
    lines = ["XAU-USDT 15m historical backtest — simulation only", f"Rule set: {LEGACY_ID} — {LEGACY_LABEL}",
             f"Mode: {mode}", *header,
             f"Candles evaluated by the engine: {result.evaluated} "
             f"({result.first_candle:%Y-%m-%d %H:%M} -> {result.last_candle:%Y-%m-%d %H:%M}); "
             f"not evaluable (data): {result.not_evaluable}; WAIT: {result.waits}" if result.evaluated else
             "No candle could be evaluated.", ""]
    for side in ("BUY", "SELL"):
        lines += side_lines(result, side, fee_pct, qty, usdt_inr) + [""]
    lines += ["Assumptions and limitations:", *[f"- {a}" for a in ASSUMPTIONS]]
    return "\n".join(lines) + "\n"


def write_trades_csv(trades: list[Trade], path: Path, fee_pct: Decimal | None = None) -> Path:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(CSV_COLUMNS)
        for t in trades:
            net = "" if fee_pct is None else f"{t.gross_pips - t.fee_pips(fee_pct):.2f}"
            fills = "; ".join(f"{x.kind} {x.share} @ {x.price} ({x.pips:+.1f}p) {x.at:%m-%d %H:%M}" for x in t.fills)
            w.writerow([t.side, f"{t.signal_candle:%Y-%m-%d %H:%M}", f"{t.entry_at:%Y-%m-%d %H:%M}", t.entry,
                        t.outcome, t.resolved, f"{t.exit_at:%Y-%m-%d %H:%M}", f"{t.gross_pips:.2f}", net,
                        t.reached_t1, t.reached_t2, f"{t.mfe_pips:.1f}", f"{t.mae_pips:.1f}", t.stop_through_open,
                        " | ".join(t.ambiguities), fills])
    return path


__all__ = ["ASSUMPTIONS", "CSV_COLUMNS", "OUTCOMES", "report_text", "side_lines", "write_trades_csv"]
