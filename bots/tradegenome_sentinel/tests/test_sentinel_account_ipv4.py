"""CoinDCX signed calls go out over IPv4 only (22 Dec 2026: the keys are bound to the T40's IPv4; IPv6 = HTTP 401)."""
import socket

from bots.tradegenome_sentinel.account import client


def test_the_coindcx_api_host_resolves_to_ipv4_only(monkeypatch):
    v4 = (socket.AF_INET, socket.SOCK_STREAM, 6, "", ("104.18.12.22", 443))
    v6 = (socket.AF_INET6, socket.SOCK_STREAM, 6, "", ("2606:4700::1", 443, 0, 0))
    host = client.urllib.parse.urlsplit(client.BASE).hostname
    real = socket.getaddrinfo
    inner = lambda h, *a, **k: [v6, v4]  # noqa: E731
    monkeypatch.setattr(socket, "getaddrinfo", inner)
    client.ipv4_only(host)
    try:
        assert socket.getaddrinfo(host, 443) == [v4]
        assert socket.getaddrinfo("example.org", 443) == [v6, v4]  # other hosts untouched
        client.ipv4_only(host)  # a second install keeps one wrapper
        assert socket.getaddrinfo(host, 443) == [v4]
    finally:
        socket.getaddrinfo = real


def test_a_host_with_no_ipv4_still_resolves(monkeypatch):
    v6 = (socket.AF_INET6, socket.SOCK_STREAM, 6, "", ("2606:4700::1", 443, 0, 0))
    real = socket.getaddrinfo
    monkeypatch.setattr(socket, "getaddrinfo", lambda h, *a, **k: [v6])
    client.ipv4_only("only6.example")
    try:
        assert socket.getaddrinfo("only6.example", 443) == [v6]
    finally:
        socket.getaddrinfo = real


def test_the_installed_lookup_is_ipv4_for_coindcx():
    host = client.urllib.parse.urlsplit(client.BASE).hostname
    assert host in getattr(socket.getaddrinfo, "_ipv4_hosts", set())
