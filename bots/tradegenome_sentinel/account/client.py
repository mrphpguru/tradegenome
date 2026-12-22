"""CoinDCX futures account client, READ-ONLY (docs.coindcx.com, "Futures End Points").

Auth: POST with a JSON body that carries `timestamp` (epoch ms); headers X-AUTH-APIKEY and X-AUTH-SIGNATURE =
HMAC-SHA256(compact JSON body, secret).hexdigest(). The key and secret come from bots/tradegenome_sentinel/.env
(COINDCX_API_KEY / COINDCX_API_SECRET, gitignored) and never leave this process.

Only the paths in READ_ONLY can be called: positions, orders (list), trades (fill history), position transactions, and
the futures wallet details (balances; GET, doc 82).
Any other path is refused before a request is built, so this module cannot place, edit or cancel an order.
"""
from __future__ import annotations

import hashlib
import hmac
import json
import socket
import time
import urllib.error
import urllib.parse
import urllib.request


BASE = "https://api.coindcx.com"


def ipv4_only(host: str) -> None:
    """Signed calls to `host` leave over IPv4 only. The CoinDCX keys are bound to the T40's IPv4; a call that went out
    over its rotating IPv6 got HTTP 401 "Invalid credentials" (22 Dec 2026: IPv4 6/6 ok, IPv6 6/6 refused; the owner's
    gold Place was stopped by it). Other hosts resolve as before; no IPv4 answer = the normal lookup. Idempotent."""
    hosts = getattr(socket.getaddrinfo, "_ipv4_hosts", None)
    if hosts is not None:
        hosts.add(host)
        return
    real = socket.getaddrinfo

    def getaddrinfo(h, *args, **kw):
        found = real(h, *args, **kw)
        if h in wrapped._ipv4_hosts:
            v4 = [a for a in found if a[0] == socket.AF_INET]
            return v4 or found
        return found

    wrapped = getaddrinfo
    wrapped._ipv4_hosts = {host}
    socket.getaddrinfo = wrapped


ipv4_only(urllib.parse.urlsplit(BASE).hostname)
READ_ONLY = frozenset({
    "/exchange/v1/derivatives/futures/positions",
    "/exchange/v1/derivatives/futures/orders",
    "/exchange/v1/derivatives/futures/trades",
    "/exchange/v1/derivatives/futures/positions/transactions",
    "/exchange/v1/derivatives/futures/wallets",
    "/exchange/v1/derivatives/futures/wallets/transactions",
})


class AccountError(RuntimeError):
    pass


def credentials() -> tuple[str, str]:
    """The read key: TradeGenome's Connections page, else .env (account/credentials.py, docs/api-work/19)."""
    from bots.tradegenome_sentinel.account import credentials as keys  # noqa: PLC0415
    return keys.get("coindcx_read")


def sign(body: dict, secret: str) -> tuple[bytes, str]:
    payload = json.dumps(body, separators=(",", ":")).encode()
    return payload, hmac.new(secret.encode(), payload, hashlib.sha256).hexdigest()


RETRY_PAUSES = (1.0, 3.0)  # a CoinDCX 5xx / timeout is tried again after these pauses (read-only calls: safe to repeat)


def transient(e: Exception) -> bool:
    """CoinDCX's own server failing or not answering — not our keys, not our request."""
    s = str(e)
    return "not reachable" in s or any(f"HTTP {c}" in s for c in (500, 502, 503, 504, 520, 521, 522, 524))


def call(path: str, params: dict, opener=urllib.request.urlopen, creds: tuple[str, str] | None = None, method: str = "POST"):
    """One read-only signed call; a transient CoinDCX failure is retried (3 Dec 2026: intermittent HTTP 500 "Something
    went wrong. We are on it" on futures/trades stopped the whole account sync)."""
    for pause in (*RETRY_PAUSES, None):
        try:
            return _call_once(path, params, opener, creds, method)
        except AccountError as e:
            if pause is None or not transient(e):
                raise
            time.sleep(pause)


def _call_once(path: str, params: dict, opener, creds, method: str):
    if path not in READ_ONLY:
        raise AccountError(f"refused: {path} is not a read-only account endpoint")
    key, secret = creds or credentials()
    if not key or not secret:
        raise AccountError("COINDCX_API_KEY / COINDCX_API_SECRET are not set in bots/tradegenome_sentinel/.env")
    payload, sig = sign({**params, "timestamp": int(time.time() * 1000)}, secret)
    req = urllib.request.Request(BASE + path, data=payload, method=method,
                                 headers={"Content-Type": "application/json", "X-AUTH-APIKEY": key,
                                          "X-AUTH-SIGNATURE": sig, "User-Agent": "tradegenome-sentinel-account/1"})
    try:
        with opener(req, timeout=20) as r:
            return json.loads(r.read().decode("utf-8"))
    except urllib.error.HTTPError as e:  # never echo headers: they hold the key
        try:
            msg = e.read().decode("utf-8")[:300]
        except OSError:
            msg = ""
        raise AccountError(f"CoinDCX refused {path}: HTTP {e.code} {msg}") from None
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        raise AccountError(f"CoinDCX not reachable for {path}: {type(e).__name__}") from None


def pages(path: str, params: dict, size: int = 100, max_pages: int = 20, **kw) -> list:
    out = []
    for page in range(1, max_pages + 1):
        rows = call(path, {**params, "page": str(page), "size": str(size)}, **kw)
        if isinstance(rows, dict):  # some endpoints wrap the list
            rows = rows.get("data") or rows.get("trades") or []
        out += rows
        if len(rows) < size:
            break
    return out


MARGIN = ["INR", "USDT"]  # the owner's account is INR-margined (P0, 2026-10-24); USDT kept so nothing is missed


