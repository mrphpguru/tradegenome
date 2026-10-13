"""Stage 3 — one canonical rulebook across the project.

Guards: no strategy value, pip conversion or replay window is hardcoded outside the rulebook (and the labelled legacy
Phase 1 modules); every production call into a rule-dependent function passes the rule set explicitly, so a whole run
uses one version. Acceptance: the live coach, the Ladder Backtest and the simulator follow the active version, pin it
per run, and never change a past result when another version is activated."""
from __future__ import annotations

import ast
from datetime import datetime
from decimal import Decimal as D
from pathlib import Path

from bots.xau_screenshot.coach.auto import AutoOptions, active_version
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.questions import load_scenarios
from bots.xau_screenshot.config import CHART_TZ, PACKAGE_DIR
from bots.xau_screenshot.rulebook import BUILTIN_ID, V1, RulebookStore, current

# The retired Phase 1 pip strategy (v0): kept only to reproduce and read its stored, labelled legacy reports.
LEGACY = {"backtest/legacy.py", "backtest/simulate.py", "backtest/run.py", "backtest/report.py",
          "backtest/report_summary.py", "backtest/report_files.py", "backtest/trade_explorer.py",
          "coach/backtest_view.py", "coach/trade_explorer_view.py"}
STRATEGY_LITERALS = {"0.3", "0.30", "3", "3.00", "5", "5.00", "-5", "-5.00", "6", "6.00", "10", "10.00", "15",
                     "15.00", "100", "102", "0.20", "20", "14"}
# Not strategy values: Early Watch's display-only proximity to a higher-timeframe swing (never a trade parameter).
NOT_STRATEGY = {("coach/early_watch.py", "5.00")}
PIP_NAMES = {"DEFAULT_PIP_SIZE", "DEFAULT_MIN_ROOM_PIPS", "pip_size", "min_room_pips", "PIP", "LEGACY_PIP"}


def production_modules(skip_legacy: bool = True):
    for path in sorted(PACKAGE_DIR.rglob("*.py")):
        rel = path.relative_to(PACKAGE_DIR).as_posix()
        if rel.startswith(("tests/", "rulebook/")) or (skip_legacy and rel in LEGACY):
            continue
        yield rel, ast.parse(path.read_text(encoding="utf-8"))


def _name(func) -> str:
    return func.id if isinstance(func, ast.Name) else func.attr if isinstance(func, ast.Attribute) else ""


def test_no_strategy_value_or_pip_conversion_outside_the_rulebook():
    found = []
    for rel, tree in production_modules():
        for node in ast.walk(tree):
            if isinstance(node, ast.Call) and _name(node.func) == "Decimal" and node.args:
                arg = node.args[0]
                value = arg.value if isinstance(arg, ast.Constant) else None
                if isinstance(arg, ast.UnaryOp) and isinstance(arg.op, ast.USub) and isinstance(arg.operand, ast.Constant):
                    value = f"-{arg.operand.value}"
                if value is not None and str(value) in STRATEGY_LITERALS and (rel, str(value)) not in NOT_STRATEGY:
                    found.append(f"{rel}:{node.lineno} Decimal({value!r})")
            if isinstance(node, ast.Call) and _name(node.func) == "timedelta" and any(
                    k.arg == "days" and isinstance(k.value, ast.Constant) and k.value.value == 14 for k in node.keywords):
                found.append(f"{rel}:{node.lineno} a hardcoded 14-day replay window")
            if isinstance(node, (ast.Name, ast.Attribute)) and _name(node) in PIP_NAMES:
                found.append(f"{rel}:{node.lineno} {_name(node)}")
            if isinstance(node, ast.alias) and node.name in PIP_NAMES:
                found.append(f"{rel}:{node.lineno} import {node.name}")
    assert found == []


def test_legacy_pip_values_are_used_only_by_the_legacy_modules():
    users = sorted({rel for rel, tree in production_modules(skip_legacy=False)
                    for node in ast.walk(tree) if isinstance(node, ast.ImportFrom)
                    and node.module == "bots.xau_screenshot.backtest.legacy"})
    assert set(users) <= LEGACY | {"backtest/cli.py", "coach/backtest_view.py"}, users


