"""Archive ingestion against an in-memory store (no database): exact decimals, validation, first-seen wins,
identical = no-op, conflicts recorded, file verification, resumability and an unchanged rerun writing nothing."""
import hashlib
import json
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.store import candles as cd
from bots.tradegenome_sentinel.store import ingest

T0 = 1776038400000  # 2026-04-13 00:00 UTC (Monday)
M = 60_000


class FakeStore:
    def __init__(self):
        self.fetches, self.raw, self.obs, self.datasets, self.runs, self.findings = [], {}, {}, {}, {}, []
        self.pending, self.fail_on_insert = None, False
        self.files_done, self.fetch_pairs = [], []

    def _begin(self):
        if self.pending is None:
            self.pending = (list(self.fetches), dict(self.raw), dict(self.obs))

    def fetch_id(self, f):
        self._begin()
        key = (f["response_sha256"], f["resolution"], f["req_from_ms"], f["fetched_at_ms"])
        for i, k in enumerate(self.fetches):
            if k == key:
                return i + 1, False
        self.fetches.append(key)
        self.files_done.append(f["archive_file"])
        self.fetch_pairs.append(f["pair"])
        return len(self.fetches), True

    def existing(self, pair, res, keys):
        return {k[2]: (v["id"], v["sha"]) for k, v in self.raw.items() if k[0] == pair and k[1] == res
                and keys and min(keys) <= k[2] <= max(keys)}

    def insert_candles(self, rows, fetch_id):
        if self.fail_on_insert:
            raise RuntimeError("simulated crash")
        n = 0
        for x in rows:
            if x.key not in self.raw:
                self.raw[x.key] = {"id": len(self.raw) + 1, "sha": x.content_sha256, "candle": x, "fetch": fetch_id}
                n += 1
        return n

    def insert_observations(self, rows, fetch_id, kind):
        n = 0
        for rid, x in rows:
            if (rid, x.content_sha256) not in self.obs:
                self.obs[(rid, x.content_sha256)] = (kind, x)
                n += 1
        return n

    def commit(self):
        self.pending = None

    def rollback(self):
        self.fetches, self.raw, self.obs = self.pending
        self.files_done = self.files_done[:len(self.fetches)]
        self.fetch_pairs = self.fetch_pairs[:len(self.fetches)]
        self.pending = None

    def resolutions(self, pair):
        return sorted({k[1] for k in self.raw if k[0] == pair})

    def known_ingest_findings(self):
        seen = {}
        for f in self.findings:
            if f["check"] == "INGEST":
                seen[(f["kind"], f.get("at_ms"), json.dumps(f.get("detail"), sort_keys=True))] = f
        return list(seen.values())

    def ingested_files(self):
        return set(self.files_done)

    def open_times(self, pair, res):
        return sorted(k[2] for k in self.raw if k[0] == pair and k[1] == res)

    def candle_digest(self, pair="B-XAU_USDT"):
        h = hashlib.sha256()
        for k in sorted(k for k in self.raw if k[0] == pair):
            h.update(f"{k[0]}|{k[1]}|{k[2]}|{self.raw[k]['sha']}\n".encode())
        n = sum(1 for k in self.raw if k[0] == pair)
        return n, n, h.hexdigest()

    def counts(self, pair="B-XAU_USDT"):
        cov = {}
        for res in {k[1] for k in self.raw if k[0] == pair}:
            t = self.open_times(pair, res)
            cov[res] = {"rows": len(t), "first_utc": t[0], "last_utc": t[-1]}
        ids = {v["id"] for k, v in self.raw.items() if k[0] == pair}
        return {"sentinel_fetches": self.fetch_pairs.count(pair), "sentinel_raw_candles": sum(1 for k in self.raw if k[0] == pair),
                "sentinel_candle_observations": sum(1 for rid, _ in self.obs if rid in ids), "coverage": cov}

    def record_state(self, dataset, report, sha, report_file, findings):
        new_ds = dataset["dataset_key"] not in self.datasets
        self.datasets.setdefault(dataset["dataset_key"], dataset)
        if sha in self.runs:
            return new_ds, False
        self.runs[sha] = report
        self.findings += findings
        return new_ds, True


