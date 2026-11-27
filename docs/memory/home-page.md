---
name: home-page
description: "Sentinel home page on port 8760 (2026-11-03): the owner's one address for everything; add new things so they show there"
metadata:
  type: project
---

Owner 2026-11-03: wants a home page with everything arranged, including experiments and mobile links, so they need not ask for links. Built: `bots/tradegenome_sentinel/home/`, doc 53_HOME_PAGE.md, supervisor jobs `home` 8760 and `library` 8795, Tailscale serve on both.

**Why:** the owner found links scattered and had to ask for each one.
**How to apply:** since 2026-11-11 the home page runs on the T40: give https://t40.taila10275.ts.net:8760/ first (works on this PC and the phone over Tailscale; the app is http://t40/). The OptiPlex (desktop-eulmnmo) no longer serves 8760 unless failed over. Research folders named `research_*` under docs/AiBot/TradeGenomeSentinel in any worktree appear by themselves. New tools go in Quick links. Related: [[feedback-urls-machine-and-mobile]], [[four-markets-same]].

**One app (19 Nov 2026, 348416f3):** TradeGenome is one installable app at the tailnet https root: `/` journal (Laravel), `/s/` Sentinel home (start page), `/s/<gold|silver|natgas|crude|btc|eth>/` charts. Map = config/app_map.json + bots/tradegenome_sentinel/appmap.py (no hard-coded hosts: [[feedback-no-hardcoded-hosts]]); pages load applinks.js; tailscale serve paths applied by install.sh live (`appmap serve`). Old port addresses still work.
**19 Nov, 03a566be + journal proxy fix:** bottom bar (Home · Markets · Journal · Alerts · Rules, from app_map "bar") on every Sentinel page in the app; library at /s/library/; viewer/library/install.sh ports from appmap; journal top bar "◉ Sentinel" (config/app_map.php) and Laravel trustProxies(app_map local_host) so redirects stay https. Never run `php artisan config:cache` on the T40: app code calls env() directly (it was never cached). Left: ops/start_sentinel.ps1 (Windows standby) still lists ports.
**19 Nov, afae3ae3 + ef1cb652:** Alerts page for all markets at /s/alerts (home server; alerts/board.py + home/static/alertsboard.js): Now · History (by day, outcome + Left/Took, near misses + system off by default) · Settings (per market channels, test, link to the viewer drawer for full settings). Writes go home → market viewer (/api/alerts/act). Bottom bar Alerts opens it (?market= on a chart).
**19 Nov, 9e55f06d:** Alerts Settings tab built: delivery once for all markets (home applies to every viewer), pop-ups per device = Web Push (push/webpush.py, cryptography only; VAPID key SENTINEL_VAPID_PRIVATE in gitignored .env, devices in storage/bot-sentinel/push/devices.json gitignored; replaces Windows toast, toast only when alerts run on Windows), key levels / open trades per market with ATR, strategy alert prefs; rule numbers read only and refused by board.clean_patch (new version). Owner still to switch pop-ups on per device.
