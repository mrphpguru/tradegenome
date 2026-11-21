"""archive/server_sync.py (docs/api-work/15): what crosses to the T40, how, and that nothing referenced is ever REPLACEd."""
from datetime import date

import pytest

from bots.tradegenome_sentinel.archive import server_sync as ss


def test_tables_parents_before_children_and_market_only():
    names = [t.name for t in ss.TABLES]
    for child, parent in (("option_chain_strikes", "option_chain_captures"), ("option_chain_daily_baselines", "option_chain_captures"),
                          ("option_chain_commentary_snapshots", "option_chain_captures"),
                          ("option_chain_pattern_occurrences", "option_chain_captures"),
                          ("structure_facts", "structure_derivation_runs"), ("option_structure_facts", "option_structure_derivation_runs"),
                          ("provider_instrument_map", "instruments")):
        assert names.index(parent) < names.index(child), (child, parent)
    product = {"users", "strategy_executions", "trade_legs", "journal_entries", "strategies", "workflow_events", "jobs"}
    assert not product & set(names)


def test_referenced_tables_are_never_replaced():
    for t in ss.TABLES:
        if t.name in ("option_chain_captures", "instruments", "structure_derivation_runs", "option_structure_derivation_runs"):
            assert t.parent and t.mode != "window"


def test_dump_script_quotes_and_modes():
    s = ss.dump_script("option_chain_strikes", "id > 5 AND id <= 9", "ignore")
    assert "--insert-ignore" in s and "--no-create-info" in s and "--complete-insert" in s and "--where='id > 5 AND id <= 9'" in s
    s = ss.dump_script("instrument_bars", "ts_utc >= '2026-11-20 00:00:00'", "replace")
    assert "--replace" in s and "--where='ts_utc >= '\\''2026-11-20 00:00:00'\\'''" in s
    assert "--where" not in ss.dump_script("instruments", None, "ignore")


def test_checksum_sql_covers_every_column_null_safe():
    sql = ss.checksum_sql("t", ["a", "b"], "x = 1")
    assert sql.startswith("SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS('|',COALESCE(`a`,") and "`b`" in sql and sql.endswith("WHERE x = 1")


def test_day_where_forms():
    d = date(2026, 11, 20)
    assert ss.day_where({}, ss.BY_NAME["instrument_bars"], d) == "ts_utc >= '2026-11-20' AND ts_utc < '2026-11-21'"
    assert ss.day_where({}, ss.BY_NAME["option_chain_daily_baselines"], d) == "trade_date = '2026-11-20'"


@pytest.mark.parametrize("name,how", [("option_chain_captures", "ignore"), ("option_chain_strikes", "replace")])
def test_a_different_day_is_recopied_without_replacing_a_parent(monkeypatch, name, how):
    calls = []
    class L:
        pass
    monkeypatch.setattr(ss, "remote_rows", lambda e, sql: [["10", "99"]] if sql.startswith("SELECT COUNT") else [["1", "2"]])
    monkeypatch.setattr(ss, "copy", lambda e, local, table, where, h: calls.append(h))
    sums_iter = iter([(9, "98"), (10, "99")])  # local before, local after the re-copy (server: 10 rows, 99)
    L.one = lambda self, sql, args=(): next(sums_iter) if sql.startswith("SELECT") else None
    assert ss.verify_day({}, L(), ss.BY_NAME[name], date(2026, 11, 20), ["a"]) == "recopied"
    assert calls == [how]