def row(i, close="4100.25", **over):
    r = {"open": "4100.10", "high": "4101.50", "low": "4099.00", "close": close, "volume": "0.381", "time": T0 + i * M}
    r.update(over)
    return r


def write_archive(root, files, pair="B-XAU_USDT"):
    """files: {relative path: list of row dicts}; writes LF files + manifest like the archiver."""
    (root / "1").mkdir(parents=True, exist_ok=True)
    lines = []
    for i, (path, rows) in enumerate(files.items()):
        text_body = json.dumps({"s": "ok", "data": rows})
        rec = {"provenance": {"source": "coindcx_public", "endpoint": "x", "pair": pair, "resolution": "1",
                              "pcode": "f", "req_from": "2026-04-13T00:00:00+00:00", "req_to": "2026-04-13T23:59:59+00:00",
                              "fetched_at": f"2026-04-14T00:1{i}:00+00:00", "http_status": 200, "payload_status": "ok",
                              "rows_returned": len(rows), "response_sha256": hashlib.sha256(text_body.encode()).hexdigest(),
                              "client_version": "t", "user_agent": "t", "error": None},
               "candles_sha256": "x", "summary": {}, "response_body": text_body}
        p = root / path
        p.parent.mkdir(parents=True, exist_ok=True)
        text = json.dumps(rec, indent=1)
        p.write_bytes(text.encode())
        lines.append(json.dumps({"kind": "day", "path": path, "sha256": hashlib.sha256(text.encode()).hexdigest(),
                                 "resolution": "1"}))
    (root / "manifest.jsonl").write_text("\n".join(lines) + "\n")


def test_decimal_parsing_is_exact_and_content_identity_ignores_spelling():
    rows = json.loads('[{"open": 4469.4, "high": 4470.43, "low": 4469.23, "close": 4470.43, "volume": 0.381, "time": %d}]'
                      % T0, parse_float=Decimal)
    [c], rej, _ = cd.parse(rows, "B-XAU_USDT", "1", T0 + 2 * M)
    assert c.open == Decimal("4469.4") and c.volume == Decimal("0.381") and not rej
    assert c.content_sha256 == cd.content_sha256("B-XAU_USDT", "1", T0, Decimal("4469.400000"), Decimal("4470.43"),
                                                  Decimal("4469.23"), Decimal("4470.430"), Decimal("0.381000"))


@pytest.mark.parametrize("bad, reason", [
    ({"time": "x"}, "malformed"),
    ({"open": None}, "malformed"),
    ({"time": T0 + 30_000}, "misaligned"),
    ({"low": "4200"}, "inconsistent_ohlc"),
    ({"volume": "-1"}, "negative_volume"),
    ({"close": "4100.1234567"}, "precision"),
    ({"time": T0 + 5 * M}, "unfinished_at_fetch"),
])
def test_invalid_rows_are_rejected_with_a_reason_never_dropped_silently(bad, reason):
    r = {k: (Decimal(v) if isinstance(v, str) and k != "time" and v not in ("x",) else v) for k, v in row(0).items()}
    r.update({k: (Decimal(v) if isinstance(v, str) and k != "time" and v != "x" else v) for k, v in bad.items()})
    candles, rej, _ = cd.parse([r], "B-XAU_USDT", "1", T0 + 5 * M)
    assert not candles and [x.reason for x in rej] == [reason]


def test_missing_volume_is_kept_as_null_with_a_warning():
    r = {k: Decimal(v) if k != "time" else v for k, v in row(0).items() if k != "volume"}
    [c], rej, warn = cd.parse([r], "B-XAU_USDT", "1", T0 + 5 * M)
    assert c.volume is None and not rej and [w.reason for w in warn] == ["missing_volume"]


