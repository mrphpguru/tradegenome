"""Session analysis for every strategy (doc 76, owner 13-11-2026: "when we add any strategy we will follow the same:
backtest, paper, live, all will have session analysis comparison, so that we can avoid sessions that are not good for
an instrument").

One table per strategy × market, from the one session catalog (config/sessions.json, doc 75): the market's own session
set (world for CoinDCX markets; NSE / MCX their fixed sessions). Four columns, the same for every strategy:

  backtest   the baseline's trades (a rule with its own time window uses its all-session baseline, past_all)
  paper      the engine's trades on recorded candles after the backtest ends (all sessions)
  live       paper trades since the strategy went live on the market
  real       your journal trades on the market (any strategy tag), by the session they opened in

A trade belongs to the session of its entry. Each cell: trades, wins, win %, total R and average R where the risk is
known, and money. Flags describe and never act: "weak" = at least WEAK_MIN backtest trades with a negative total R;
"weak, confirmed" = also negative in paper or live. Dropping a session is the owner's decision, made as a new version.
Read-only.
"""
from __future__ import annotations

from decimal import Decimal

from bots.tradegenome_sentinel import session_catalog as sc

WEAK_MIN = 20
CONFIRM_MIN = 5


def _r(t: dict) -> Decimal | None:
    if t.get("r") is not None:
        return Decimal(str(t["r"]))
    if t.get("net_pts") is not None and t.get("risk_pts"):
        risk = Decimal(str(t["risk_pts"]))
        return Decimal(str(t["net_pts"])) / risk if risk else None
    return None


def cell(trades: list[dict], lots=None) -> dict:
    """trades: closed rule trades {status win|loss, net_pts, risk_pts | r, net_usd?}."""
    n = len(trades)
    if not n:
        return {"trades": 0}
    rs = [r for r in (_r(t) for t in trades) if r is not None]
    usd = [Decimal(str(t["net_usd"])) for t in trades if t.get("net_usd") is not None]
    if not usd and lots is not None:
        usd = [Decimal(str(t["net_pts"])) * Decimal(str(lots)) for t in trades if t.get("net_pts") is not None]
    won = sum(t.get("status") == "win" for t in trades)
    return {"trades": n, "won": won, "win_pct": round(100 * won / n, 1),
            "total_r": float(round(sum(rs, Decimal(0)), 2)) if rs else None,
            "avg_r": float(round(sum(rs, Decimal(0)) / len(rs), 3)) if rs else None,
            "net_usd": float(round(sum(usd, Decimal(0)), 2)) if usd else None}


def real_cell(trades: list[dict]) -> dict:
    """Journal trades: {realized_pnl, currency, status}."""
    done = [t for t in trades if t.get("status") == "closed" and t.get("realized_pnl") is not None]
    if not trades:
        return {"trades": 0}
    pnl = sum(Decimal(str(t["realized_pnl"])) for t in done)
    won = sum(Decimal(str(t["realized_pnl"])) > 0 for t in done)
    return {"trades": len(trades), "closed": len(done), "won": won, "win_pct": round(100 * won / len(done), 1) if done else None,
            "pnl": float(round(pnl, 2)), "currency": sorted({t.get("currency") or "USDT" for t in done})}


def table(market: str, backtest: list[dict], paper: list[dict], live: list[dict], real: list[dict] | None, lots=None) -> dict:
    """The session table of one strategy × market (doc 76)."""
    by = lambda ts, key: {sid: [t for t in ts if t.get(key) and sc.session_of(int(t[key]), market) == sid] for sid in sc.order(market)}  # noqa: E731
    bt, pp, lv = by(backtest, "entry_ms"), by(paper, "entry_ms"), by(live, "entry_ms")
    rl = by(real or [], "opened_ms")
    rows = []
    for sid in sc.order(market):
        b, p, v = cell(bt[sid], lots), cell(pp[sid], lots), cell(lv[sid], lots)
        flag = None
        if b["trades"] >= WEAK_MIN and (b.get("total_r") or 0) < 0:
            confirmed = any(x["trades"] >= CONFIRM_MIN and (x.get("total_r") or 0) < 0 for x in (p, v))
            flag = "weak, confirmed" if confirmed else "weak"
        rows.append({"session": sid, "label": sc.label(sid), "name": sc.label(sid, short=False), "backtest": b, "paper": p,
                     "live": v, "real": real_cell(rl[sid]) if real is not None else None, "flag": flag})
    return {"version": sc.catalog()["version"], "set": sc.set_of(market), "rows": rows,
            "rule": f"weak = at least {WEAK_MIN} backtest trades with a negative total R; confirmed = also negative in paper "
                    f"or live (at least {CONFIRM_MIN} trades). A trade counts in the session of its entry."}
