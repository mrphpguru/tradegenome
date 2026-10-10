"""Phase 7 — Personal Learning Profile (approved 2026-10-10). Built only from `attempts.jsonl` (read-only).

Deterministic counts of what was logged: every percentage carries its numerator and denominator; groups below a
minimum size say so instead of showing a percentage; nothing is inferred about the trader beyond the records.
Minimum before any breakdown: 20 graded attempts (below it: "Not enough data yet").
"""
from __future__ import annotations

import json
from collections import Counter
from dataclasses import dataclass, field
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.coach.context import RULE_NAMES
from bots.xau_screenshot.config import REPO_ROOT

LOG = REPO_ROOT / "storage" / "bot-coach" / "attempts.jsonl"  # read only
MIN_ATTEMPTS = 20
MIN_GROUP = 5
HALF = 10  # earlier vs recent: the first and last HALF graded attempts (needs 2 x HALF)
CONTEST_CATEGORIES = ("Control", "EMA", "Structure", "Phase", "Decision")
DECISION_LABELS = {"enter": "Enter", "skip_location": "Skip — location", "skip_other": "Skip — other"}


@dataclass(frozen=True)
class Ratio:
    k: int
    n: int

    @property
    def enough(self) -> bool:
        return self.n >= MIN_GROUP

    def text(self) -> str:
        if not self.enough:
            return f"{self.k}/{self.n} — not enough data yet (n={self.n}, need {MIN_GROUP})"
        return f"{self.k * 100 / self.n:.0f}% ({self.k}/{self.n})"


@dataclass
class Profile:
    records: int = 0
    malformed: int = 0
    graded: list[dict] = field(default_factory=list)  # chronological
    ungraded_only: int = 0
    without_context: int = 0
    overall: Ratio = Ratio(0, 0)
    by_question: list[tuple[str, Ratio]] = field(default_factory=list)
    by_rule: list[tuple[int, Ratio]] = field(default_factory=list)
    by_state: list[tuple[str, Ratio]] = field(default_factory=list)
    wrong: list[tuple[str, int]] = field(default_factory=list)
    earlier: Ratio | None = None
    recent: Ratio | None = None
    contest: list[tuple[str, Ratio]] = field(default_factory=list)
    decisions: Counter = field(default_factory=Counter)
    with_reasoning: int = 0
    bias: Counter = field(default_factory=Counter)
    first: str | None = None
    last: str | None = None

    @property
    def enough(self) -> bool:
        return len(self.graded) >= MIN_ATTEMPTS

    @property
    def highest(self) -> tuple[int, Ratio] | None:
        groups = [g for g in self.by_rule if g[1].enough]
        return max(groups, key=lambda g: (g[1].k / g[1].n, g[1].n)) if len(groups) >= 2 else None

    @property
    def lowest(self) -> tuple[int, Ratio] | None:
        groups = [g for g in self.by_rule if g[1].enough]
        return min(groups, key=lambda g: (g[1].k / g[1].n, -g[1].n)) if len(groups) >= 2 else None


def _ratio(rows: list[dict]) -> Ratio:
    return Ratio(sum(1 for r in rows if r.get("score") == 100), len(rows))


def _question_kind(prompt: str | None) -> str:
    p = (prompt or "").lower()
    if "blocking" in p:
        return "WAIT candles — which rule is blocking a signal"
    if "invalidate" in p:
        return "BUY/SELL candles — which rule would invalidate the signal first"
    return "other questions"


def read_records(path: Path = LOG) -> tuple[list[dict], int]:
    rows, malformed = [], 0
    if not path.exists():
        return rows, malformed
    for line in path.read_text(encoding="utf-8").splitlines():
        if not line.strip():
            continue
        try:
            row = json.loads(line)
        except json.JSONDecodeError:
            malformed += 1
            continue
        if isinstance(row, dict):
            rows.append(row)
        else:
            malformed += 1
    return rows, malformed


