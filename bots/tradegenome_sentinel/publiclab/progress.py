"""What a running test has really done so far, for the waiting screen (mockup 127, owner 26 Dec 2026): a small file the
page reads while the test runs, `strategy-test-runs/progress-<id>.json` =
{"phase": reading | trades | checking, "day_ms": last day looked at, "share": 0..1 of the random runs, "trades": [[entry_ms, net], ...]}.

Only facts: a trade is listed when it is priced, never estimated ahead. Written at most once a second, and a file that
cannot be written never disturbs the test. The child removes it when the run ends (the full result has the trades then)."""
from __future__ import annotations

import json
import time
from pathlib import Path

EVERY_S = 1.0


def path_of(run_id: int, folder: Path) -> Path:
    return folder / f"progress-{int(run_id)}.json"


class Progress:
    def __init__(self, run_id: int, folder: Path, clock=time.monotonic) -> None:
        self.path, self.clock, self.at = path_of(run_id, folder), clock, None
        self.now: dict = {"phase": "reading", "day_ms": None, "share": None, "trades": []}

    def day(self, ms: int) -> None:
        """A setup of that day is being priced."""
        self.now["day_ms"] = int(ms)
        self._write()

    def trade(self, ms: int, net: float) -> None:
        self.now["phase"] = "trades"
        self.now["trades"].append([int(ms), round(float(net), 2)])
        self._write()

    def trades(self, rows: list[tuple[int, float]]) -> None:
        """A chart rule's trades are found in one pass, so they arrive together."""
        self.now.update(phase="trades", trades=[[int(ms), round(float(net), 2)] for ms, net in rows])
        self._write(force=True)

    def share(self, part: float) -> None:
        """How much of the comparison with random runs is done."""
        self.now.update(phase="checking", share=round(part, 2))
        self._write()

    def put(self, force: bool = False, **now) -> None:
        """Another kind of job's own facts (publiclab/search.py)."""
        self.now.update(now)
        self._write(force)

    def start(self) -> None:
        self._write(force=True)

    def end(self) -> None:
        try:
            self.path.unlink(missing_ok=True)
        except OSError:
            pass

    def _write(self, force: bool = False) -> None:
        t = self.clock()
        if not force and self.at is not None and t - self.at < EVERY_S:
            return
        self.at = t
        try:
            self.path.parent.mkdir(parents=True, exist_ok=True)
            tmp = self.path.with_suffix(".tmp")
            tmp.write_text(json.dumps(self.now), encoding="utf-8")
            tmp.replace(self.path)
        except OSError:
            pass
