"""Kotak Neo session manager — wraps the official neo_api_client SDK.

Single-tenant: holds ONE authenticated client in memory (one Kotak account).
Kotak's raw field names are quirky and version-dependent, so all normalization
into our stable JSON contract happens HERE — Laravel never sees raw SDK fields.
"""
from __future__ import annotations

import logging
import threading
import time
from datetime import datetime, timezone
from typing import Any

import pyotp

from config import config

logger = logging.getLogger("kotak-sidecar")

try:
    from neo_api_client import NeoAPI
except Exception as exc:  # pragma: no cover - import guard for first-run clarity
    NeoAPI = None
    logger.warning("neo_api_client not importable yet: %s", exc)


class _State:
    client: Any = None
    since: datetime | None = None


_state = _State()


# --------------------------------------------------------------------------- #
# Session                                                                      #
# --------------------------------------------------------------------------- #

def _make_client() -> Any:
    import inspect

    if NeoAPI is None:
        raise RuntimeError("neo_api_client is not installed in this venv.")

    candidate = dict(
        consumer_key=config.CONSUMER_KEY,
        consumer_secret=config.CONSUMER_SECRET,
        environment=config.ENVIRONMENT,
        access_token=None,
        neo_fin_key=config.NEO_FIN_KEY,
    )
    params = inspect.signature(NeoAPI.__init__).parameters
    accepted = {k: v for k, v in candidate.items() if k in params}
    return NeoAPI(**accepted)


def login(totp_override: str | None = None) -> dict:
    code = totp_override
    if not code and config.TOTP_SECRET:
        code = pyotp.TOTP(config.TOTP_SECRET).now()
    if not code:
        raise ValueError("TOTP code required: pass `totp`, or set KOTAK_TOTP_SECRET for hands-off login.")

    client = _make_client()
    # Documented v2 flow: TOTP login, then MPIN validation.
    client.totp_login(mobile_number=config.MOBILE, ucc=config.UCC, totp=code)
    client.totp_validate(mpin=config.MPIN)

    _state.client = client
    _state.since = datetime.now(timezone.utc)
    return status()


def logout() -> None:
    _state.client = None
    _state.since = None


def status() -> dict:
    return {
        "connected": _state.client is not None,
        "since": _state.since.isoformat() if _state.since else None,
    }


_pace_lock = threading.Lock()
_pace_last = [0.0]


def _pace() -> None:
    """Every Kotak call waits its turn: at most config.MAX_CALLS_PER_SECOND, across all the sidecar's request threads
    (FastAPI serves requests in parallel; several capture runs call at once). Kotak answered "too many request
    received" when they burst together (23 Nov, doc 17)."""
    gap = 1.0 / max(config.MAX_CALLS_PER_SECOND, 0.1)
    with _pace_lock:
        wait = _pace_last[0] + gap - time.monotonic()
        if wait > 0:
            time.sleep(wait)
        _pace_last[0] = time.monotonic()


def _client() -> Any:
    if _state.client is None:
        raise RuntimeError("Not connected — call /session/login first.")
    _pace()
    return _state.client


# --------------------------------------------------------------------------- #
# Data                                                                         #
# --------------------------------------------------------------------------- #

def positions(raw: bool = False) -> list[dict]:
    data = _extract_list(_client().positions())
    if raw:
        return data
    return [_normalize_position(p) for p in data]


def tradebook(raw: bool = False) -> list[dict]:
    data = _extract_list(_client().trade_report())
    return data if raw else [_normalize_trade(t) for t in data]


def orderbook() -> list[dict]:
    return _extract_list(_client().order_report())


def holdings() -> list[dict]:
    return _extract_list(_client().holdings())


def scrip_master_paths() -> dict:
    """Per-segment scrip-master CSV download URLs (+ baseFolder). Kotak tokens differ
    from other brokers', so this is the source for instrument_master rows with
    source='kotak'. Laravel downloads + parses the CSVs itself."""
    return _client().scrip_master()