def build_profile(path: Path = LOG) -> Profile:
    rows, malformed = read_records(path)
    rows.sort(key=lambda r: str(r.get("timestamp", "")))
    p = Profile(records=len(rows), malformed=malformed)
    live = [r for r in rows if str(r.get("scenario", "")).startswith("live@")]
    contest = [r for r in rows if not str(r.get("scenario", "")).startswith("live@")]
    p.graded = [r for r in live if r.get("score") in (0, 100)]
    p.ungraded_only = sum(1 for r in live if r.get("score") is None)
    p.without_context = sum(1 for r in p.graded if not (r.get("context") or {}).get("accepted_rules"))
    if rows:
        p.first, p.last = str(rows[0].get("timestamp", ""))[:16], str(rows[-1].get("timestamp", ""))[:16]
    p.overall = _ratio(p.graded)

    kinds: dict[str, list[dict]] = {}
    for r in p.graded:
        kinds.setdefault(_question_kind(r.get("question")), []).append(r)
    p.by_question = [(k, _ratio(v)) for k, v in sorted(kinds.items())]

    with_ctx = [r for r in p.graded if (r.get("context") or {}).get("accepted_rules")]
    for n in range(1, 7):
        group = [r for r in with_ctx if n in r["context"]["accepted_rules"]]
        if group:
            p.by_rule.append((n, _ratio(group)))
    states: dict[str, list[dict]] = {}
    for r in with_ctx:
        state = r["context"].get("market_state")
        if state:
            states.setdefault(state, []).append(r)
    p.by_state = [(s, _ratio(v)) for s, v in sorted(states.items())]

    wrong = Counter()
    for r in with_ctx:
        if r.get("score") == 0:
            said = (r.get("answers") or {}).get("rule")
            accepted = "/".join(f"Rule {n}" for n in r["context"]["accepted_rules"])
            wrong[f"answered {'Rule ' + str(said) if said is not None else 'no rule'} when the answer was {accepted}"] += 1
    p.wrong = wrong.most_common(3)

    if len(p.graded) >= 2 * HALF:
        p.earlier, p.recent = _ratio(p.graded[:HALF]), _ratio(p.graded[-HALF:])

    for label in CONTEST_CATEGORIES:
        answered = [r for r in contest if isinstance(r.get("mistakes"), list) and r.get("score") is not None]
        if answered:
            p.contest.append((label, Ratio(sum(1 for r in answered if label not in r["mistakes"]), len(answered))))

    for r in live:
        if r.get("user_decision") in DECISION_LABELS:
            p.decisions[r["user_decision"]] += 1
        if (r.get("answers") or {}).get("text") or r.get("decision_reasoning"):
            p.with_reasoning += 1
        for phrase in list(r.get("bias") or []) + list(r.get("decision_bias") or []):
            p.bias[phrase] += 1
    return p


def profile_lines(p: Profile) -> list[str]:
    """The profile as plain text (console and desktop share it)."""
    lines = [f"Learning log: {p.records} records ({p.first or '—'} → {p.last or '—'}); "
             f"{len(p.graded)} graded rule answers, {p.ungraded_only} ungraded decisions only"
             + (f", {p.malformed} unreadable lines skipped" if p.malformed else "")]
    if not p.enough:
        lines += ["", f"Not enough data yet (n={len(p.graded)} graded attempts, need {MIN_ATTEMPTS}).",
                  "The profile appears once enough answers are logged; nothing is estimated before that."]
        return lines
    lines += ["", f"Overall rule-question accuracy: {p.overall.text()}"]
    for kind, ratio in p.by_question:
        lines.append(f"  {kind}: {ratio.text()}")
    if p.by_rule:
        lines += ["", f"By the correct rule (accuracy when that rule was an accepted answer; {p.without_context} older "
                      "records have no rule breakdown):"]
        for n, ratio in p.by_rule:
            lines.append(f"  Rule {n} ({RULE_NAMES[n]}): {ratio.text()}")
        if p.highest and p.lowest and p.highest[0] != p.lowest[0]:
            lines.append(f"  Highest accuracy: Rule {p.highest[0]} ({RULE_NAMES[p.highest[0]]}) {p.highest[1].text()}")
            lines.append(f"  Lowest accuracy: Rule {p.lowest[0]} ({RULE_NAMES[p.lowest[0]]}) {p.lowest[1].text()}")
    if p.by_state:
        lines += ["", "By Market State at the candle:"]
        lines += [f"  {state}: {ratio.text()}" for state, ratio in p.by_state]
    if p.wrong:
        lines += ["", "Most frequent wrong answers:"]
        lines += [f"  {text} — {count}×" for text, count in p.wrong]
    if p.earlier and p.recent:
        lines += ["", f"Earlier vs recent: first {HALF} graded answers {p.earlier.text()} · last {HALF} {p.recent.text()}"]
    if p.contest:
        lines += ["", "Contest scenarios (by category):"]
        lines += [f"  {label}: {ratio.text()}" for label, ratio in p.contest]
    total = sum(p.decisions.values())
    lines += ["", f"Ungraded decisions on BUY/SELL candles: {total}"
              + (" — " + " · ".join(f"{DECISION_LABELS[k]} {v}" for k, v in sorted(p.decisions.items())) if total else "")]
    lines.append(f"Answers with written reasoning: {p.with_reasoning}")
    if p.bias:
        lines.append("Prediction-style phrases found in reasoning: "
                     + ", ".join(f'"{k}" {v}×' for k, v in p.bias.most_common()))
    lines += ["", "Every figure is a count of logged answers. It describes past answers only."]
    return lines
