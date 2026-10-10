"""Structured view of a finished report's text (`report.py` writes it in fixed formats).

Values are read from the report exactly as written — nothing is recomputed from trades. A figure the report does
not contain stays None, and the dashboard says so instead of filling it in.
"""
from __future__ import annotations

import re
from dataclasses import dataclass, field

from bots.xau_screenshot.backtest.simulate import EMA_EXIT, STOP_AFTER_T1, STOP_AFTER_T2, STOP_BEFORE_T1

REACHED_T1, REACHED_T2 = "reached +5", "reached +15"
OUTCOME_ROWS = (  # (label in the report, label on the dashboard)
    (REACHED_T1, "Reached +5 pips"),
    (REACHED_T2, "Reached +15 pips"),
    (STOP_BEFORE_T1, "Initial stop-loss before +5"),
    (STOP_AFTER_T1, "Stopped at +5 after booking"),
    (STOP_AFTER_T2, "Stopped at entry after +15 booking"),
    (EMA_EXIT, "EMA5 exit of remaining 50%"),
)

_RATIO = re.compile(r"^\s*(?P<label>[^:]+): (?P<k>\d+)/(?P<n>\d+) \((?P<pct>[\d.]+%|n/a)\)")
_PIPS = re.compile(r"total (?P<total>[+-][\d.]+), mean (?P<mean>[+-][\d.]+), median (?P<median>[+-][\d.]+) \(n=(?P<n>\d+)\)")
_DATA = re.compile(r"^Data: downloaded (?P<at>\S+); valid 15m bars (?P<valid>\d+) in (?P<spans>\d+) span")
_EVALUATED = re.compile(r"^Candles evaluated by the engine: (?P<n>\d+) \((?P<start>\S+ \S+) -> (?P<end>\S+ \S+)\); "
                        r"not evaluable \(data\): (?P<excluded>\d+); WAIT: (?P<waits>\d+)")
_PARITY = re.compile(r"1m->15m parity: (?P<checked>\d+) bars checked, (?P<mismatched>\d+) mismatched; "
                     r"(?P<incomplete>\d+) 15m bars without")
_GAPS = re.compile(r"^\s*(?P<res>15m|1m): .*?gaps (?P<gaps>\d+) \((?P<missing>\d+) bars missing\)")


@dataclass(frozen=True)
class Ratio:
    k: int
    n: int
    pct: str  # as printed, e.g. "57.8%" or "n/a"


@dataclass(frozen=True)
class Pips:
    total: str | None  # None only when the report states n=0 (no completed trades)
    mean: str | None
    median: str | None
    n: int


@dataclass
class SideSummary:
    side: str
    signals: int | None = None
    skipped: Ratio | None = None
    simulated: Ratio | None = None
    completed: Ratio | None = None
    unresolved: Ratio | None = None
    outcomes: dict[str, Ratio] = field(default_factory=dict)  # report label -> ratio of completed trades
    denominator: int | None = None
    gross: Pips | None = None
    net: Pips | None = None
    net_fee: str | None = None


@dataclass
class ModeSummary:
    mode_line: str | None = None
    downloaded_at: str | None = None
    valid_bars: int | None = None
    spans: int | None = None
    evaluated: int | None = None
    period_start: str | None = None
    period_end: str | None = None
    not_evaluable: int | None = None
    waits: int | None = None
    validation: list[str] | None = None  # None: the report predates saved validation details
    parity_checked: int | None = None
    mismatched: int | None = None
    incomplete: int | None = None
    gaps: dict[str, tuple[int, int]] = field(default_factory=dict)  # "15m"/"1m" -> (gaps, bars missing)
    sides: dict[str, SideSummary] = field(default_factory=dict)
    assumptions: list[str] = field(default_factory=list)

    @property
    def data_status(self) -> str:
        if self.validation is None:
            return "Validation details were not saved in this (older) report"
        excluded = (self.mismatched or 0) + (self.incomplete or 0) + (self.not_evaluable or 0) + \
            sum(g for g, _ in self.gaps.values())
        return "Historical data validated with exclusions" if excluded else "Historical data validated, no exclusions"


def _ratio(line: str) -> tuple[str, Ratio] | None:
    m = _RATIO.match(line)
    return None if m is None else (m["label"].strip(), Ratio(int(m["k"]), int(m["n"]), m["pct"]))


def _pips(text: str) -> Pips | None:
    if text.endswith(": n=0"):
        return Pips(None, None, None, 0)
    m = _PIPS.search(text)
    return None if m is None else Pips(m["total"], m["mean"], m["median"], int(m["n"]))


def _side(lines: list[str], side: str) -> SideSummary:
    s = SideSummary(side)
    for line in lines:
        body = line.strip()
        if body.startswith(f"Engine {side} signals: "):
            s.signals = int(body.rsplit(" ", 1)[1])
        elif body.startswith("Skipped ") and (r := _ratio(line)):
            s.skipped = r[1]
        elif body.startswith("Simulated: ") and (r := _ratio(line)):
            s.simulated = r[1]
        elif body.startswith("Completed: "):
            first, _, rest = body.partition("   Unresolved: ")
            s.completed = (r := _ratio(first)) and r[1]
            s.unresolved = (r := _ratio("Unresolved: " + rest)) and r[1]
        elif body.startswith("Of completed trades (denominator "):
            s.denominator = int(body.split("denominator ")[1].rstrip("):"))
        elif body.startswith("Gross pips: "):
            s.gross = _pips(body)
        elif body.startswith("Net pips (fee "):
            s.net = _pips(body)
            s.net_fee = body.split("(fee ", 1)[1].split("%", 1)[0] + "%"
        elif line.startswith("    ") and (r := _ratio(line)):
            s.outcomes[r[0]] = r[1]
    return s


def parse_report(text: str) -> ModeSummary:
    lines = text.splitlines()
    out = ModeSummary()
    for i, line in enumerate(lines):
        if line.startswith("Mode: "):
            out.mode_line = line[len("Mode: "):]
        elif m := _DATA.match(line):
            out.downloaded_at, out.valid_bars, out.spans = m["at"], int(m["valid"]), int(m["spans"])
        elif m := _EVALUATED.match(line):
            out.evaluated, out.period_start, out.period_end = int(m["n"]), m["start"], m["end"]
            out.not_evaluable, out.waits = int(m["excluded"]), int(m["waits"])
        elif line == "Data validation:":
            block = []
            for nxt in lines[i + 1:]:
                if not nxt.startswith("  "):
                    break
                block.append(nxt.strip())
                if p := _PARITY.search(nxt):
                    out.parity_checked, out.mismatched, out.incomplete = (int(p["checked"]), int(p["mismatched"]),
                                                                          int(p["incomplete"]))
                if g := _GAPS.match(nxt):
                    out.gaps[g["res"]] = (int(g["gaps"]), int(g["missing"]))
            out.validation = block
        elif line in ("BUY", "SELL"):
            block = []
            for nxt in lines[i + 1:]:
                if not nxt.startswith("  "):
                    break
                block.append(nxt)
            out.sides[line] = _side(block, line)
        elif line == "Assumptions and limitations:":
            out.assumptions = [x[2:] for x in lines[i + 1:] if x.startswith("- ")]
    return out
