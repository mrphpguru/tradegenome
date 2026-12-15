"""The monthly charges check (options/charges_watch.py): parse Zerodha's tables, find changes, add dated versions."""
from __future__ import annotations

import json

from bots.tradegenome_sentinel.options import charges, charges_watch as cw


def page(fo_txn: str = "NSE: 0.00183% | BSE: 0") -> str:
    row = lambda name, *cells: "<tr><td>" + name + "</td>" + "".join(f"<td>{c}</td>" for c in cells) + "</tr>"  # noqa: E731
    eq = ("<table><tr><th></th><th>Equity delivery</th><th>Equity intraday</th><th>F&amp;O - Futures</th><th>F&amp;O - Options</th></tr>"
          + row("Brokerage", "Zero", "0.03% or Rs. 20", "0.03% or Rs. 20", "Flat Rs. 20")
          + row("STT/CTT", "0.1% on buy &amp; sell", "0.025% on the sell side", "0.02% on the sell side", "0.1% on sell side")
          + row("Transaction charges", "NSE: 0.00307% BSE: 0.00375%", "NSE: 0.00307% BSE: 0.00375%", fo_txn, "NSE: 0.03553% BSE: 0.0325%")
          + row("GST", "18% on (brokerage + SEBI + transaction)", "18%", "18%", "18%")
          + row("SEBI charges", "₹10 / crore", "₹10 / crore", "₹10 / crore", "₹10 / crore")
          + row("Stamp charges", "0.015% or ₹1500 / crore on buy side", "0.003%", "0.002%", "0.003%") + "</table>")
    com = ("<table><tr><th></th><th>Commodity futures</th><th>Commodity options</th></tr>"
           + row("STT/CTT", "0.01% on sell side (Non-Agri)", "0.05% on sell side")
           + row("Transaction charges", "MCX: 0.0021% NSE: 0.0001%", "MCX: 0.0418% NSE: 0.001%")
           + row("GST", "18%", "18%")
           + row("SEBI charges", "Agri: ₹1 / crore Non-agri: ₹10 / crore", "₹10 / crore")
           + row("Stamp charges", "0.002%", "0.003%") + "</table>")
    return "<html>" + eq + com + "</html>"


def test_parse_reads_every_rate():
    f = cw.parse(page())
    assert f["nse_index_future"]["exchange_txn_pct"] == 0.00183 and f["bse_index_future"]["exchange_txn_pct"] == 0.0
    assert f["nse_equity_delivery"]["stt_buy_pct"] == 0.1 and f["nse_equity_intraday"]["stt_buy_pct"] == 0.0
    assert f["mcx_future"]["sebi_pct"] == 0.0001 and f["mcx_option"]["stt_sell_pct"] == 0.05


def test_unreadable_page_changes_nothing_and_asks_for_a_check(tmp_path):
    said = []
    out = cw.run(page="<html>new design</html>", path=tmp_path / "a.json", tell=said.append)
    assert out["ok"] is False and "manual check" in said[0] and not (tmp_path / "a.json").exists()


def test_a_changed_rate_adds_a_dated_version_and_says_old_to_new(tmp_path, monkeypatch):
    monkeypatch.setattr(charges, "AUTO", tmp_path / "auto.json")
    base = {s: {f: float(charges.segment(s).get(f, 0)) for f in cw.FIELDS} for s in cw.parse(page())}
    monkeypatch.setattr(cw, "parse", lambda p: {**base, "nse_index_future": {**base["nse_index_future"], "exchange_txn_pct": 0.002}})
    said = []
    out = cw.run(page="x", today="2027-01-01", tell=said.append)
    assert out["applied"] == ["nse_index_future-zerodha-auto-2027-01-01"]
    assert "0.00183 % → 0.002 %" in said[0]
    assert charges.segment("nse_index_future")["exchange_txn_pct"] == 0.002
    assert charges.segment("nse_index_future", day="2026-12-31")["exchange_txn_pct"] == 0.00183  # old trades keep old rates
    assert json.loads((tmp_path / "auto.json").read_text())["segments"]["nse_index_future"][0]["from"] == "2027-01-01"
    said.clear()
    assert cw.run(page="x", tell=said.append)["changed"] == [] and said == []  # next month: nothing changed, no message
