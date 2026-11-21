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


# ---- purge (R6) ------------------------------------------------------------------------------------------------------
def test_windows_and_children_first():
    assert ss.KEEP_DAYS["option_chain_strikes"] == 30 and ss.KEEP_DAYS["instrument_bars"] == 60
    order = list(ss.KEEP_DAYS)
    for c in ss.CAPTURE_CHILDREN:
        assert order.index(c) < order.index("option_chain_captures")
    for identity in ("instruments", "provider_instrument_map", "underlyings", "products"):
        assert identity not in ss.KEEP_DAYS


def test_delete_script_is_chunked_and_uses_the_retention_login():
    s = ss.delete_script("instrument_bars", "ts_utc >= '2026-09-01' AND ts_utc < '2026-09-02'")
    assert "--defaults-group-suffix=_retention" in s and f"LIMIT {ss.DELETE_CHUNK}" in s and "ROW_COUNT()" in s


class FakeLocal:
    def __init__(self, days):
        self.days, self.updates = days, []

    def all(self, sql, args=()):
        return [(d, n) for (t, d, n) in self.days if t == args[0] and d < args[1]]

    def one(self, sql, args=()):
        self.updates.append((sql.split()[0], args))


def run_purge(monkeypatch, days, server_counts, apply=True):
    deleted = []
    monkeypatch.setattr(ss, "env", lambda: {})
    local = FakeLocal(days)
    monkeypatch.setattr(ss, "Local", lambda e: local)
    monkeypatch.setattr(ss, "remote_rows", lambda e, sql: [["1", "2"]] if "MIN(id)" in sql else [[str(server_counts(sql))]])
    monkeypatch.setattr(ss, "remote", lambda e, script, timeout=600: (deleted.append(script), "7\n")[1])
    monkeypatch.setattr(ss, "datetime", type("D", (), {"now": staticmethod(lambda tz=None: __import__("datetime").datetime(2026, 12, 31, tzinfo=tz))}))
    return ss.purge(apply), local, deleted


def test_purge_deletes_only_confirmed_old_days_and_never_a_changed_one(monkeypatch):
    days = [("instrument_bars", date(2026, 9, 1), 100), ("instrument_bars", date(2026, 9, 2), 100)]
    counts = lambda sql: 100 if "2026-09-01" in sql else 120  # 2 Sep changed on the server after its proof
    errors, local, deleted = run_purge(monkeypatch, days, counts)
    assert errors == 1 and len(deleted) == 1 and "2026-09-01" in deleted[0]
    assert ("UPDATE", ("instrument_bars", date(2026, 9, 2))) in local.updates  # marked stale, to verify again


def test_a_capture_day_waits_for_its_children(monkeypatch):
    days = [("option_chain_captures", date(2026, 9, 1), 50)]
    counts = lambda sql: 3 if "option_chain_strikes" in sql else 50  # its strikes are still on the server
    _, _, deleted = run_purge(monkeypatch, days, counts)
    assert deleted == []


def test_without_apply_nothing_is_deleted(monkeypatch):
    days = [("instrument_bars", date(2026, 9, 1), 100)]
    _, _, deleted = run_purge(monkeypatch, days, lambda sql: 100, apply=False)
    assert deleted == []


def test_a_long_check_never_holds_up_the_copy(monkeypatch, tmp_path):
    import fcntl
    monkeypatch.setattr(ss, "LOCK", tmp_path / "market_archive.lock")
    monkeypatch.setattr(ss, "VERIFY_LOCK", tmp_path / "market_archive_verify.lock")
    ran = []
    monkeypatch.setattr(ss, "sync", lambda tables, minutes: ran.append("sync") or [])
    monkeypatch.setattr(ss, "verify", lambda tables, days: ran.append("verify") or [])
    monkeypatch.setattr(ss, "health", lambda send=True: [])
    with open(ss.VERIFY_LOCK, "w") as held:  # a full-history check is running
        fcntl.flock(held, fcntl.LOCK_EX | fcntl.LOCK_NB)
        assert ss.main(["sync"]) == 0
        assert ss.main(["verify"]) == 0  # a second check steps aside
    assert ran == ["sync"]


def test_one_run_deletes_at_most_its_row_budget(monkeypatch):
    monkeypatch.setattr(ss, "PURGE_MAX_ROWS", 250)
    days = [("instrument_bars", date(2026, 9, d), 100) for d in (1, 2, 3, 4)]
    errors, _, deleted = run_purge(monkeypatch, days, lambda sql: 100)
    assert errors == 0 and len(deleted) == 2  # 1 and 2 Sep; 3 Sep would pass the budget