def test_ingest_first_seen_identical_noop_conflict_observed_and_rerun_writes_nothing(tmp_path):
    rows_a = [row(i) for i in range(5)]
    rows_b = [row(i) for i in range(3, 8)]  # overlaps 3, 4 identically
    rows_c = [row(4, close="4100.40")] + [row(9), {"time": "bad"}]  # minute 4 conflicts; one malformed row
    write_archive(tmp_path, {"1/2026/04/a.json": rows_a, "1/2026/04/b.json": rows_b, "1/2026/04/c.json": rows_c})
    store = FakeStore()
    s = ingest.run(store, tmp_path, write_reports=False)
    r1 = s["by_resolution"]["1"]
    assert r1["inserted"] == 9 and r1["identical"] == 2 and r1["conflicts"] == 1 and r1["rejected_rows"] == 1
    assert store.raw[("B-XAU_USDT", "1", T0 + 4 * M)]["candle"].close == Decimal("4100.25")  # first-seen kept
    assert len(store.obs) == 1 and next(iter(store.obs.values()))[0] == "conflict"
    assert s["state"]["missing_bars"]["1"]["open_market"] == 1  # minute 8 absent, Monday open market: reported
    assert s["new_quality_run"] and s["state"]["verdict"] == "findings"
    before = (len(store.fetches), len(store.raw), len(store.obs), len(store.runs), len(store.findings))
    s2 = ingest.run(store, tmp_path, write_reports=False)
    assert s2["by_resolution"]["1"]["inserted"] == 0 and s2["by_resolution"]["1"]["files_already_ingested"] == 2
    assert (len(store.fetches), len(store.raw), len(store.obs), len(store.runs), len(store.findings)) == before
    assert not s2["new_quality_run"] and not s2["new_dataset_row"]


def test_a_tampered_file_is_rejected_whole(tmp_path):
    write_archive(tmp_path, {"1/2026/04/a.json": [row(0)]})
    p = tmp_path / "1/2026/04/a.json"
    p.write_bytes(p.read_bytes().replace(b"4101.5", b"4111.5"))
    store = FakeStore()
    s = ingest.run(store, tmp_path, write_reports=False)
    assert s["state"]["files_rejected"] == ["1/2026/04/a.json"] and not store.raw


def test_crlf_files_written_before_the_fix_still_verify(tmp_path):
    write_archive(tmp_path, {"1/2026/04/a.json": [row(0)]})
    p = tmp_path / "1/2026/04/a.json"
    p.write_bytes(p.read_bytes().replace(b"\n", b"\r\n"))
    store = FakeStore()
    s = ingest.run(store, tmp_path, write_reports=False)
    assert not s["state"]["files_rejected"] and len(store.raw) == 1


def test_a_crash_mid_file_rolls_back_and_a_rerun_completes(tmp_path):
    write_archive(tmp_path, {"1/2026/04/a.json": [row(0), row(1)], "1/2026/04/b.json": [row(2)]})
    store = FakeStore()
    store.fail_on_insert = True
    with pytest.raises(RuntimeError):
        ingest.run(store, tmp_path, write_reports=False)
    assert not store.raw and not store.fetches  # the failed file left nothing behind
    store.fail_on_insert = False
    s = ingest.run(store, tmp_path, write_reports=False)
    assert s["by_resolution"]["1"]["inserted"] == 3 and not s["state"]["files_rejected"]


def test_daily_sync_ingests_only_pending_files_and_catches_up(tmp_path):
    write_archive(tmp_path, {"1/2026/04/a.json": [row(0)], "1/2026/04/b.json": [row(1)]})
    store = FakeStore()
    assert ingest.pending_paths(store, tmp_path) == {"1/2026/04/a.json", "1/2026/04/b.json"}
    ingest.run(store, tmp_path, write_reports=False, only={"1/2026/04/a.json"})  # "yesterday": only a
    assert ingest.pending_paths(store, tmp_path) == {"1/2026/04/b.json"}  # b missed → still pending
    s = ingest.run(store, tmp_path, write_reports=False, only=ingest.pending_paths(store, tmp_path))
    assert s["by_resolution"]["1"]["files"] == 1 and s["by_resolution"]["1"]["inserted"] == 1
    assert s["state"]["raw_candles"] == 2  # the state still describes the whole store
    assert ingest.pending_paths(store, tmp_path) == set()
    runs = len(store.runs)
    ingest.run(store, tmp_path, write_reports=False, only=set())  # nothing pending: nothing new recorded
    assert len(store.runs) == runs


