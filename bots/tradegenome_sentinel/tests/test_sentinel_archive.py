"""Daily archive: write-once, complete days only, verbatim body, revision observations, gap report (fake HTTP)."""
import json
from datetime import date, datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel import markets
from bots.tradegenome_sentinel.archive import daily
from bots.tradegenome_sentinel.data.bars import UTC


def body_for(start, end, resolution, skip=(), bump=None):
    step = int(resolution) * 60
    rows, t = [], int(start.timestamp()) // step * step
    while t <= int(end.timestamp()):
        if t not in skip:
            p = 4100.25 + (bump or {}).get(t, 0)
            rows.append('{"open": %s, "high": %s, "low": %s, "volume": 0.381, "close": %s, "time": %d}'
                        % (p, p + 1, p - 1, p, t * 1000))
        t += step
    return '{"s": "ok", "data": [' + ", ".join(rows) + "]}"


def fake(skip=(), bump=None, calls=None):
    def get(resolution, start, end):
        if calls is not None:
            calls.append((resolution, start))
        return daily.Raw(200, body_for(start, end, resolution, skip, bump))
    return get


NOW = datetime(2026, 4, 15, 1, 0, tzinfo=UTC)
FIRST = date(2026, 4, 12)  # Sunday (weekend + reopen), Monday, Tuesday


def test_complete_days_only():
    assert daily.complete_days(datetime(2026, 4, 15, 0, 5, tzinfo=UTC), FIRST)[-1] == date(2026, 4, 13)
    assert daily.complete_days(datetime(2026, 4, 15, 0, 11, tzinfo=UTC), FIRST)[-1] == date(2026, 4, 14)


def test_archive_is_write_once_verbatim_and_manifested(tmp_path):
    s = daily.run(tmp_path, NOW, fake(), pause=0, first=FIRST)
    assert s["counts"] == {"archived": 6}
    p = daily.day_path(tmp_path, "1", date(2026, 4, 13))
    rec = json.loads(p.read_text())
    assert rec["response_body"].startswith('{"s": "ok"') and '"volume": 0.381' in rec["response_body"]
    assert rec["provenance"]["pair"] == "B-XAU_USDT" and rec["summary"]["valid"] == 1440
    manifest = (tmp_path / "manifest.jsonl").read_text().splitlines()
    assert len(manifest) == 6
    before = p.read_bytes()
    s = daily.run(tmp_path, NOW, fake(), pause=0, first=FIRST)  # second run: only re-verifies the last days
    assert set(s["counts"]) == {"verified_identical"} and p.read_bytes() == before
    assert len((tmp_path / "manifest.jsonl").read_text().splitlines()) == 6


def test_a_revised_day_is_stored_as_an_observation_never_applied(tmp_path):
    daily.run(tmp_path, NOW, fake(), pause=0, first=FIRST)
    p = daily.day_path(tmp_path, "1", date(2026, 4, 14))
    before = p.read_bytes()
    t = int(datetime(2026, 4, 14, 10, 0, tzinfo=UTC).timestamp())
    s = daily.run(tmp_path, NOW, fake(bump={t: 0.5}), pause=0, first=FIRST)
    assert "revision_observed" in s["counts"] and p.read_bytes() == before
    obs = list((tmp_path / "observations" / "1").glob("2026-04-14__*.json"))
    assert len(obs) == 1 and json.loads(obs[0].read_text())["differs_from"].endswith("2026-04-14.json")


def test_gap_report_splits_open_market_and_closed_minutes(tmp_path):
    missing_open = int(datetime(2026, 4, 13, 10, 7, tzinfo=UTC).timestamp())  # Monday, open
    missing_closed = int(datetime(2026, 4, 12, 18, 38, tzinfo=UTC).timestamp())  # Sunday, closed
    s = daily.run(tmp_path, NOW, fake(skip=(missing_open, missing_closed)), pause=0, first=FIRST)
    mon = json.loads(daily.day_path(tmp_path, "1", date(2026, 4, 13)).read_text())["summary"]
    sun = json.loads(daily.day_path(tmp_path, "1", date(2026, 4, 12)).read_text())["summary"]
    assert mon["missing_open_market_utc"] == ["2026-04-13T10:07:00+00:00"] and mon["valid"] == 1439
    assert sun["missing_open_market_utc"] == [] and sun["missing_closed_window"] == 1
    assert {"day": "2026-04-13", "resolution": "1", "missing": 1} in s["open_market_gaps"]


def test_failed_fetch_writes_nothing(tmp_path):
    s = daily.run(tmp_path, NOW, lambda *a: daily.Raw(None, None, "timeout"), pause=0, first=FIRST)
    assert s["counts"] == {"fetch_failed": 6}
    assert not list(tmp_path.glob("1/**/*.json"))