def quotes(instruments: list[dict], quote_type: str | None = None, raw: bool = False) -> list[dict]:
    """Live/last-traded quotes for a list of {exchange_segment, instrument_token}.

    quote_type: ltp | ohlc | depth | circuit_limits | all (default all).
    NOT `market_depth` — the SDK docstring lists it but the REST endpoint rejects it with
    "getQuote -> Invalid type". Verified live 2026-08-07 against NIFTY/BANKNIFTY/SENSEX option
    tokens; `depth` is the accepted spelling.

    Normalized to a stable contract; raises on the API's fault envelope. `raw` returns the
    untouched SDK payload, for discovering field names this normalizer does not yet map.
    """
    resp = _client().quotes(instrument_tokens=instruments, quote_type=quote_type or "all")
    if not isinstance(resp, list):
        fault = resp.get("fault") if isinstance(resp, dict) else None
        raise RuntimeError((fault or {}).get("description") or f"quotes error: {resp}")
    return resp if raw else [_normalize_quote(q) for q in resp]


def _normalize_quote(q: dict) -> dict:
    ohlc = q.get("ohlc") or {}
    return {
        "token": str(q.get("exchange_token", "")),
        "symbol": q.get("display_symbol", ""),
        "exchange": q.get("exchange", ""),
        "ltp": _num(q.get("ltp")),
        "change": _num(q.get("change")),
        "pct_change": _num(q.get("per_change")),
        "open": _num(ohlc.get("open")),
        "high": _num(ohlc.get("high")),
        "low": _num(ohlc.get("low")),
        "close": _num(ohlc.get("close")),
        "volume": _num(q.get("last_volume")),
        "oi": _num(q.get("open_int")),
        "updated_at": q.get("lstup_time"),
        # Executable prices. These have been arriving in every `all` response all along and were
        # dropped here — the reason 100% of Kotak captures stored no depth. Verified live
        # 2026-08-07 on NIFTY/BANKNIFTY/SENSEX option tokens; costs no extra request.
        "depth": _depth(q.get("depth")),
        # Kotak names the circuit band by price RANGE rather than by circuit.
        "lower_circuit": _num(q.get("low_price_range")),
        "upper_circuit": _num(q.get("high_price_range")),
        "total_buy_qty": _num(q.get("total_buy")),
        "total_sell_qty": _num(q.get("total_sell")),
    }


def _depth(depth: Any) -> dict | None:
    """Best-5 book, numbers coerced from Kotak's strings into the shared contract.

    Kotak pads both sides to five levels with price "0.0000" rows. They are passed through as-is
    rather than filtered: an empty level is a fact about the book, and every consumer already has
    to distinguish a real price from padding. Returning None for a genuinely absent book keeps
    "not reported" distinct from "nothing resting".
    """
    if not isinstance(depth, dict):
        return None

    def side(rows: Any) -> list[dict]:
        if not isinstance(rows, list):
            return []
        return [
            {
                "price": _num(r.get("price")),
                "quantity": int(_num(r.get("quantity")) or 0),
                "orders": int(_num(r.get("orders")) or 0),
            }
            for r in rows
            if isinstance(r, dict)
        ]

    buy, sell = side(depth.get("buy")), side(depth.get("sell"))

    return {"buy": buy, "sell": sell} if (buy or sell) else None


# --------------------------------------------------------------------------- #
# Normalization (Kotak raw → stable contract)                                  #
# --------------------------------------------------------------------------- #

def _extract_list(resp: Any) -> list[dict]:
    if isinstance(resp, list):
        return resp
    if isinstance(resp, dict):
        for key in ("data", "Success", "result", "stat_data"):
            value = resp.get(key)
            if isinstance(value, list):
                return value
    return []


def _pick(row: dict, *keys: str, default: Any = None) -> Any:
    for key in keys:
        if key in row and row[key] not in (None, "", "-"):
            return row[key]
    return default


def _num(value: Any) -> float:
    try:
        return float(str(value).replace(",", ""))
    except (TypeError, ValueError):
        return 0.0


