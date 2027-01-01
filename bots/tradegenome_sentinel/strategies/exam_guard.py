"""Exam-day isolation (split-guard-1, owner 1 Jan 2027: "Ensure the raw dataset is strictly isolated with no lookahead bias,
keeping training and unseen exam periods completely separate"). The exam window is bench.windows(): the SEALED_DAYS before the
cut. Analyses and reports see learning days only; only the scoring pipeline (the search's one-time exam, paper) may read exam
days, and every such read is written to the audit log. Laravel's ExamWindow writes the same log.

    window(now_ms)                          -> (from_ms, to_ms) of today's exam days
    learning_only(trades, who, allow=None)  -> the trades before the exam window; exam trades stripped, the ask logged
    learning_minutes(minutes, who)          -> the candles before the exam window (every R&D / analysis script reads through it)
    audit(who, action, from_ms, to_ms, **)  -> one JSON line in storage/bot-sentinel/logs/exam-access.jsonl

allow: "search" or "paper" (SCORERS), the only callers that may score exam days; anything else is refused and logged.
"""
from __future__ import annotations

import json
import time
from pathlib import Path

from bots.tradegenome_sentinel.strategies import bench, tracker

LOG = tracker.REPO / "storage" / "bot-sentinel" / "logs" / "exam-access.jsonl"
SCORERS = ("search", "paper")


def window(now_ms: int | None = None) -> tuple[int, int]:
    w = bench.windows(now_ms)
    return int(w["sealed_from"]), int(w["cut"])


def audit(who: str, action: str, from_ms: int, to_ms: int, log: Path | None = None, **more) -> dict:
    """One line of the audit log: who asked for exam days, what happened (scored | stripped | refused), which days."""
    day = lambda ms: time.strftime("%Y-%m-%d", time.gmtime(ms / 1000 + 19800))  # noqa: E731  IST days
    row = {"at": time.strftime("%Y-%m-%dT%H:%M:%S%z"), "side": "sentinel", "who": who, "action": action, "from": day(from_ms), "to": day(to_ms - 1), **more}
    p = log or LOG
    p.parent.mkdir(parents=True, exist_ok=True)
    with p.open("a", encoding="utf-8") as fh:
        fh.write(json.dumps(row, ensure_ascii=False) + "\n")
    return row


def learning_only(trades: list[dict], who: str, allow: str | None = None, now_ms: int | None = None, log: Path | None = None) -> list[dict]:
    """The trades an analysis may read: those that entered before today's exam window. A scorer (allow in SCORERS) gets them
    all, and the read is logged as scored; an analysis gets the learning trades, and the exam trades it held are logged as
    stripped. Any other allow is refused (ValueError) and logged."""
    lo, hi = window(now_ms)
    inside = [t for t in trades if lo <= int(t.get("entry_ms") or 0) < hi]
    if allow is not None and allow not in SCORERS:
        audit(who, "refused", lo, hi, log, allow=allow, trades=len(inside))
        raise ValueError(f"only {', '.join(SCORERS)} may read exam days, not {allow!r}")
    if allow in SCORERS:
        if inside:
            audit(who, "scored", lo, hi, log, allow=allow, trades=len(inside))
        return list(trades)
    if inside:
        audit(who, "stripped", lo, hi, log, trades=len(inside))
    return [t for t in trades if int(t.get("entry_ms") or 0) < lo]


def learning_minutes(minutes: dict, who: str, now_ms: int | None = None, log: Path | None = None) -> dict:
    """The candles an analysis or R&D script may read (split-rule-1, the owner's standing rule of 1 Jan 2027: "The
    Out-of-Sample data must remain completely unseen during rule development and parameter tuning"): those before today's
    exam window. Dropping any is logged as stripped. A one-time final evaluation goes through the search's exam (or paper)."""
    lo, hi = window(now_ms)
    kept = {t: v for t, v in minutes.items() if t < lo}
    if len(kept) < len(minutes):
        audit(who, "stripped", lo, hi, log, minutes=len(minutes) - len(kept))
    return kept