# every call into a rule-dependent function: (name, positional index or keyword that carries the rule set)
RULE_ARGS = {"build_context": (2, "rules"), "run_signal": (None, "rules"), "plan_stop": (None, "rules"),
             "replay": (None, "min_room"), "evaluate": (1, "min_room"), "build_diagnostics": (2, "min_room"),
             "evaluate_window": (2, "min_room"), "reconstruct": (2, "version"), "inspect": (4, "version"),
             "past_signals": (3, "version"), "inspect_at": (1, "version"), "build_timeline": (None, "version"),
             "prepare_cache": (None, "version"), "run_simulation": (None, "version"), "assemble": (None, None)}


def test_every_production_call_passes_the_rule_set_explicitly():
    missing = []
    for rel, tree in production_modules(skip_legacy=False):
        for node in ast.walk(tree):
            if not isinstance(node, ast.Call):
                continue
            name = _name(node.func)
            if name not in RULE_ARGS or RULE_ARGS[name] == (None, None):
                continue
            if rel in LEGACY or (rel == "backtest/cli.py" and name == "replay"):
                # the legacy strategy pins its own retired room (LEGACY_MIN_ROOM); parity pins the active version
                if any(k.arg == "min_room" for k in node.keywords):
                    continue
            index, keyword = RULE_ARGS[name]
            if any(k.arg == keyword for k in node.keywords) or (index is not None and len(node.args) > index):
                continue
            missing.append(f"{rel}:{node.lineno} {name}(…) without {keyword}")
    assert missing == []


# --- acceptance ----------------------------------------------------------------------------------------------------------


def test_the_live_coach_reads_the_active_version_for_every_candle(tmp_path):
    opts = AutoOptions(rules_dir=tmp_path / "rules")
    assert active_version(opts).id == BUILTIN_ID
    store = RulebookStore(tmp_path / "rules")
    store.activate(store.save(V1.with_values(min_room=D("1.00")), "room 1.00", BUILTIN_ID).id)
    assert active_version(opts).id == "v1.1"
    messages = []
    (tmp_path / "rules" / "active.json").write_text("{broken", encoding="utf-8")
    assert active_version(opts, type("UI", (), {"message": staticmethod(messages.append)})()).id == BUILTIN_ID
    assert messages and "could not be used" in messages[0]


def test_one_candle_under_two_versions_differs_only_by_rule_5():
    s = load_scenarios()["candles_20261008_180217@20261008_1745"]
    canonical = build_context(s.series, s.now)  # nothing activated: the built-in v1.0
    assert canonical.rules.id == BUILTIN_ID and canonical.evaluation.signal.value == "WAIT"
    store = RulebookStore()
    small = store.save(V1.with_values(min_room=D("1.00")), "room 1.00", BUILTIN_ID)
    pinned = build_context(s.series, s.now, small)
    assert pinned.rules == small and pinned.evaluation.signal.value == "BUY"
    assert pinned.evaluation.room_points == canonical.evaluation.room_points  # same distance, different threshold
    store.activate(small.id)
    assert build_context(s.series, s.now).rules.id == "v1.1" and current().version == small


def test_a_simulator_replay_keeps_its_pinned_version_after_another_is_activated():
    from bots.xau_screenshot.backtest.ladder import CLOSE_ALL
    from bots.xau_screenshot.coach.simulator import SimulationData, from_data
    from bots.xau_screenshot.market_data.candles import Candle

    t0 = datetime(2026, 3, 2, 10, 0, tzinfo=CHART_TZ)
    candle = Candle(t0, D("4000"), D("4001"), D("3999"), D("4000"))
    data = SimulationData("BUY", candle, candle.closes_at, D("4000.00"), None, [], {}, {}, [candle], t0, t0, "test")
    run = from_data(data, current().version)
    assert run.version.id == BUILTIN_ID and run.plan().selected == D("3990.00")
    store = RulebookStore()
    store.activate(store.save(V1.with_values(initial_stop=D("12.00")), "wider", BUILTIN_ID).id)
    assert run.version.id == BUILTIN_ID and run.plan().selected == D("3990.00")  # pinned, never recomputed
    assert run.runs[CLOSE_ALL][0].stop_plan.selected == D("3990.00")
    assert from_data(data, current().version).plan().selected == D("3988.00")  # a new replay uses the new version


def test_production_code_never_touches_the_real_rulebook_store_in_tests(isolated_rulebook):
    from bots.xau_screenshot.rulebook import store

    assert store.RULES_DIR == isolated_rulebook and RulebookStore().root == isolated_rulebook
    assert Path(store.__file__).parents[2].joinpath("storage", "bot-rules") != isolated_rulebook