def _normalize_position(row: dict) -> dict:
    # Filled quantities (fall back to plain buy/sell qty across SDK versions).
    buy_qty = int(_num(_pick(row, "flBuyQty", "buyQty", "fillBuyQuantity", default=0)))
    sell_qty = int(_num(_pick(row, "flSellQty", "sellQty", "fillSellQuantity", default=0)))
    buy_amt = _num(_pick(row, "buyAmt", "buyAmount", default=0))
    sell_amt = _num(_pick(row, "sellAmt", "sellAmount", default=0))

    opt_raw = str(_pick(row, "optTp", "optionType", default="") or "").upper()
    opt_type = {"CE": "CALL", "PE": "PUT"}.get(opt_raw)

    return {
        "symbol": str(_pick(row, "trdSym", "tradingSymbol", "sym", default="")),
        "underlying": _pick(row, "sym", "symbolName"),
        "strike": _strike(_pick(row, "stkPrc", "strikePrice")),
        "opt_type": opt_type,
        "expiry": _expiry(_pick(row, "expDt", "expiryDate")),
        "exchange": _exchange(str(_pick(row, "exSeg", "exchangeSegment", default=""))),
        "product": str(_pick(row, "prod", "product", default="")),
        "buy_qty": buy_qty,
        "buy_avg": _fmt(buy_amt / buy_qty if buy_qty else 0.0),
        "sell_qty": sell_qty,
        "sell_avg": _fmt(sell_amt / sell_qty if sell_qty else 0.0),
        # Closed-position realised P&L = proceeds − cost (symmetric for long/short).
        "realized_pnl": _fmt(sell_amt - buy_amt),
        "net_qty": buy_qty - sell_qty,
    }


def _normalize_trade(row: dict) -> dict:
    return {
        "symbol": str(_pick(row, "trdSym", "tradingSymbol", "sym", default="")),
        "exchange": _exchange(str(_pick(row, "exSeg", "exchangeSegment", default=""))),
        "side": str(_pick(row, "trnsTp", "transactionType", default="")).upper(),
        "quantity": int(_num(_pick(row, "fldQty", "quantity", default=0))),
        "price": _fmt(_num(_pick(row, "avgPrc", "price", default=0))),
        "order_id": str(_pick(row, "nOrdNo", "orderId", default="")),
        # Trade Book has no dedicated trade/fill id; exOrdId (exchange order id) is the
        # closest unique handle per the API docs. trId/tradeId/fillId kept for SDK variants.
        "trade_id": str(_pick(row, "trId", "tradeId", "fillId", "exOrdId", default="")),
        # Docs: exTm = execution datetime ("07-Oct-2022 13:04:14"), flDt = date only.
        "time": _pick(row, "exTm", "flTm", "fillTime", "orderTime", "flDt"),
    }


def _strike(value: Any) -> int | None:
    if value in (None, "", "-"):
        return None
    try:
        # Kotak sometimes scales strikes ×100.
        n = _num(value)
        return int(n / 100) if n >= 100000 else int(n)
    except (TypeError, ValueError):
        return None


def _expiry(value: Any) -> str | None:
    if value in (None, "", "-"):
        return None
    raw = str(value)
    for fmt in ("%d-%b-%Y", "%d%b%Y", "%Y-%m-%d", "%d-%m-%Y", "%d/%m/%Y"):
        try:
            return datetime.strptime(raw, fmt).strftime("%Y-%m-%d")
        except ValueError:
            continue
    # Epoch fallback (seconds).
    try:
        return datetime.fromtimestamp(int(raw), tz=timezone.utc).strftime("%Y-%m-%d")
    except (TypeError, ValueError, OSError):
        return None


def _exchange(seg: str) -> str:
    seg = seg.lower()
    if seg.startswith("mcx") or seg.startswith("ncx"):
        return "MCX"
    if seg.startswith("bse") or seg.startswith("bfo"):
        return "BSE"
    return "NSE"


def _fmt(value: float) -> str:
    return f"{value:.2f}"
