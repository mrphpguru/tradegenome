"""The bias record (context/bias_record.py, doc 106): runs from regime rows, the label known at an instant, the bias and
its relation to a setup, the store sync (idempotent), the card line and the Strategies page conditions."""
from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.context import bias_record as br  # noqa: E402

H = 3_600_000


def row(at_h: int, label: str, vol: str = "normal") -> dict:
    from datetime import UTC, datetime
    return {"at_ms": at_h * H, "label": label, "volatility": vol, "opened_at": datetime.fromtimestamp((at_h - 1) * 3600, UTC).isoformat()}


def test_runs_store_only_changes():
    rs = br.runs([row(1, "ranging"), row(2, "ranging"), row(3, "trending_down"), row(4, "trending_down", "expansion")])
    assert [(r["label"], r["volatility"], r["known_ms"], r["last_ms"], r["bars"]) for r in rs] == [
        ("ranging", "normal", H, 2 * H, 2), ("trending_down", "normal", 3 * H, 3 * H, 1), ("trending_down", "expansion", 4 * H, 4 * H, 1)]


def test_label_known_at_an_instant_never_a_later_one():
    loaded = {tf: [] for tf in br.TFS}
    loaded["4H"] = [(H, "ranging", "normal", 0), (5 * H, "trending_down", "normal", H)]
    at = {r["tf"]: r for r in br.rows_at(loaded, 5 * H - 1)}
    assert at["4H"]["label"] == "ranging" and at["1H"]["status"] == "missing"
    assert {r["tf"]: r for r in br.rows_at(loaded, 5 * H)}["4H"]["label"] == "trending_down"


def snap_of(labels: dict) -> dict:
    return br.snapshot([{"tf": tf, "status": "closed", "label": lab, "dir": br.tv.DIRECTION[lab], "volatility": "normal"}
                        for tf, lab in labels.items()])


def test_bias_relation_and_line():
    s = snap_of({"4H": "trending_down", "1H": "trending_down", "30M": "trending_down", "15M": "ranging", "1D": "ranging"})
    assert s["bias"] == "short" and s["bear"] == 3 and s["n"] == 4
    assert br.relation("short", s) == "with" and br.relation("long", s) == "against"
    assert br.line(s, "short").startswith("✅ Bias SHORT 3/4 · with the sell · 4H down · 1H down")
    w = snap_of({"4H": "trending_up", "1H": "trending_down", "30M": "ranging", "15M": "ranging"})
    assert w["bias"] == "WAIT" and br.relation("short", w) == "wait"
    assert "not known" in br.line(None, "short")
    assert br.tf_relation("short", "trending_down") == "with" and br.tf_relation("short", "ranging") == "sideways"


class Cur:
    def __init__(self, db):
        self.db, self.res = db, None

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def execute(self, sql, args):
        if sql.startswith("SELECT MIN"):
            iid, tf = args
            ks = [r[6] for r in self.db if r[0] == iid and r[1] == tf]
            self.res = (min(ks) if ks else None,)
        elif sql.startswith("SELECT"):
            iid, tf = args
            rows = sorted((r for r in self.db if r[0] == iid and r[1] == tf), key=lambda r: -r[6])
            self.res = (rows[0][6], rows[0][7]) if rows else None
        else:  # UPDATE last_ms, bars
            last, bars, iid, tf, known = args
            for i, r in enumerate(self.db):
                if r[:2] == (iid, tf) and r[6] == known:
                    self.db[i] = (*r[:7], last, bars)

    def executemany(self, sql, rows):
        self.db.extend(rows)

    def fetchone(self):
        return self.res


class Conn:
    def __init__(self):
        self.db = []

    def cursor(self):
        return Cur(self.db)

    def commit(self):
        pass


def test_sync_is_incremental_and_idempotent():
    c = Conn()
    reg = {"4H": [row(1, "ranging"), row(2, "ranging")]}
    assert br.sync(c, 7, reg) == 1 and len(c.db) == 1
    assert br.sync(c, 7, reg) == 0, "nothing new: nothing written"
    reg["4H"].append(row(3, "ranging"))
    assert br.sync(c, 7, reg) == 1 and c.db[0][7] == 3 * H and c.db[0][8] == 3, "the open run is stretched"
    reg["4H"].append(row(4, "trending_up"))
    assert br.sync(c, 7, reg) == 1 and len(c.db) == 2 and c.db[1][3] == "trending_up"


