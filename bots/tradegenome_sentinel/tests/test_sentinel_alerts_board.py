"""The Alerts page across every market (owner 19 Nov 2026): alerts/board.py (Now, History with outcomes and Left /
Took, results, channels), home/static/alertsboard.js (rendering) and the home server's board and actions."""
import json
import shutil
import subprocess
from datetime import UTC, datetime, timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.alerts import board, store
from bots.tradegenome_sentinel.decisions import core as decisions

STATIC = Path(__file__).resolve().parents[1] / "home" / "static"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
NOW = datetime(2026, 11, 19, 6, 0, tzinfo=UTC)


def fired(root, market, **row):
    store.record(store.MARKETS[market], {"id": row.pop("id"), "at_utc": row.pop("at").isoformat(), "title": "TradeGenome · x", "text": "line 1\nline 2",
                                         "url": "http://127.0.0.1:8766/?mode=live", **row}, root)


def stores(tmp_path):
    root, droot = tmp_path / "alerts", tmp_path / "decisions"
    fired(root, "xau", id="ema5-1", kind="ema5", event="ready", ema5_key="short|1", at=NOW - timedelta(hours=3))
    fired(root, "xau", id="ema5-2", kind="ema5", event="result", ema5_key="short|1", result={"won": True, "pts": 12, "usd": 4.8, "r": 1.0}, at=NOW - timedelta(hours=2))
    fired(root, "xau", id="near-1", kind="ema5_near", event="near_gap", at=NOW - timedelta(hours=1))
    fired(root, "cl", id="ng-1", kind="ngfvg", event="setup", ngfvg_key="77", at=NOW - timedelta(minutes=30))
    fired(root, "cl", id="p-1", kind="price", alert_id="a1", at=NOW - timedelta(minutes=20))
    fired(root, "cl", id="h-1", kind="health", at=NOW - timedelta(minutes=10))
    fired(root, "xau", id="old", kind="price", at=NOW - timedelta(days=9))
    decisions.record("xau", {"id": "ema5-1", "kind": "ema5", "ema5_key": "short|1", "title": "GOLD SELL"}, "left", "too late", root=droot)
    return root, droot


def test_history_has_every_market_newest_first_with_outcome_and_decision(tmp_path):
    root, droot = stores(tmp_path)
    h = board.history(7, NOW, root, droot)
    assert [r["id"] for r in h] == ["h-1", "p-1", "ng-1", "near-1", "ema5-2", "ema5-1"]  # 9 days old: outside 7
    cats = {r["id"]: r["category"] for r in h}
    assert cats == {"h-1": "system", "p-1": "price", "ng-1": "setups", "near-1": "near", "ema5-2": "setups", "ema5-1": "setups"}
    ready = next(r for r in h if r["id"] == "ema5-1")
    assert ready["outcome"] == "won" and ready["result"]["r"] == 1.0 and ready["decision"] == "left" and ready["notes"] == ["too late"]
    assert next(r for r in h if r["id"] == "ng-1")["outcome"] == "open" and next(r for r in h if r["id"] == "p-1")["outcome"] is None
    assert board.DEFAULT_OFF == ("near", "system")


def test_watching_lists_strategies_alerts_trades_and_levels(tmp_path, monkeypatch):
    root, _ = stores(tmp_path)
    m = store.MARKETS["xau"]
    store.add(m, {"kind": "price", "level": "3800", "repeat": False}, "3780", root)
    monkeypatch.setattr("bots.tradegenome_sentinel.coach.rules.live_engines", lambda: {"xau": ["ema5", "emabuy"]})
    ans = {"xau": {"price": "3780", "atr15": "10", "cards": [{"setup": {"engine": "ema5", "stage": "forming", "side": "short", "ready_if": "the 15:27 candle closes ≤ 3785.11"},
                                                              "verdict": {"state": "WAIT"}}]}}
    lv = {"xau": [{"kind": "liq.pdl", "tf": "1D", "side": "sell_side", "price": "3742"}]}
    w = {x["market"]: x for x in board.watching(ans, lv, root)}["xau"]
    assert [(s["engine"], s["stage"], s["line"]) for s in w["strategies"]] == [("ema5", "forming", "ready if the 15:27 candle closes ≤ 3785.11"),
                                                                              ("emabuy", "watching", "no setup forming")]
    assert w["alerts"][0]["level"] == "3800" and w["alerts"][0]["dist"] == {"pts": "20", "atr": "2.0"}
    assert w["levels"][0]["name"] == "1D PDL" and w["levels"][0]["dist"]["pts"] == "-38"


