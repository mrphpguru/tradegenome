---
name: feedback-no-hardcoded-hosts
description: "Never hard-code hosts, ports, tailnet names or URLs in code; one config source, because TradeGenome will be hosted later"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 134b77c5-3f17-4c9d-b5b3-c9dd0460ccaa
  modified: 2026-11-19T02:38:56.550Z
---

No hard-coded hostnames, ports, tailnet names (t40.taila10275.ts.net), 127.0.0.1 links or app paths in code, pages or messages. They come from one config (the app map: each Sentinel service's local port + its app path, and the public base URL from the environment / detected), served to the pages, used by Telegram links and by the tailscale serve setup.

**Why:** owner, 19 Nov 2026, while making Sentinel + TradeGenome one installable app: "in future we will host too". A hosted copy must work by changing config only.

**How to apply:** new links/URLs go through the app map helper (server: one Python module; pages: the served applinks.js, never literal ports). When touching old code that hard-codes ports or hosts, move it onto the map. Related: [[home-page]], [[feedback-urls-machine-and-mobile]], [[t40-server]].
