"""CoinDCX account client (36_COINDCX_ACCOUNT_SYNC.md): read-only paths only, the documented signature, the key never
in an error. Fake opener; no network."""
import hashlib
import hmac
import io
import json
import urllib.error

import pytest

from bots.tradegenome_sentinel.account import client

CREDS = ("KEY123", "SECRET456")


class Opener:
    def __init__(self, body):
        self.body, self.reqs = body, []

    def __call__(self, req, timeout=None):
        self.reqs.append(req)
        return io.BytesIO(json.dumps(self.body).encode())


def test_only_read_only_endpoints_can_be_called():
    for path in ("/exchange/v1/derivatives/futures/orders/create", "/exchange/v1/derivatives/futures/orders/cancel",
                 "/exchange/v1/derivatives/futures/positions/exit", "/exchange/v1/orders/create"):
        with pytest.raises(client.AccountError, match="refused"):
            client.call(path, {}, opener=Opener([]), creds=CREDS)
    assert all("create" not in p and "cancel" not in p and "exit" not in p and "edit" not in p for p in client.READ_ONLY)


def test_the_request_is_signed_as_documented():
    op = Opener([{"price": 4123, "quantity": 0.5}])
    out = client.call("/exchange/v1/derivatives/futures/trades", {"pair": "B-XAU_USDT"}, opener=op, creds=CREDS)
    assert out == [{"price": 4123, "quantity": 0.5}]
    req = op.reqs[0]
    body = req.data
    assert json.loads(body)["pair"] == "B-XAU_USDT" and isinstance(json.loads(body)["timestamp"], int)
    assert b" " not in body  # compact JSON is what gets signed
    assert req.get_header("X-auth-apikey") == "KEY123"
    assert req.get_header("X-auth-signature") == hmac.new(b"SECRET456", body, hashlib.sha256).hexdigest()
    assert req.get_method() == "POST" and req.full_url == "https://api.coindcx.com/exchange/v1/derivatives/futures/trades"


def test_no_key_and_refusals_never_echo_the_key():
    with pytest.raises(client.AccountError, match="not set"):
        client.call("/exchange/v1/derivatives/futures/positions", {}, opener=Opener([]), creds=("", ""))

    def refuse(req, timeout=None):
        raise urllib.error.HTTPError(req.full_url, 401, "Unauthorized", req.headers, io.BytesIO(b'{"message":"invalid"}'))
    with pytest.raises(client.AccountError) as e:
        client.call("/exchange/v1/derivatives/futures/positions", {}, opener=refuse, creds=CREDS)
    assert "401" in str(e.value) and "KEY123" not in str(e.value) and "SECRET456" not in str(e.value)


def test_pages_until_a_short_page():
    calls = []

    def op(req, timeout=None):
        page = int(json.loads(req.data)["page"])
        calls.append(page)
        return io.BytesIO(json.dumps([{"i": page}] * (2 if page < 3 else 1)).encode())
    rows = client.pages("/exchange/v1/derivatives/futures/trades", {}, size=2, opener=op, creds=CREDS)
    assert calls == [1, 2, 3] and len(rows) == 5