def test_channels_and_results(tmp_path, monkeypatch):
    root, _ = stores(tmp_path)
    store.set_settings(store.MARKETS["cl"], {"telegram": False}, root)
    c = {x["market"]: x for x in board.channels(root)}
    assert c["xau"]["telegram"] and not c["cl"]["telegram"] and c["xau"]["url"].endswith("/?mode=live&drawer=alerts")
    monkeypatch.setattr("bots.tradegenome_sentinel.coach.rules.live_engines", lambda: {"cl": ["ngfvg"]})
    st = {"ngfvg": {"score_all": {"trades": 9, "won": 7, "net_r": 4.51}}}
    store.save_state(store.MARKETS["cl"], st, root)
    assert board.results(root) == [{"market": "cl", "label": store.MARKETS["cl"].label, "port": store.MARKETS["cl"].port, "engine": "ngfvg",
                                    "name": "FVG after CHoCH", "score": {"trades": 9, "won": 7, "net": "4.51", "unit": "R", "open": None},
                                    "since": "since it went live on this market"}]


def node(js: str, data):
    script = ('const ABoard = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return ABoard;")();\n'
              'const D = JSON.parse(process.argv[2]);\n'
              f"process.stdout.write(JSON.stringify((() => {{ {js} }})()));")
    return json.loads(subprocess.run(["node", "-e", script, str(STATIC / "alertsboard.js"), json.dumps(data, default=str)],
                                     capture_output=True, text=True, encoding="utf-8", check=True).stdout)


@need_node
def test_the_page_renders_now_history_filters_and_settings(tmp_path):
    root, droot = stores(tmp_path)
    h = board.history(7, NOW, root, droot)
    html = node('return ABoard.history(D, new Set(["setups", "price", "levels", "trades"]), "all");', h)
    assert "won +1.00R" in html and "you left it" in html and "📝 too late" in html and "line 1" in html
    assert "near_gap" not in html and "h-1" not in html and "line 2" not in html  # near misses and system off; first line only
    only_cl = node('return ABoard.history(D, new Set(["setups", "price"]), "cl");', h)
    assert "won +1.00R" not in only_cl and "open" in only_cl
    w = {"watching": [{"market": "xau", "label": "GOLD", "dp": 2, "price": "3780", "strategies": [{"engine": "ema5", "name": "EMA5", "stage": "forming", "side": "short",
                       "line": "ready if x", "verdict": {"state": "STAND_ASIDE", "reason": "brake: month"}}], "alerts": [{"id": "a1", "kind": "price", "level": "3800",
                       "direction": "above", "repeat": False, "paused": False, "dist": {"pts": "20", "atr": "2.0"}}], "trades": [], "levels": [], "levels_on": True, "levels_n": 0}]}
    now = node("return ABoard.now(D, 'all');", w)
    assert "EMA5" in now and "⛔ brake: month" in now and "▲ 3800.00" in now and "+20.00 · 2.0 ATR" in now and 'data-act="pause"' in now and 'data-add="xau"' in now
    s = node('return ABoard.strip(D);', [{"market": "cl", "label": "CRUDE", "telegram": False, "toast": True, "sound": True, "paused_until": None, "url": "u"}])
    assert s == "Telegram on 0 of 1 markets · not paused"