def test_strategies_page_conditions(monkeypatch):
    from bots.tradegenome_sentinel.strategies import tracker
    s = snap_of({"4H": "trending_down", "1H": "trending_down", "30M": "trending_down", "15M": "ranging", "1D": "trending_up"})
    monkeypatch.setattr("bots.tradegenome_sentinel.marks.bias.snaps_at", lambda pair, ms, conn=None: {m: s for m in ms})
    trades = [{"entry_ms": 1, "side": "short"}, {"entry_ms": 2, "side": "long"}]
    ctx = {"market": "xau"}
    assert tracker.condition_values("bias", trades, ctx) == ["with", "against"]
    assert tracker.condition_values("bias_4h", trades, ctx) == ["with", "against"]
    assert tracker.condition_values("bias_1d", trades, ctx) == ["against", "with"]
    assert tracker.condition_values("vol_1h", trades, ctx) == ["normal", "normal"]
    for st in tracker.registry()["strategies"]:
        if st["engine"] != "rsi5232":
            assert set(tracker.BIAS_CONDS) <= set(st["conditions"]), st["id"]


def test_a_setup_card_carries_the_bias_line(monkeypatch, tmp_path):
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store
    s = snap_of({"4H": "trending_down", "1H": "trending_down", "30M": "trending_down", "15M": "ranging"})
    monkeypatch.setattr(A, "setup_bias", lambda m, kind, title, card, ids, now, brief=None: {"line": br.line(s, "short"), "relation": "with", "grade": None, **s})
    monkeypatch.setattr(A.cards, "post", lambda *a, **k: {"card": "ema5|short|1", "telegram": "sent"})
    row_ = A.fire(store.MARKETS["xau"], "ema5", "TradeGenome · GOLD SELL · EMA5 setup", "ready", None, tmp_path,
                  card={"id": "ema5|short|1", "head": "h", "step": "Setup ready", "ready": True}, ema5_key="short|1")
    assert row_["text"].endswith("✅ Bias SHORT 3/4 · with the sell · 4H down · 1H down") and row_["bias"]["relation"] == "with"
    row2 = A.fire(store.MARKETS["xau"], "ema5", "t", "result", None, tmp_path, card={"id": "ema5|short|1", "step": "Result", "after": True})
    assert "Bias" not in row2["text"], "only the ready step"


def test_setup_grade():
    from datetime import UTC, datetime
    from bots.tradegenome_sentinel.context import setup_grade as G
    eve = int(datetime(2026, 12, 9, 14, 40, tzinfo=UTC).timestamp() * 1000)  # 20:10 IST
    morn = int(datetime(2026, 12, 9, 3, 30, tzinfo=UTC).timestamp() * 1000)  # 09:00 IST
    down = snap_of({"1D": "trending_down", "4H": "trending_down", "1H": "trending_down", "30M": "trending_down", "15M": "ranging"})
    wait = snap_of({"1D": "trending_up", "4H": "ranging", "1H": "ranging", "30M": "ranging", "15M": "ranging"})
    a = G.grade("ema5", "xau", "short", eve, 15.0, down, {"trade": {"flow": "with"}})
    assert a == {"grade": "A", "why": "in 18–22 IST · bias with · 1D ↓ 4H ↓ · busy · liquidity flow with", "facts": "4/4"}
    assert G.grade("ema5", "xau", "short", eve, 15.0, down, {"trade": {"flow": "against"}})["grade"] == "A", "10 Dec: A from 3 of 4"
    assert G.grade("ema5", "xau", "short", eve, 9.0, down, {"trade": {"flow": "against"}})["grade"] == "B", "2 of 4"
    assert G.grade("ema5", "xau", "short", eve, 9.0, down)["grade"] == "B", "quiet evening: some facts"
    assert G.grade("ema5", "xau", "short", morn, 9.0, wait) == {"grade": "C", "why": "outside its hours · bias WAIT · 1D ↑ 4H ↔ · quiet · liquidity flow not known", "facts": "0/4"}
    assert G.grade("ema5", "xau", "short", morn, 9.0, None)["why"] == "outside its hours · bias not known · trend not known · quiet · liquidity flow not known"
    assert G.grade("ema5", "cl", "short", eve, 0.5, down) is None, "no recipe: nothing borrowed from gold"
    assert G.grade("emabuy", "xau", "short", eve, 15.0, down) is None, "another strategy on gold: its own recipe or none"


def test_every_recipe_uses_known_facts():
    from bots.tradegenome_sentinel.context import setup_grade as G
    for cell, r in G._recipes(G.CONFIG.stat().st_mtime).items():
        assert r.get("facts") and all(f["fact"] in G.CATALOG for f in r["facts"]), cell


