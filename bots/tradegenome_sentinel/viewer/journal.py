"""The trader's journal trades for the viewer (33_JOURNAL_TRADE_REVIEW.md). Read-only: SELECT statements only, never
written, never fed to a rule, a fact or a backtest.

Shown: executions of the owner's journal account (carol, id 14 — owner decision 2026-10-21, replacing alice; override with
SENTINEL_JOURNAL_USER_ID in bots/tradegenome_sentinel/.env) whose symbol is this viewer's market and whose times are
verified UTC (time_basis = 'utc'; legacy rows have an unverified basis — timestamp audit — and are not drawn). Symbols
are compared with every non-alphanumeric character removed and a leading "B-" pair prefix dropped, as the portal's
SentinelLink does, so XAUUSDT, XAU-USDT and B-XAU_USDT are the same market.
"""
from __future__ import annotations

import json
import re
import urllib.error
import urllib.request
from datetime import datetime, timezone
from decimal import Decimal

from bots.tradegenome_sentinel.store import db

UTC = timezone.utc
DEFAULT_USER_ID = 14  # carol@tradegenome.test: the owner's journal account (owner decision 2026-10-21, replacing alice)
SYMBOLS = {"xau": ("XAUUSDT",), "natgas": ("NATGASUSDT",), "xag": ("XAGUSDT",), "cl": ("CLUSDT",), "btc": ("BTCUSDT",),
           "eth": ("ETHUSDT",)}
EXECUTIONS = "/admin/executions"  # the portal's execution routes (routes/web.php, admin prefix)


def key(symbol: str) -> str:
    k = re.sub(r"[^A-Za-z0-9]", "", symbol or "").upper()
    return k[1:] if (symbol or "").upper().startswith("B-") else k


def user_id() -> int:
    v = db._read_env(db.SENTINEL_ENV).get("SENTINEL_JOURNAL_USER_ID")
    return int(v) if v and v.isdigit() else DEFAULT_USER_ID


def portal_url() -> str:
    return (db._read_env(db.LARAVEL_ENV).get("APP_URL") or "http://tradegenome.test").rstrip("/")


def _ms(v) -> int | None:
    if v is None:
        return None
    if isinstance(v, str):
        v = datetime.fromisoformat(v)
    return int(v.replace(tzinfo=UTC).timestamp() * 1000)  # stored naive; time_basis = utc guarantees UTC


def _s(v) -> str | None:
    return None if v is None else format(Decimal(str(v)).normalize(), "f")


EXEC_COLS = ("e.id, e.symbol, e.market, e.direction, e.currency, e.status, e.execution_environment, e.planned_quantity, "
             "e.planned_entry, e.planned_stop, e.planned_target, e.realized_pnl, e.realized_r, e.planned_at, e.opened_at, "
             "e.closed_at, e.plan_recorded, s.name, e.imported_from, e.dedup_key, e.opened_by")


def _trade(row: tuple, legs: list[tuple]) -> dict:
    """`imported_from` 'coindcx_futures' = synced from the CoinDCX account (36_COINDCX_ACCOUNT_SYNC.md P2); each leg's
    `order_id` is the broker order, so the page draws a CoinDCX fill once (as the journal fill) and not twice."""
    (eid, symbol, market, direction, currency, status, env, pq, pe, ps, pt, pnl, r, planned, opened, closed, recorded,
     strategy, imported, key, opened_by) = row
    return {"id": eid, "symbol": symbol, "market": market, "direction": direction, "currency": currency or "INR",
            "status": status, "environment": env, "strategy": strategy, "planned_quantity": _s(pq), "planned_entry": _s(pe),
            "stop": _s(ps), "target": _s(pt), "realized_pnl": _s(pnl), "realized_r": _s(r), "planned_ms": _ms(planned),
            "opened_ms": _ms(opened), "closed_ms": _ms(closed), "plan_recorded": recorded, "imported_from": imported,
            "key": key, "opened_by": opened_by,  # null = by hand · one_click · auto (doc 101 §3)
            "legs": [{"kind": k, "side": side, "quantity": _s(q), "price": _s(p), "fees": _s(f), "fees_pending": bool(pend),
                      "at_ms": _ms(at), "order_id": oid} for k, side, q, p, f, pend, at, oid in legs],
            "journal_url": f"{portal_url()}{EXECUTIONS}/{eid}", "review_url": f"{portal_url()}{EXECUTIONS}/{eid}/review"}


