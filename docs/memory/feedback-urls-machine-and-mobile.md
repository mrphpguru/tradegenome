---
name: feedback-urls-machine-and-mobile
description: "Whenever giving the owner something to view (chart, report, page), always give two working URLs: this machine and mobile over Tailscale"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 53146504-999b-424e-8a65-817fb77718aa
  modified: 2026-11-03T05:05:27.048Z
---

Every time I give the owner a page, chart or result to look at, give both URLs: one for this machine and one for the phone over Tailscale (`https://desktop-eulmnmo.taila10275.ts.net:<port>/...`). A `file:///` link alone is not enough. Open both before sending, including a phone-size check.

**Why:** owner asked on 2026-11-03 ("always give url to see on my machine and mobile"); they often review from the phone, and a file path doesn't open there.

**How to apply:** for a research file, serve its folder from a local port with the venv's `python -I -m http.server <port> --bind 127.0.0.1 --directory <folder>`, then `tailscale serve --bg --https=<port> http://127.0.0.1:<port>` (serving a path directly needs Windows admin; a proxy does not). 8766 gold, 8768 natural gas and 8770 FCR charts are in use. This http.server does not survive a reboot unless added to the supervisor, so say so when that matters. Tailscale access is tailnet only. Related: [[fcr-break-status]], [[sentinel-owner-decisions]]
