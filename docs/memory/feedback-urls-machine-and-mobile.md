---
name: feedback-urls-machine-and-mobile
description: "ALWAYS give two working links for anything to view: Mobile (https://t40.taila10275.ts.net/...) and T40 (http://127.0.0.1:<port>/...) — checked before sending"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 53146504-999b-424e-8a65-817fb77718aa
  modified: 2026-11-03T05:05:27.048Z
---

Every time I give the owner a page, chart or result to look at, give both URLs: one for this machine and one for the phone over Tailscale (`https://desktop-eulmnmo.taila10275.ts.net:<port>/...`). A `file:///` link alone is not enough. Open both before sending, including a phone-size check.

**Why:** owner asked on 2026-11-03 ("always give url to see on my machine and mobile"); they often review from the phone, and a file path doesn't open there.

**How to apply:** for a research file, serve its folder from a local port with the venv's `python -I -m http.server <port> --bind 127.0.0.1 --directory <folder>`, then `tailscale serve --bg --https=<port> http://127.0.0.1:<port>` (serving a path directly needs Windows admin; a proxy does not). 8766 gold, 8768 natural gas and 8770 FCR charts are in use. This http.server does not survive a reboot unless added to the supervisor, so say so when that matters. Tailscale access is tailnet only. Related: [[fcr-break-status]], [[sentinel-owner-decisions]]

**Corrected 1 Dec 2026 (owner: "Always give mobile and t40 link"):** the T40 is the only live server, so the two links are
- **Mobile:** `https://t40.taila10275.ts.net/...` — charts via the app path `/s/<gold|silver|natgas|crude|btc|eth>/?…`, home `/s/`, research `:8760/x/<folder>/…`, docs/mockups `:8760/doc/TradeGenomeSentinel/…`
- **T40:** `http://127.0.0.1:<port>/...` (charts 8766 gold · 8768 natgas · 8772 silver · 8774 crude · 8776 btc · 8778 eth; home 8760)
Label them exactly "Mobile" and "T40", give both every time, and curl both (200) before sending. The desktop-eulmnmo host above is the old setup.

**Repeated 11 Dec 2026 (owner: "As our rule always give link for mobile and t40" · "Always thumb rule everything must be on t40"):**
built work is not done until it runs on the T40 (deployed per [[deploy-procedure]]) and both links are checked and sent.
Screenshots or a cloud copy are extra, never instead. Laravel pages: Mobile `https://t40.taila10275.ts.net/<path>`,
T40 `http://127.0.0.1/<path>` (e.g. the public lab preview `/lab`).

**Thumb rule (owner, 11 Dec 2026: "Always thumb rule everything must be on t40"):** whatever is built to be seen
(pages, mockups, the public /lab, research results) is put on the T40 and shown with both links. A built but not
deployed thing is not "done" for the owner. Deploy steps still follow memory `deploy-procedure`; a step that changes
the live database or restarts a trading unit still gets the owner's explicit yes for that step.

**Owner 11 Dec 2026, 16:18 IST (the release rule):** "Our main server is t40 … I will access all work on t40 once I approve
ask you publish then only goes live". So: all TradeGenome + Sentinel work runs on the T40 (private network, Tailscale)
and is pushed to git; the owner reviews it there; nothing goes public (Hetzner, tradegenome.in, any outside host) until
he says "publish" for that item.