def test_viewer_reviews_are_new_files_and_dates_are_validated(tmp_path, monkeypatch):
    import pytest

    from bots.tradegenome_sentinel.viewer import server
    monkeypatch.setattr(server, "REVIEW_DIR", tmp_path)
    a = server.save_review({"date": "2026-03-23", "verdict": "match", "notes": "ok"})
    b = server.save_review({"date": "2026-03-23", "verdict": "minor", "notes": "second"})
    assert a != b and len(list(tmp_path.glob("*.json"))) == 2
    with pytest.raises(ValueError):
        server.save_review({"date": "../../etc"})


def test_file_bytes_hash_to_the_manifest_sha(tmp_path):
    import hashlib
    daily.run(tmp_path, NOW, fake(), pause=0, first=FIRST)
    for line in (tmp_path / "manifest.jsonl").read_text().splitlines():
        entry = json.loads(line)
        assert hashlib.sha256((tmp_path / entry["path"]).read_bytes()).hexdigest() == entry["sha256"]


def test_another_market_records_its_pair_and_requests_it(tmp_path, monkeypatch):
    s = daily.run(tmp_path, NOW, fake(), pause=0, first=FIRST, pair="B-NATGAS_USDT")
    assert s["counts"]["archived"] == 6
    rec = json.loads(daily.day_path(tmp_path, "1", FIRST).read_text(encoding="utf-8"))
    assert rec["provenance"]["pair"] == "B-NATGAS_USDT"
    seen = []
    monkeypatch.setattr(daily.urllib.request, "urlopen", lambda req, timeout: seen.append(req.full_url) or (_ for _ in ()).throw(daily.urllib.error.URLError("offline")))
    daily.run(tmp_path / "x", NOW, pause=0, first=NOW.date() - timedelta(days=1), pair="B-NATGAS_USDT")
    assert seen and all("pair=B-NATGAS_USDT" in u for u in seen)
    assert daily.MARKETS["gold"].pair == "B-XAU_USDT" and daily.MARKETS["gold"].prefix == ""
    assert daily.MARKETS["natgas"].prefix == "natgas/" and daily.MARKETS["natgas"].root != daily.ARCHIVE_DIR


def test_every_market_has_its_own_pair_folder_and_prefix_and_the_daily_task_runs_them_all():
    ms = list(daily.MARKETS.values())
    assert {m.key: m.pair for m in ms} == {"gold": "B-XAU_USDT", "natgas": "B-NATGAS_USDT", "silver": "B-XAG_USDT",
                                           "crude": "B-CL_USDT", "eth": "B-ETH_USDT", "btc": "B-BTC_USDT"}
    assert len({m.root for m in ms}) == len({m.prefix for m in ms}) == len({m.pair for m in ms}) == 6
    assert [m.key for m in ms if m.always_open] == ["btc", "eth"]  # registry order (config/markets.json)
    # the daily task (Ubuntu, ops/linux/run_archive.sh) archives every registry market: it passes `markets archive`
    sh = (Path(daily.__file__).parents[1] / "ops" / "linux" / "run_archive.sh").read_text(encoding="utf-8")
    assert "$($PY -m bots.tradegenome_sentinel.markets archive)" in sh
    assert [m.archive_name for m in markets.all() if m.archive_name] == list(daily.MARKETS)


def test_sentinel_never_runs_or_serves_an_experiment():
    """Doc 81 §2.3: an experiment lives only in its research worktree; Sentinel's jobs never run, serve or link one
    (FCR Break's daily paper record and page server were removed, owner 18 Nov 2026)."""
    root = Path(__file__).resolve().parents[1]
    files = ["ops/linux/run_archive.sh", "ops/linux/install.sh",
             "ops/linux/sentinel_job.py", "home/static/markets.html"]
    for rel in files:
        text = (root / rel).read_text(encoding="utf-8")
        for bad in ("../tg-", "..\\tg-", "tg-fcr", "forward_daily.py", "fcr-pages", "FCR paper test"):
            assert bad not in text, (rel, bad)


def test_crypto_counts_weekend_minutes_as_open_market_gaps():
    sat = date(2026, 11, 7)   # COMEX shut all day; crypto trades
    rows = [{"time": int(datetime(2026, 11, 7, 0, m, tzinfo=UTC).timestamp() * 1000), "open": 1, "high": 1, "low": 1,
             "close": 1, "volume": 1} for m in range(10)]
    metal = daily.summarise(rows, "1", sat)
    crypto = daily.summarise(rows, "1", sat, always_open=True)
    assert metal["missing_open_market_utc"] == [] and metal["missing_closed_window"] == 1430
    assert len(crypto["missing_open_market_utc"]) == 1430 and crypto["missing_closed_window"] == 0
