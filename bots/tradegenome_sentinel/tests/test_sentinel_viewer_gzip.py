"""The viewer compresses what it sends when the browser accepts it, so a phone is not held up by the live view's size."""
import gzip
import threading
import urllib.request
from http.server import ThreadingHTTPServer

from bots.tradegenome_sentinel.viewer import server


def fetch(port, path, accept=None):
    req = urllib.request.Request(f"http://127.0.0.1:{port}{path}")
    req.add_header("Accept-Encoding", accept or "identity")
    with urllib.request.urlopen(req) as r:
        return r.read(), r.headers


def test_gzip_only_when_accepted_and_big_enough(monkeypatch):
    httpd = ThreadingHTTPServer(("127.0.0.1", 0), server.Handler)
    threading.Thread(target=httpd.serve_forever, daemon=True).start()
    try:
        port = httpd.server_address[1]
        plain, h = fetch(port, "/")
        assert h["Content-Encoding"] is None and len(plain) == int(h["Content-Length"]) and plain.startswith(b"<!")

        zipped, h = fetch(port, "/", "gzip, deflate, br")
        assert h["Content-Encoding"] == "gzip" and h["Vary"] == "Accept-Encoding"
        assert len(zipped) == int(h["Content-Length"]) < len(plain) / 2 and gzip.decompress(zipped) == plain

        monkeypatch.setattr(server, "GZIP_MIN_BYTES", len(plain) + 1)
        small, h = fetch(port, "/", "gzip")
        assert h["Content-Encoding"] is None and small == plain
    finally:
        httpd.shutdown()
        httpd.server_close()