def test_the_home_server_serves_the_board_and_passes_actions_to_the_viewer(monkeypatch):
    from bots.tradegenome_sentinel.home import server as home
    calls = []

    class R:
        def __init__(self, body): self.body = body
        def __enter__(self): return self
        def __exit__(self, *a): return False
        def read(self): return json.dumps(self.body).encode()
    monkeypatch.setattr(home, "urlopen", lambda req, timeout=0: calls.append((req.full_url, req.data)) or R({"settings": {}}))
    code, out = home.alerts_act({"market": "cl", "action": "delete", "body": {"id": "a1"}})
    assert code == 200 and out["ok"] and calls[0][0].endswith(f":{store.MARKETS['cl'].port}/api/alerts/delete") and json.loads(calls[0][1]) == {"id": "a1"}
    assert home.alerts_act({"market": "cl", "action": "rules", "body": {}})[0] == 400  # only add / edit / delete / test / settings
    page = (STATIC / "alerts.html").read_text(encoding="utf-8")
    assert '<script src="alertsboard.js">' in page and '["now", "Watching"]' in page and "/api/alerts/act" in page and "TG.shell(" in page


@need_node
def test_a_heads_up_that_never_became_a_setup_has_no_outcome():
    r = {"trade": {"engine": "ema5"}, "outcome": "open", "event": "heads_up", "result": None}
    assert node("return [ABoard.outcome(D[0]), ABoard.outcome(D[1])];", [r, {**r, "event": "ready"}]) == ["", '<span class="pill acc">open</span>']


def test_what_price_did_after_a_price_alert():
    from decimal import Decimal as D
    t0 = 1_794_830_220_000  # the minute it fired, crossing 100 upward
    mins = {t0 + i * 60_000: (D("100"), D(str(100 + h)), D(str(100 + lo)), D(str(100 + c))) for i, (h, lo, c) in enumerate(
        [(1, 0, 0.5)] + [(2, 0, 1)] * 10 + [(3, -1, 2)] * 10 + [(1, -2, -1)] * 45)}
    a = board.after_price(mins, t0, "100", True, t0 + 200 * 60_000)
    assert a["m15"] == "2" and a["h1"] == "-1" and a["ran"] == "3" and a["back"] == "2" and a["closed_back_min"] == 21 and a["minutes"] == 60
    part = board.after_price(mins, t0, "100", True, t0 + 12 * 60_000)  # 11 closed minutes so far
    assert part["m15"] is None and part["h1"] is None and part["minutes"] == 11 and part["closed_back_min"] is None
    down = board.after_price(mins, t0, "100", False, t0 + 200 * 60_000)  # crossed downward: a close above is "back"
    assert down["closed_back_min"] == 1 and down["ran"] == "2"
    assert board.after_price(mins, t0 + 10**9, "100", True, t0 + 10**10) is None


def test_history_rows_carry_after_for_price_alerts_only(tmp_path):
    root, droot = stores(tmp_path)
    store.record(store.MARKETS["xau"], {"id": "p-2", "kind": "price", "at_utc": (NOW - timedelta(hours=2)).isoformat(), "text": "GOLD reached 100 ↑ (high 100.5)",
                                        "at_ms": int((NOW - timedelta(hours=2)).timestamp() * 1000), "levels": ["100"]}, root)
    from decimal import Decimal as D
    t0 = int((NOW - timedelta(hours=2)).timestamp() * 1000)
    seen = []
    h = board.history(7, NOW, root, droot, read_minutes=lambda mk, since: seen.append((mk, since)) or {t0 + 60_000: (D(100), D(101), D(99.5), D("100.4"))})
    p2 = next(r for r in h if r["id"] == "p-2")
    assert p2["after"]["now"] == "0.4" and p2["after"]["minutes"] == 1 and seen == [("xau", t0)]
    assert "after" not in next(r for r in h if r["id"] == "ema5-1")


@need_node
def test_the_after_line_reads_plainly():
    a = {"dp": 2, "after": {"m15": "2", "h1": "-1", "now": "-1", "minutes": 60, "ran": "3", "back": "2", "closed_back_min": 21, "up": True}}
    assert node("return ABoard.after(D);", a) == '<div class="after">↳ 15 min later 2.00 above · 1 h later 1.00 below · ran on 3.00 · came back 2.00 · closed back below the level after 21 min</div>'
    b = {"dp": 2, "after": {"m15": None, "h1": None, "now": "0.4", "minutes": 7, "ran": "1", "back": "0.5", "closed_back_min": None, "up": False}}
    assert "now (7 min) 0.40 above" in node("return ABoard.after(D);", b) and "no close back above yet" in node("return ABoard.after(D);", b)