def _rows(where: str, args: tuple, profile_key: str, connect=db.connect) -> list[dict]:
    conn = connect()
    try:
        with conn.cursor() as cur:
            cur.execute(f"SELECT {EXEC_COLS} FROM strategy_executions e JOIN strategy_versions v ON v.id = e.strategy_version_id "
                        f"JOIN strategies s ON s.id = v.strategy_id WHERE e.user_id = %s AND e.time_basis = 'utc' "
                        f"AND e.status IN ('open', 'closed') AND {where} ORDER BY e.opened_at", (user_id(), *args))
            rows = [r for r in cur.fetchall() if key(r[1]) in SYMBOLS.get(profile_key, ())]
            out = []
            for r in rows:
                cur.execute("SELECT kind, side, quantity, price, fees, fees_pending, executed_at, broker_order_id FROM trade_legs "
                            "WHERE strategy_execution_id = %s ORDER BY executed_at, id", (r[0],))
                out.append(_trade(r, list(cur.fetchall())))
        return out
    finally:
        conn.close()


def trades_between(profile_key: str, start: datetime, end: datetime, connect=db.connect) -> list[dict]:
    """Trades open at any moment of [start, end) (UTC)."""
    fmt = "%Y-%m-%d %H:%M:%S"
    return _rows("e.opened_at < %s AND (e.closed_at IS NULL OR e.closed_at >= %s)",
                 (end.astimezone(UTC).strftime(fmt), start.astimezone(UTC).strftime(fmt)), profile_key, connect)


def trade(profile_key: str, execution_id: int, connect=db.connect) -> dict | None:
    rows = _rows("e.id = %s", (execution_id,), profile_key, connect)
    return rows[0] if rows else None


def ticket_key() -> str:
    return db._read_env(db.SENTINEL_ENV).get("SENTINEL_JOURNAL_KEY", "")


def ticket(method: str, path: str, body: dict | None = None, opener=urllib.request.urlopen) -> tuple[int, dict]:
    """The trade ticket, forwarded server-side to the journal (routes internal/sentinel/*) with the shared key from
    bots/tradegenome_sentinel/.env — the key never reaches the browser. Returns (HTTP status, JSON body)."""
    key = ticket_key()
    if not key:
        return 503, {"message": "the trade ticket is off: SENTINEL_JOURNAL_KEY is not set in bots/tradegenome_sentinel/.env"}
    req = urllib.request.Request(f"{portal_url()}/internal/sentinel/{path}", method=method,
                                 data=None if body is None else json.dumps(body).encode(),
                                 headers={"X-Sentinel-Key": key, "Accept": "application/json", "Content-Type": "application/json"})
    try:
        with opener(req, timeout=15) as r:
            return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try:
            out = json.loads(e.read().decode() or "{}")
        except ValueError:
            out = {}
        return e.code, {"message": out.get("message") or f"journal refused: HTTP {e.code}", "errors": out.get("errors")}
    except (urllib.error.URLError, TimeoutError) as e:
        return 502, {"message": f"journal not reachable: {e}"}


def meta(profile_key: str) -> dict:
    return {"portal": portal_url(), "log_url": f"{portal_url()}{EXECUTIONS}/log", "symbol": SYMBOLS.get(profile_key, (None,))[0], "user_id": user_id(),
            "ticket": bool(ticket_key()),
            "rule": "read-only; only trades with verified UTC times (time_basis = utc) are drawn"}