def positions(pairs: list[str] | None = None, **kw) -> list:
    return pages("/exchange/v1/derivatives/futures/positions",
                 {"margin_currency_short_name": MARGIN, **({"pairs": ",".join(pairs)} if pairs else {})}, **kw)


def wallets(**kw) -> list:
    """The futures wallets (INR, USDT): balance, locked_balance, cross_order_margin, cross_user_margin. CoinDCX serves
    this one as a GET with the same signed body (checked live on the T40, 18 Nov 2026)."""
    rows = call("/exchange/v1/derivatives/futures/wallets", {}, method="GET", **kw)
    return rows if isinstance(rows, list) else (rows or {}).get("data") or []


def wallet_transactions(page: int = 1, size: int = 100, **kw) -> list:
    """One page of the futures wallets' entries, newest first: transaction_type (credit / debit), amount, currency,
    reason (by_universal_wallet = money moved in or out, by_futures_order = what an order did), created_at (ms).
    A GET with the signed body, like wallets (checked live on the T40, 19 Nov 2026)."""
    rows = call("/exchange/v1/derivatives/futures/wallets/transactions", {"page": page, "size": size}, method="GET", **kw)
    return rows if isinstance(rows, list) else (rows or {}).get("data") or []


def position_transactions(page: int = 1, size: int = 100, **kw) -> list:
    """One page of every position's fills and funding payments, newest first, both wallets: stage, amount (realized
    P&L, or the funding), fee_amount, margin_currency_short_name, pair, position_id, fill_id, created_at (ms). A POST;
    checked live on the T40 19 Nov 2026 (Σ amount − fee_amount = the wallet's by_futures_order entries)."""
    rows = call("/exchange/v1/derivatives/futures/positions/transactions",
                {"stage": "all", "page": str(page), "size": str(size), "margin_currency_short_name": MARGIN}, **kw)
    return rows if isinstance(rows, list) else (rows or {}).get("data") or []


def orders(status: str = "open,partially_filled,untriggered", **kw) -> list:
    return pages("/exchange/v1/derivatives/futures/orders", {"status": status, "margin_currency_short_name": MARGIN}, **kw)


RATES = BASE + "/api/v1/derivatives/futures/data/conversions"  # public market data: no key, nothing signed


def inr_rate(opener=urllib.request.urlopen) -> str:
    """CoinDCX's USDT → INR conversion for INR-margined futures (USDTINR conversion_price, e.g. "102.0")."""
    req = urllib.request.Request(RATES, headers={"User-Agent": "tradegenome-sentinel-account/1"})
    try:
        with opener(req, timeout=20) as r:
            rows = json.loads(r.read().decode("utf-8"))
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        raise AccountError(f"CoinDCX conversion rate not reachable: {type(e).__name__}") from None
    for row in rows if isinstance(rows, list) else []:
        if row.get("symbol") == "USDTINR" and row.get("conversion_price"):
            return str(row["conversion_price"])
    raise AccountError("CoinDCX conversion rate: no USDTINR row")


PRICES = "https://public.coindcx.com/market_data/v3/current_prices/futures/rt"  # public market data: no key
ORDERBOOK = "https://public.coindcx.com/market_data/v3/orderbook/{pair}-futures/{depth}"  # public market data: no key


def prices(opener=urllib.request.urlopen) -> dict:
    """Live futures prices per pair: {"B-NATGAS_USDT": {"last": "3.073", "mark": "3.0734"}}. The positions API's
    mark_price is a snapshot that can be a day old, so open P&L uses these (CoinDCX's app shows P&L at the last price)."""
    req = urllib.request.Request(PRICES, headers={"User-Agent": "tradegenome-sentinel-account/1"})
    try:
        with opener(req, timeout=20) as r:
            data = json.loads(r.read().decode("utf-8"))
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        raise AccountError(f"CoinDCX prices not reachable: {type(e).__name__}") from None
    rows = data.get("prices") if isinstance(data, dict) else None
    if not isinstance(rows, dict):
        raise AccountError("CoinDCX prices: unexpected reply")
    return {p: {"last": None if v.get("ls") is None else str(v["ls"]), "mark": None if v.get("mp") is None else str(v["mp"])}
            for p, v in rows.items() if isinstance(v, dict)}


def trades(pair: str, from_date: str, to_date: str, **kw) -> list:
    return pages("/exchange/v1/derivatives/futures/trades",
                 {"pair": pair, "from_date": from_date, "to_date": to_date, "margin_currency_short_name": MARGIN}, **kw)


INSTRUMENT = BASE + "/exchange/v1/derivatives/futures/data/instrument"  # public: no key, nothing signed
_RULES: dict = {}


def instrument_rules(pair: str, wallet: str, opener=urllib.request.urlopen) -> dict:
    """CoinDCX's public futures lot rules for a pair in a wallet (quantity_increment, min_quantity, max_quantity,
    min_notional, price_increment), cached 6 h; {"error": …} when not readable (the sizing then says so)."""
    import urllib.parse  # noqa: PLC0415
    key = (pair, wallet)
    hit = _RULES.get(key)
    if hit and time.time() - hit[0] < 6 * 3600:
        return hit[1]
    url = INSTRUMENT + "?" + urllib.parse.urlencode({"pair": pair, "margin_currency_short_name": wallet})
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0", "Accept": "application/json"})
        with opener(req, timeout=8) as r:
            i = (json.loads(r.read().decode("utf-8")) or {}).get("instrument") or {}
        out = {k: i.get(k) for k in ("quantity_increment", "min_quantity", "max_quantity", "min_notional", "price_increment")}
    except Exception as e:  # noqa: BLE001 - the calculator then says the rules are unknown
        return {"error": type(e).__name__}
    _RULES[key] = (time.time(), out)
    return out
