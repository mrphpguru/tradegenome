---
name: app-launch-screen
description: 17 Dec 2026 — installed app's launch screen shows the eye + "tradeGenome" (owner); Android's own splash can show only the icon
metadata:
  type: project
---

Owner 17 Dec 2026: "When we launch we want brand name tradeGenome" (lowercase t, capital G), "Brand name under logo", "Do not remove logo". LIVE 17 Dec ~12:57 IST.

Android 12+ builds the installed web app's splash from the manifest icon alone (no app name, no text can be added
there), so the name is shown by the first app page of a launch: `launch()` in `bots/tradegenome_sentinel/home/static/tgshell.js`
(called by `TG.shell()`, once per launch via sessionStorage `tg.launched`, only in display-mode standalone / fullscreen,
or with `?launch=1` in a browser for checks), styles `.tg-launch*` in `home/static/tg.css` (theme tokens only: light +
dark). The eye is an SVG copy of `app-icon-512.png`, placed where Android's splash drew it, the name under it;
1.2 s, then fades; a tap closes it.

**Why:** brand name at launch; Android's system splash cannot carry it.
**How to apply:** change the launch look only there; a new icon means updating both `app-icon-*.png` and the SVG mark.
Related: [[app-design]], [[home-page]].
