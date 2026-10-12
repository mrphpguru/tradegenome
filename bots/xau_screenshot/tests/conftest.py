"""Put the repo root (for `bots.xau_screenshot`) and this directory (for shared test helpers) on sys.path.

Every test runs against a temporary rulebook store (nothing active = the built-in v1.0), never the real
storage/bot-rules, so results never depend on what is activated on this machine."""
import gc
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))
sys.path.insert(0, str(Path(__file__).resolve().parent))


@pytest.fixture(autouse=True)
def isolated_rulebook(tmp_path_factory, monkeypatch):
    from bots.xau_screenshot.rulebook import store

    root = tmp_path_factory.mktemp("bot-rules")
    monkeypatch.setattr(store, "RULES_DIR", root)
    return root


@pytest.fixture
def signal_rules(isolated_rulebook):
    """The recorded CoinDCX fixtures were BUY/SELL only under the retired 1.00 room (1 pip = 0.01): under rulebook
    v1.0's 10.00 they are WAIT. Coaching-feature tests that need a BUY/SELL from them run under this explicitly
    activated test rule set (v1.0 with a 1.00 room); the canonical room is tested in test_xau_room / test_xau_market."""
    from decimal import Decimal

    from rule_helpers import activate

    return activate("test rule set — recorded fixtures' room", min_room=Decimal("1.00"))


# Tk objects must be freed on the Tk (main) thread. Python's cyclic garbage collector runs on whichever thread happens
# to trigger it — in tests that can be a worker (the Ladder Backtest, simulator, history or marker loader), which then
# frees a closed test window's Tcl variables off the main thread while nothing runs the Tk main loop ("main thread is
# not in main loop"; tests/test_xau_threads.py reproduces it). In the app the Tk main loop is running, so tkinter hands
# such calls to the main thread. In tests that create Tk windows: no automatic collection while the test and its
# teardown run; collect on the main thread after the test body (its interpreter still alive) and after the teardown.
_TK_MODULES: dict[str, bool] = {}


def _uses_tk(item) -> bool:
    path = str(getattr(item, "fspath", ""))
    if path not in _TK_MODULES:
        try:
            _TK_MODULES[path] = "tk.Tk(" in Path(path).read_text(encoding="utf-8")
        except OSError:
            _TK_MODULES[path] = False
    return _TK_MODULES[path]


@pytest.hookimpl(hookwrapper=True)
def pytest_runtest_setup(item):
    if _uses_tk(item):
        gc.collect(1)  # earlier young garbage, on the main thread
        gc.disable()
    yield


@pytest.hookimpl(hookwrapper=True)
def pytest_runtest_call(item):
    yield
    if _uses_tk(item):
        gc.collect(0)  # the test's garbage (young: nothing was promoted while collection was off), Tk still alive


@pytest.hookimpl(hookwrapper=True)
def pytest_runtest_teardown(item, nextitem):
    yield
    if _uses_tk(item):
        gc.collect(1)  # what the teardown released (and anything the previous pass promoted)
        gc.enable()


# Every test root is destroyed only after Tk has processed its pending events: destroying a root while a just-created
# borderless, topmost toast window is unprocessed crashes Tk on Windows (reproduced single-threaded: an access violation
# in Tk.destroy). The app does the same on close (`coach.desktop.destroy_root`).
@pytest.fixture(autouse=True, scope="session")
def _destroy_after_processing():
    import tkinter

    original = tkinter.Tk.destroy

    def destroy(self):
        try:
            self.update()
        except tkinter.TclError:
            pass
        original(self)

    tkinter.Tk.destroy = destroy
    yield
    tkinter.Tk.destroy = original
