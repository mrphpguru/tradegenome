"""viewer/replay_store.py (doc 92 step 2): saved past days are used only while their data and code are unchanged."""
import json
from datetime import date

from bots.tradegenome_sentinel.viewer import replay_store as rs
from bots.tradegenome_sentinel.viewer import server


def _saved_set(root, market, data, code, days):
    d = root / market / f"20261120T000000-{data[:12]}"
    (d / "days").mkdir(parents=True)
    for k, v in days.items():
        rs.write_gz(d / "days" / f"{k}.json.gz", v)
    m = {"version": rs.VERSION, "market": market, "data": data, "code": code, "data_days": sorted(days),
         "mtf": {"status": "ready", "error": None, "build_seconds": 1.0},
         "zones01": {k: None for k in rs.META_Z01} | {"status": "ready"}}
    (d / "manifest.json").write_text(json.dumps(m))
    return d


def test_find_checks_data_and_code(tmp_path, monkeypatch):
    monkeypatch.setattr(rs, "ROOT", tmp_path)
    code = {"viewer/replay_store.py": rs.file_sha(rs.PKG / "viewer/replay_store.py")}
    d = _saved_set(tmp_path, "cl", "a" * 64, code, {"2026-01-05": {"date": "2026-01-05"}})
    assert rs.find("cl", "a" * 64) == d
    assert rs.find("cl", "b" * 64) is None  # other data
    assert rs.find("xag", "a" * 64) is None
    m = json.loads((d / "manifest.json").read_text())
    m["code"] = {"viewer/replay_store.py": "0" * 64}  # the code that built it has changed since
    (d / "manifest.json").write_text(json.dumps(m))
    assert rs.find("cl", "a" * 64) is None
    m["code"] = {"viewer/gone.py": "0" * 64}
    (d / "manifest.json").write_text(json.dumps(m))
    assert rs.find("cl", "a" * 64) is None


def test_data_identity_follows_the_file(tmp_path):
    f = tmp_path / "c.json"
    f.write_text("[1]")
    a = rs.data_identity([f], "lq-0.5")
    assert a == rs.data_identity([f], "lq-0.5") != rs.data_identity([f], "lq-0.4")
    assert rs.data_identity([f], "lq-0.5", "x") != a
    f.write_text("[2]")
    assert rs.data_identity([f], "lq-0.5") != a


def test_saved_reads_days_and_keeps_a_few(tmp_path, monkeypatch):
    monkeypatch.setattr(rs, "KEEP_DAYS_IN_MEMORY", 2)
    days = {f"2026-01-0{i}": {"date": f"2026-01-0{i}", "bars": {"1M": [{"c": str(i)}]}} for i in range(1, 5)}
    s = rs.Saved(_saved_set(tmp_path, "cl", "a" * 64, {}, days))
    assert s.data_days == sorted(days) and s.source() is None
    for i in range(1, 5):
        assert s.day(date(2026, 1, i)) == days[f"2026-01-0{i}"]
    assert len(s._days) == 2 and s.day(date(2026, 2, 1)) is None


def test_viewer_answers_from_the_saved_set():
    st = server.State.__new__(server.State)
    st.saved_mode, st.saved, st.replay_error = True, None, None
    assert st.day(date(2026, 1, 5)) == {"error": server.PREPARING} and st.data_days == []
    assert st.mtf_status() == "pending" and st.z01_status() == "pending"
    st.replay_error = "boom"
    assert st.day(date(2026, 1, 5))["error"] == "past days could not be prepared: boom" and st.mtf_status() == "error"

    class S:
        data_days = ["2026-01-05"]
        manifest = {"mtf": {"status": "ready"}, "zones01": {"status": "ready"}}

        def day(self, d):
            return {"date": d.isoformat()} if d.isoformat() in self.data_days else None
    st.saved = S()
    assert st.day(date(2026, 1, 5)) == {"date": "2026-01-05"} and st.data_days == ["2026-01-05"]
    assert st.day(date(2026, 1, 6)) == {"error": "no saved replay for 2026-01-06"}
    assert st.mtf_status() == "ready"
