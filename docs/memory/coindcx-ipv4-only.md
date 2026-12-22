---
name: coindcx-ipv4-only
description: "CoinDCX keys are bound to the T40's IPv4 (49.37.3.187); any signed call that leaves over IPv6 gets HTTP 401 Invalid credentials (proved 22 Dec 2026)"
metadata:
  type: reference
---
22 Dec 2026, from 10:46 IST: intermittent `HTTP 401 {"message":"Invalid credentials"}` on signed CoinDCX calls
(account fills, the pre-send orders read), and the owner's Telegram ▶ Place on gold (offer d62ddb9f1e4f, ema5 late
take) was refused BEFORE sending ("CoinDCX could not be read"), so no order reached CoinDCX. No open positions at the
time (account_lots all empty).

Proof (read-only `futures/trades`, 6 calls each): forced IPv4 = 6/6 ok; forced IPv6 = 6/6 HTTP 401. api.coindcx.com
has an AAAA record (Cloudflare) and the T40 has rotating global IPv6 "temporary" addresses; /etc/gai.conf prefers
IPv4, so IPv6 is used only when an IPv4 connect fails or is slow, which makes the 401s come and go.

**How to apply:** CoinDCX keys are IP-bound to the IPv4 only; never whitelist the rotating IPv6. Every signed CoinDCX
call must go out over IPv4 (fix proposed 22 Dec: force AF_INET for api.coindcx.com in one place used by account,
protect/orders, auto, feedguard/keys). A 401 "Invalid credentials" while keys_health says ok = suspect IPv6 first.
Related: [[two-wallets]], [[place-sl-pin]], [[late-entry]].
