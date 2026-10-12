"""Deterministic contest grading against the engine's facts at decision time (never against later outcomes)."""
from __future__ import annotations

import json
import re
from dataclasses import dataclass, field
from datetime import datetime
from decimal import ROUND_DOWN, Decimal
from pathlib import Path

from bots.xau_screenshot.coach.context import EMA_LABEL, CoachContext, Phase
from bots.xau_screenshot.coach.questions import EvidenceChoice, RuleQuestion
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT

POINTS = {"control": 20, "ema": 20, "structure": 20, "phase": 10, "decision": 30}
LABELS = {"control": "Control", "ema": "EMA", "structure": "Structure", "phase": "Phase", "decision": "Decision"}
LOG_PATH = REPO_ROOT / "storage" / "bot-coach" / "attempts.jsonl"

BIAS_PHRASES = ("will", "going to", "i think", "looks bullish", "looks bearish", "already went up", "missed")
_BIAS_PATTERN = re.compile(r"\b(" + "|".join(re.escape(p) for p in BIAS_PHRASES) + r")\b", re.IGNORECASE)
BIAS_CHALLENGE = "Give me observable price evidence."


def detect_bias(text: str) -> list[str]:
    return sorted({m.group(1).lower() for m in _BIAS_PATTERN.finditer(text or "")})


@dataclass(frozen=True)
class Grade:
    score: int
    correct: list[str]
    missed: list[str]
    reasons: list[str]
    evidence_feedback: list[str] = field(default_factory=list)


def _explain(key: str, ctx: CoachContext) -> str:
    d, e = ctx.diagnostics, ctx.evaluation
    c, prev = d.latest, d.previous
    if key == "control":
        pos = "n/a" if d.close_position is None else f"{int(d.close_position * 100)}%"
        body = "bullish" if c.close > c.open else "bearish" if c.close < c.open else "no body"
        vs = "above" if c.close > prev.close else "below" if c.close < prev.close else "equal to"
        return (f"Control is {e.control.value}: the candle is {body}, closed at {pos} of its range, "
                f"and the close {c.close} is {vs} the previous close {prev.close}.")
    if key == "ema":
        return f"The completed close {c.close} vs completed EMA5 {d.snapshot.completed_ema.quantize(Decimal('0.01'), rounding=ROUND_DOWN)} is {e.close_vs_ema.value}."
    if key == "structure":
        hi = " -> ".join(str(s.price) for s in d.last_highs)
        lo = " -> ".join(str(s.price) for s in d.last_lows)
        return f"Structure is {e.structure.value}: highs {hi} ({d.high_comparison}), lows {lo} ({d.low_comparison})."
    if key == "phase":
        if ctx.phase is Phase.NONE:
            seen = ", ".join(f"{EMA_LABEL[k]} {v:%H:%M}" for k, v in ctx.sequence_times.items()) or "none"
            return f"No EMA cross / retest / continuation on this candle (current sequence: {seen})."
        return f"This candle is the {EMA_LABEL[ctx.phase.value]} ({ctx.phase.value})."
    if e.signal.value == "WAIT":
        return "The engine says WAIT because " + "; ".join(ctx.missing) + "."
    return f"The engine says {e.signal.value}: all six rules are satisfied."


def grade(ctx: CoachContext, key: dict[str, str], answers: dict[str, str],
          evidence: tuple[EvidenceChoice, ...] = (), picked: tuple[int, ...] = ()) -> Grade:
    correct, missed, reasons, score = [], [], [], 0
    for k, pts in POINTS.items():
        if answers.get(k) == key[k]:
            score += pts
            correct.append(LABELS[k])
        else:
            missed.append(LABELS[k])
            reasons.append(f"{LABELS[k]}: you said {answers.get(k)}. {_explain(k, ctx)}")

    feedback = []
    for i in picked:
        choice = evidence[i]
        if choice.true is None:
            feedback.append(f'"{choice.text}" is an interpretation. {BIAS_CHALLENGE}')
        elif choice.true:
            feedback.append(f'"{choice.text}": TRUE (fact).')
        else:
            feedback.append(f'"{choice.text}": FALSE for this candle.')
    return Grade(score, correct, missed, reasons, feedback)


def render_grade(g: Grade) -> str:
    lines = [f"Score: {g.score}/100", "", "Correct:", *[f"- {c}" for c in g.correct or ["none"]],
             "", "Missed:", *[f"- {m}" for m in g.missed or ["none"]]]
    if g.reasons:
        lines += ["", "Reason:", *g.reasons]
    if g.evidence_feedback:
        lines += ["", "Your evidence:", *g.evidence_feedback]
    return "\n".join(lines)


def grade_rule_answer(question: RuleQuestion, rule: int | None, free_text: str = "") -> Grade:
    """Same Grade shape as the contest: 100 for an accepted rule number, 0 otherwise; bias flags as feedback."""
    feedback = [f"{BIAS_CHALLENGE} (detected: {', '.join(found)})"] if (found := detect_bias(free_text)) else []
    if rule is not None and rule in question.accepted:
        return Grade(100, ["Rule question"], [], [question.explanation], feedback)
    said = "no rule number" if rule is None else f"Rule {rule}"
    return Grade(0, [], ["Rule question"], [f"You said {said}. {question.explanation}"], feedback)


def log_attempt(scenario_id: str, answers: dict, g: Grade | None, path: Path = LOG_PATH,
                now: datetime | None = None, extra: dict | None = None) -> Path:
    path.parent.mkdir(parents=True, exist_ok=True)
    record = {
        "timestamp": (now or datetime.now(CHART_TZ)).isoformat(),
        "scenario": scenario_id,
        "answers": answers,
        "score": None if g is None else g.score,  # None: only the ungraded Phase 6A decision was given
        "mistakes": [] if g is None else g.missed,
    } | (extra or {})
    with path.open("a", encoding="utf-8") as f:
        f.write(json.dumps(record) + "\n")
    return path
