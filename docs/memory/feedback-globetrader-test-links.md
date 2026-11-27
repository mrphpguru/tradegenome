---
name: feedback-globetrader-test-links
description: GlobeTrader work — always give a test link for the laptop AND another machine/phone; tailnet split DNS for *.globetradernew.test runs on the T40
metadata:
  node_type: memory
  type: feedback
  originSessionId: b7996e55-556e-55a5-98d4-e39609c54aca
  modified: 2026-11-23T16:09:01.976Z
---

When GlobeTrader work is ready to check, always give two links: one to open on the laptop (homelapi) and one to open from another machine (e.g. the OptiPlex, homedesk).

**Why:** owner said (2026-11-23) "Always give link to open on machine and laptop to test".

**How to apply:**
- Laptop: `http://admin.globetradernew.test/...` (laptop hosts file has admin./www./sundaygolf./airfort. globetradernew.test → 127.0.0.1).
- Other machines AND the phone: same URL, over Tailscale. Since 2026-11-23 the T40 runs `dnsmasq-globetrader.service` (/etc/dnsmasq-globetrader.conf) answering ONLY `*.globetradernew.test` → 100.76.137.95 on 100.127.179.8:53 (everything else REFUSED; T40's own DNS untouched). Owner adds Tailscale split DNS: nameserver 100.127.179.8 restricted to `globetradernew.test`. If a phone browser fails, its "secure DNS"/Android Private DNS is bypassing Tailscale. Fallback for a PC: hosts line `100.76.137.95 admin.globetradernew.test`.
- Say which login/account to use (seller pages: POD `pod@xmworks.com`, switch to AirFort).
Same spirit as [[feedback-urls-machine-and-mobile]] for TradeGenome.
