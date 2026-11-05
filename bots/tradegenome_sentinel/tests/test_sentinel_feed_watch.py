"""Feed watch in ops/start_sentinel.ps1: a viewer warming up stays quiet, a real problem still alerts."""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

OPS = Path(__file__).resolve().parents[1] / "ops" / "start_sentinel.ps1"
pytestmark = pytest.mark.skipif(shutil.which("powershell") is None, reason="needs Windows PowerShell")


def _holds(steps: list[tuple[float, bool, str | None]], stale: bool = False) -> list[bool]:
    """Runs the script's own function: each step is (minutes since start, not fresh, last error)."""
    fn = re.search(r"^function Hold-Quiet.*?^}", OPS.read_text(encoding="utf-8"), re.S | re.M).group(0)
    lines = ["$quietGraceMinutes = 2", fn, f"$f = @{{ Stale = ${str(stale).lower()} }}", "$t0 = Get-Date", "$out = @()"]
    for at, not_fresh, error in steps:
        err = "$null" if error is None else f"'{error}'"
        lines.append(f"$out += [bool](Hold-Quiet $f ${str(not_fresh).lower()} {err} $t0.AddMinutes({at}))")
    lines.append("ConvertTo-Json -Compress @($out)")
    out = subprocess.run(["powershell", "-NoProfile", "-NonInteractive", "-Command", "\n".join(lines)],
                         capture_output=True, text=True, timeout=60, check=True)
    return json.loads(out.stdout)


def test_the_warm_up_on_3_nov_sends_nothing():
    assert _holds([(0, True, None), (0.5, True, None), (0.63, False, None)]) == [True, True, False]


def test_not_fresh_with_no_error_alerts_once_it_lasts():
    assert _holds([(0, True, None), (1.5, True, None), (2, True, None)]) == [True, True, False]


def test_a_real_error_alerts_at_once():
    assert _holds([(0, True, "HTTP 503 Service Unavailable")]) == [False]


def test_a_new_quiet_spell_gets_its_own_grace():
    assert _holds([(0, True, None), (1, False, None), (5, True, None), (6, True, None)]) == [True, False, True, True]


def test_a_market_already_stale_is_not_held_back():
    assert _holds([(0, True, None)], stale=True) == [False]


def test_the_alert_decision_uses_the_hold():
    assert "$stale = $f.Session -and $why -and -not $hold" in OPS.read_text(encoding="utf-8")