def test_every_live_strategy_market_has_a_grade_study():
    """THUMB RULE (owner 10 Dec 2026: "we must implement to all … for every strategy we have and every new one we deploy"):
    each live strategy × market has a grade recipe, or a dated study that says why none held (config/setup_grades.json
    `studied`), and its registry conditions carry "grade" (the page table + the drift check). Going live without one fails."""
    import json
    from bots.tradegenome_sentinel.context import setup_grade as G
    from bots.tradegenome_sentinel.strategies import tracker
    cfg = json.loads(G.CONFIG.read_text(encoding="utf-8"))
    done = set(cfg["recipes"]) | set(cfg.get("studied") or {})
    for st in tracker.registry()["strategies"]:
        for mk, ms in st["markets"].items():
            if ms.get("status") != "live":
                continue
            assert f"{st['engine']}|{mk}" in done, f"{st['id']} on {mk}: live without a grade study (doc 81 §4 step 5)"
            if st["engine"] != "rsi5232":
                assert "grade" in (st.get("conditions") or []), st["id"]
    for cell, s in (cfg.get("studied") or {}).items():
        assert s.get("day") and s.get("why"), cell


def test_fvg_buy_sell_words_are_read_as_long_short(monkeypatch, tmp_path):
    """9 Dec: an FVG BUY card showed 'Bias SHORT 3/4' as ⚪ and no liquidity lines: FVG says buy / sell."""
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.status import bias as tg_bias
    down = [{"tf": tf, "status": "closed", "label": "trending_down", "dir": "down", "volatility": "normal"} for tf in ("4H", "1H", "30M")]
    monkeypatch.setattr(tg_bias, "fetch", lambda port, timeout=None: {"status": "ready", "rows": down})
    monkeypatch.setattr(A, "setup_liquidity", lambda m, side, at, brief: {"trade": {"flow": None}, "lines": [f"side={side}"]})
    monkeypatch.setattr(A.cards, "post", lambda *a, **k: {"card": "ngfvg|1", "telegram": "sent"})
    row = A.fire(store.MARKETS["natgas"], "ngfvg", "TradeGenome · NATGAS BUY · FVG after CHoCH setup", "x", None, tmp_path,
                 card={"id": "ngfvg|1", "head": "h", "step": "PENDING", "ready": True}, ngfvg_key="1",
                 brief={"side": "buy", "name": "FVG after CHoCH", "entry": 3.385, "stop": 3.308, "target": 3.462, "dp": 3})
    assert "❌ Bias SHORT 3/4 · against the buy" in row["text"] and "side=long" in row["text"] and "🟢 BUY NATGAS" in row["text"]
    assert "━━━━━━━━━━━━\n━━━━━━━━━━━━" not in row["text"], "no empty section without a grade"


def test_silver_grade_has_its_own_facts():
    """10 Dec 2026 (owner "Ok"): EMA5 silver = 1H expansion · 4H down · below the 15M EMA200; nothing from gold."""
    from bots.tradegenome_sentinel.context import setup_grade as G
    def sn(lab4h, vol1h):
        s = snap_of({"4H": lab4h, "1H": "ranging", "30M": "ranging", "15M": "ranging"})
        return s | {"vol": {"4H": "normal", "1H": vol1h}}
    below, above = {"side": "below"}, {"side": "above"}
    a = G.grade("ema5", "xag", "short", 0, 0.3, sn("trending_down", "expansion"), {"trade": {"flow": "against"}}, below)
    assert a == {"grade": "A", "why": "1H expansion · 4H ↓ · below 15M EMA200", "facts": "3/3"}
    assert G.grade("ema5", "xag", "short", 0, 0.3, sn("trending_down", "normal"), None, above)["grade"] == "B"
    assert G.grade("ema5", "xag", "short", 0, 0.3, sn("trending_up", "compression"), None, above)["grade"] == "C"
    assert G.grade("ema5", "xag", "short", 0, 0.3, sn("trending_down", "expansion"), None, None)["why"].endswith("15M EMA200 not known")


def test_sync_fills_the_older_history_the_chart_holds():
    """Owner 28 Dec 2026 (the bias decides builder rules): a timeframe stored only from late (30M from Oct) gets its older
    runs from the chart's rows; known_ms keeps each one at the moment it was known."""
    c = Conn()
    assert br.sync(c, 7, {"30M": [row(10, "ranging")]}) == 1
    older = {"30M": [row(1, "trending_up"), row(2, "trending_up"), row(5, "ranging"), row(10, "ranging")]}
    assert br.sync(c, 7, older) == 2 and sorted(r[6] for r in c.db) == [1 * H, 5 * H, 10 * H]
    assert br.sync(c, 7, older) == 0, "idempotent"