def test_settings_forms_and_the_rule_guard(tmp_path, monkeypatch):
    root, _ = stores(tmp_path)
    monkeypatch.setattr("bots.tradegenome_sentinel.coach.rules.live_engines", lambda: {"xau": ["ema5", "trend200"], "cl": ["ngfvg"]})
    store.set_settings(store.MARKETS["xag"], {"telegram": False}, root)
    f = board.settings_forms({"xau": {"atr15": "10"}}, root)
    assert f["delivery"]["telegram"] is None and f["delivery"]["push"] is True  # differs by market / the same everywhere
    xau = next(m for m in f["markets"] if m["market"] == "xau")
    assert xau["atr15"] == "10" and xau["level_near"] and [s["engine"] for s in xau["strategies"]] == ["ema5", "trend200"]
    e5 = xau["strategies"][0]
    assert set(e5["prefs"]) == {"on", "heads_up", "near_miss", "near_gaps", "near_min"} and "min_gap" in e5["rule"] and e5["version"] == "0.6"
    # a store never set to rule 0.6 (the defaults) says where it differs from the version
    assert e5["differs"]["min_gap"] == {"now": "0", "version": "1"} and "on" not in e5["rule"]
    assert next(m for m in f["markets"] if m["market"] == "cl")["strategies"][0]["prefs"] == {}  # FVG after CHoCH: alerts always on
    assert board.clean_patch({"telegram": False, "ema5": {"heads_up": False}, "level_near": "3"}) == {"telegram": False, "ema5": {"heads_up": False}, "level_near": "3"}
    for bad in ({"ema5": {"min_gap": "0.5"}}, {"emabuy": {"trail": False}}, {"setup_tfs": ["5M"]}):
        with pytest.raises(ValueError):
            board.clean_patch(bad)


def test_the_home_server_refuses_a_rule_change_and_applies_delivery_to_every_market(monkeypatch):
    from bots.tradegenome_sentinel.home import server as home
    sent = []
    monkeypatch.setattr(home, "_viewer_post", lambda m, action, payload: sent.append((m.key, action, payload)) or (200, {"ok": True}))
    assert home.alerts_act({"market": "xau", "action": "settings", "body": {"ema5": {"min_gap": "0.2"}}})[0] == 400 and not sent
    assert home.alerts_act({"market": "all", "action": "settings", "body": {"telegram": False}}) == (200, {"ok": True})
    assert sorted(k for k, _, _ in sent) == sorted(store.MARKETS) and all(p == {"telegram": False} for _, _, p in sent)


@need_node
def test_the_settings_tab_renders_delivery_device_and_read_only_rules():
    f = {"delivery": {"telegram": True, "push": None, "session_only": True, "sound": False}, "snooze_minutes": [30, 120], "words": {"on": "Alerts", "near_min": "Near-miss smallest gap"},
         "markets": [{"market": "xau", "label": "GOLD", "dp": 2, "atr15": "10", "levels": True, "level_near": "2", "trades": True, "near": "1", "pnl_loss": "", "pnl_gain": "",
                      "paused_until": None, "strategies_url": "s", "settings_url": "u",
                      "strategies": [{"engine": "ema5", "name": "EMA5", "id": "ema5-snapback", "version": "0.6", "prefs": {"on": True, "near_min": "0.5"},
                                      "rule": {"min_gap": "1", "body_pct": "45"}, "differs": {"body_pct": {"now": "45", "version": "40"}}}]}]}
    html = node('return ABoard.forms(D, "all", "<i>DEVICE</i>");', f)
    assert 'data-set="telegram" data-scope="all" checked' in html and "Pop-ups differs by market" in html and 'data-pause="30"' in html and "2 h" in html
    assert "Send my alerts by" in html and 'data-set="push" data-scope="all" data-mixed' in html  # settings read as sentences
    assert "<i>DEVICE</i>" in html and "≈ 0.20 ATR" in html and 'data-set="ema5.on" data-scope="xau" checked' in html and 'data-set="ema5.near_min"' in html
    assert "Rule 0.6 (read only)" in html and "min gap 1 · body pct 45" in html and "differs from version 0.6: body pct 45 (version 40)" in html
    assert 'data-set="ema5.min_gap"' not in html  # the rule is never an input
