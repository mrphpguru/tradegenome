"""Put the repo root on sys.path (for `bots.tradegenome_sentinel`). No coach fixtures: this package is independent."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

# The chart pages' scripts ask palette.js for their colours (docs/DESIGN_SYSTEM.md F27). Tests that run a script under
# node get it preloaded, with the dark theme's values from design/tokens.json.
import os  # noqa: E402

_ROOT = Path(__file__).resolve().parents[3]
os.environ["TG_TOKENS"] = str(_ROOT / "design" / "tokens.json")
os.environ["NODE_OPTIONS"] = (os.environ.get("NODE_OPTIONS", "") + f" --require={_ROOT / 'bots/tradegenome_sentinel/viewer/static/palette.js'}").strip()

# Slow accuracy proofs on the full real history (owner 2 Dec 2026): marked `slow`, skipped unless `--slow` is given.
# They run every night on the T40 (ops/linux/run_slow_tests.sh, sentinel-slowtests.timer) and on every engine change
# (doc 96 bar by bar: `pytest --slow -m slow bots/tradegenome_sentinel/tests`).
import pytest  # noqa: E402


def pytest_addoption(parser):
    parser.addoption("--slow", action="store_true", default=False,
                     help="also run the tests marked slow (full real-history accuracy proofs, ~30 min or more)")


def pytest_configure(config):
    config.addinivalue_line("markers", "slow: full real-history accuracy proof; runs nightly and with --slow")


def pytest_collection_modifyitems(config, items):
    if config.getoption("--slow"):
        return
    skip = pytest.mark.skip(reason="slow: run with --slow (nightly job ops/linux/run_slow_tests.sh)")
    for item in items:
        if "slow" in item.keywords:
            item.add_marker(skip)


@pytest.fixture(autouse=True)
def _exam_log_in_tmp(monkeypatch, tmp_path):
    """split-guard-1: tests never write the real exam audit log."""
    from bots.tradegenome_sentinel.strategies import exam_guard
    monkeypatch.setattr(exam_guard, "LOG", tmp_path.parent / f"{tmp_path.name}-exam-access.jsonl")


@pytest.fixture(autouse=True)
def _no_live_bias(monkeypatch):
    """Doc 106: a setup card reads the chart's live bias over HTTP. Tests never reach a running viewer: the read answers
    "not ready" (the card says "Bias: not known") unless a test supplies its own."""
    from bots.tradegenome_sentinel.status import bias as tg_bias
    monkeypatch.setattr(tg_bias, "fetch", lambda port, timeout=None: {"status": "error", "error": "test"})
    from bots.tradegenome_sentinel.alerts import __main__ as alerts_loop  # the card's liquidity read too (9 Dec)
    monkeypatch.setattr(alerts_loop, "setup_liquidity", lambda m, side, at_ms, brief: None)
