"""The nightly slow-test report (ops/slow_report.py, owner 30 Dec 2026): the commit that broke a test is found in a real
small git history with real pytest runs, a known failure is told once, and the live charts' own check comes first."""
import subprocess
import sys
import time
from datetime import UTC, datetime, timedelta

import pytest

from bots.tradegenome_sentinel.ops import slow_report as sr

NOW = datetime(2026, 12, 31, 23, 15, tzinfo=UTC)
FINE = {"ok": ["gold", "nifty"], "bad": {}, "unread": []}
T = sr.TESTS + "test_a.py::"


def about(sha):
    return sha[:8], "Speed: check every third rebuild", False


def out_of(*ids):
    return "..F\n=== short test summary info ===\n" + "".join(f"FAILED {i} - AssertionError: x - y\n" for i in ids) + "1 failed\n"


@pytest.fixture
def repo(tmp_path):
    """Six commits: test_new appears in the 3rd, value.py breaks both tests in the 4th; the last two change nothing."""
    def git(*a):
        return subprocess.run(["git", "-C", str(tmp_path), "-c", "user.name=t", "-c", "user.email=t@t", *a], check=True,
                              capture_output=True, text=True).stdout.strip()
    git("init", "-q", "-b", "main")
    (tmp_path / "conftest.py").write_text("def pytest_addoption(parser):\n    parser.addoption('--slow', action='store_true')\n")
    shas = []
    for n in range(6):
        (tmp_path / "value.py").write_text(f"V = {2 if n >= 3 else 1}\nN = {n}\n")
        new = "\ndef test_new():\n    assert value.V == 1\n" if n >= 2 else ""
        (tmp_path / "test_a.py").write_text("import value\n\ndef test_old():\n    assert value.V == 1\n" + new)
        git("add", "-A")
        git("commit", "-qm", f"c{n}")
        shas.append(git("rev-parse", "HEAD"))
    return tmp_path, shas


def runner(tree, left=300):
    return sr.Runner(tree, sys.executable, time.monotonic() + left)


def test_the_commit_that_broke_it_is_found_also_for_a_test_younger_than_the_last_good_night(repo):
    tree, shas = repo
    got = sr.find_cause(runner(tree), shas[0], shas[5], ["test_a.py::test_old", "test_a.py::test_new"])
    assert got == {i: {"kind": "commit", "sha": shas[3]} for i in ("test_a.py::test_old", "test_a.py::test_new")}


def test_no_blame_on_code_when_the_last_good_commit_fails_today_too(repo):
    tree, shas = repo
    assert sr.find_cause(runner(tree), shas[4], shas[5], ["test_a.py::test_old"]) == {"test_a.py::test_old": {"kind": "not_code"}}
    assert sr.find_cause(runner(tree), shas[5], shas[5], ["test_a.py::test_old"]) == {"test_a.py::test_old": {"kind": "not_code"}}


def test_a_test_that_passes_on_the_second_try_and_a_search_out_of_time(repo):
    tree, shas = repo
    assert sr.find_cause(runner(tree), shas[0], shas[1], ["test_a.py::test_old"]) == {"test_a.py::test_old": {"kind": "flaky"}}
    assert sr.find_cause(runner(tree, -1), shas[0], shas[5], ["test_a.py::test_old"]) == {"test_a.py::test_old": {"kind": "unknown"}}


def test_a_failure_is_told_in_full_once_then_reminded_every_day_until_fixed():
    cause = lambda good, bad, ids: {i: {"kind": "commit", "sha": "4b1bf660aa"} for i in ids}  # noqa: E731
    st, text = sr.night({}, 1, out_of(T + "test_x"), "bad1", "good0", cause, FINE, about, NOW)
    assert text.startswith("🟢 Live charts are fine: all 2") and "1 new failure\n• test x\nBroken by 4b1bf660: Speed" in text
    assert "not live yet" in text and st["open"][T + "test_x"]["sha"] == "4b1bf660aa"
    st, text = sr.night(st, 1, out_of(T + "test_x"), "bad2", None, cause, FINE, about, NOW + timedelta(days=1))
    assert text.startswith("⏰ Still not fixed: 1 nightly test, day 2 (broken by 4b1bf660)\n• test x\n🟢") and "Speed" not in text
    st, text = sr.night(st, 1, out_of(T + "test_x"), "bad2", None, cause, FINE, about, NOW + timedelta(days=6))
    assert "day 7" in text
    st, text = sr.night(st, 1, out_of(T + "test_x", T + "test_y"), "bad3", None, cause, FINE, about, NOW)
    assert "• test y" in text and "• test x" not in text and "1 older failure still open" in text
    st, text = sr.night(st, 0, "81 passed\n", "good4", None, cause, FINE, about, NOW)
    assert "✅ Nightly tests: 2 fixed" in text and st["open"] == {} and st["last_sha"] == "good4"
    assert sr.night(st, 0, "81 passed\n", "good5", None, cause, FINE, about, NOW)[1] is None