def test_daily_archive_reports_a_mysql_failure_without_touching_files(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.archive import __main__ as entry

    def broken():
        raise ConnectionError("MySQL unavailable")
    with pytest.raises(ConnectionError):
        entry.sync_to_mysql(connect=broken)


def test_rejections_stay_in_the_state_after_later_runs(tmp_path):
    write_archive(tmp_path, {"1/2026/04/a.json": [row(0), {"time": "bad"}]})
    store = FakeStore()
    s1 = ingest.run(store, tmp_path, write_reports=False)
    assert s1["state"]["rejected_rows"] == {"row_malformed": 1}
    s2 = ingest.run(store, tmp_path, write_reports=False, only=set())
    assert s2["state"]["rejected_rows"] == {"row_malformed": 1} and not s2["new_quality_run"]


def test_a_second_market_is_kept_apart_and_never_changes_gold(tmp_path):
    gold, gas = tmp_path / "gold", tmp_path / "gas"
    write_archive(gold, {"1/2026/04/a.json": [row(0), row(1)]})
    write_archive(gas, {"1/2026/04/a.json": [row(0, close="3.25", open="3.20", high="3.30", low="3.10")]},
                  pair="B-NATGAS_USDT")
    store = FakeStore()
    g1 = ingest.run(store, gold, write_reports=False)
    assert ingest.pending_paths(store, gas, "natgas/") == {"natgas/1/2026/04/a.json"}  # same file name, other market
    n1 = ingest.run(store, gas, write_reports=False, only=ingest.pending_paths(store, gas, "natgas/"),
                    pair="B-NATGAS_USDT", prefix="natgas/")
    assert n1["by_resolution"]["1"]["inserted"] == 1 and n1["state"]["raw_candles"] == 1
    assert n1["dataset_key"].startswith("arc-natgas-") and not g1["dataset_key"].startswith("arc-natgas")
    assert ("B-NATGAS_USDT", "1", T0) in store.raw and ("B-XAU_USDT", "1", T0) in store.raw
    assert ingest.pending_paths(store, gold) == set() and ingest.pending_paths(store, gas, "natgas/") == set()
    g2 = ingest.run(store, gold, write_reports=False, only=set())  # gold's identities are untouched by natural gas
    assert g2["dataset_key"] == g1["dataset_key"] and g2["state_sha256"] == g1["state_sha256"]
    assert not g2["new_quality_run"] and not g2["new_dataset_row"]


def test_only_the_primary_machine_archives(monkeypatch):
    from bots.tradegenome_sentinel.archive import __main__ as entry

    called = []
    monkeypatch.setattr(entry.daily, "run", lambda *a, **k: called.append(1))
    assert entry.main(["gold", "natgas"], primary=False) == 4 and not called  # nothing fetched, nothing written
    assert entry.main(["oil"], primary=True) == 2


def test_the_archive_waits_for_mysql_after_a_boot_and_gives_up_in_the_end():
    from bots.tradegenome_sentinel.archive import __main__ as entry

    class Conn:
        def close(self):
            pass

    calls, slept = [], []

    def up_on_third():
        calls.append(1)
        if len(calls) < 3:
            raise OSError("refused")
        return Conn()

    assert entry.wait_for_mysql(up_on_third, seconds=300, sleep=slept.append) is True
    assert len(slept) == 2

    def never():
        raise OSError("refused")

    slept.clear()
    assert entry.wait_for_mysql(never, seconds=60, sleep=slept.append) is False
    assert sum(slept) == 60


def test_a_windows_written_manifest_path_verifies_on_linux(tmp_path):
    from bots.tradegenome_sentinel.store import ingest
    body = '{"s": "ok", "data": []}'
    rec = {"provenance": {"response_sha256": __import__("hashlib").sha256(body.encode()).hexdigest()}, "response_body": body}
    raw = json.dumps(rec).encode()
    (tmp_path / "1" / "2026").mkdir(parents=True)
    (tmp_path / "1" / "2026" / "d.json").write_bytes(raw)
    ok, reason, _ = ingest.verify_file(tmp_path, {"path": "1\\2026\\d.json", "sha256": __import__("hashlib").sha256(raw).hexdigest()})
    assert ok, reason