def test_the_search_starts_at_the_last_night_or_the_last_good_line_of_the_log():
    asked = []
    cause = lambda good, bad, ids: asked.append((good, bad)) or {i: {"kind": "unknown"} for i in ids}  # noqa: E731
    log = "a rc=0 main@5b5b609e 4min\nb rc=0 main@d4272006 3min\nc rc=1 main@7fbd982a 3min\n"
    st, _ = sr.night({}, 1, out_of(T + "test_x"), "n1", sr.last_good_in_log(log), cause, FINE, about, NOW)
    sr.night(st, 1, out_of(T + "test_y"), "n2", None, cause, FINE, about, NOW)
    assert asked == [("d4272006", "n1"), ("n1", "n2")]


def test_a_flaky_test_is_told_on_the_third_night_only_and_a_good_night_resets_it():
    cause = lambda good, bad, ids: {i: {"kind": "flaky"} for i in ids}  # noqa: E731
    st, said = {}, []
    for _ in range(4):
        st, text = sr.night(st, 1, out_of(T + "test_x"), "s", None, cause, FINE, about, NOW)
        said.append(bool(text))
    assert said == [False, False, True, False] and st["open"] == {}
    assert sr.night(st, 0, "ok\n", "s", None, cause, FINE, about, NOW)[0]["flaky"] == {}


def test_a_run_cut_short_is_told_once_and_fixes_nothing():
    cause = lambda good, bad, ids: {}  # noqa: E731
    old = {"last_sha": "g", "open": {T + "test_x": {"kind": "unknown"}}}
    st, text = sr.night(old, 137, "...", "s", None, cause, FINE, about, NOW)
    assert "(the test run itself)" in text and "✅" not in text and st["last_sha"] == "g" and len(st["open"]) == 2
    assert sr.night(st, 137, "...", "s", None, cause, FINE, about, NOW)[1].startswith("⏰ Still not fixed: 2")


def test_the_live_charts_own_check_is_read_and_a_difference_leads_the_message():
    good = {"mtf": {"resumable": {"healthy": True}, "last_timing": {"zones01_reuse": {"check": {"at": "t", "ok": True}}}}}
    off = {"mtf": {"resumable": {"healthy": False, "disabled_reason": "mismatch regime:5M"}, "last_timing": {}}}
    zone = {"mtf": {"resumable": {"healthy": True}, "last_timing": {"zones01_reuse": {"check": {"at": "t", "ok": False}}}}}
    c = sr.charts([("gold", 1), ("silver", 2), ("crude", 3), ("nifty", 4), ("gas", 5)],
                  lambda p: {1: good, 2: off, 3: zone, 4: {}}[p])
    assert c == {"ok": ["gold"], "bad": {"silver": "mismatch regime:5M", "crude": "zones01_reuse"}, "unread": ["nifty", "gas"]}
    assert sr.chart_line(c).startswith("🔴 Check the live charts: silver")
    assert "could not read nifty, gas" in sr.chart_line({**c, "bad": {}})
    still = {"last_sha": "g", "open": {T + "test_x": {"kind": "unknown"}}}
    st, text = sr.night(still, 1, out_of(T + "test_x"), "s", None, None, c, about, NOW)
    assert text.startswith("🔴")
    assert "🔴 Check the live charts" in sr.night(st, 1, out_of(T + "test_x"), "s", None, None, c, about, NOW)[1]
