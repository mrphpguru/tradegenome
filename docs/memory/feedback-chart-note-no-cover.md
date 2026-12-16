---
name: feedback-chart-note-no-cover
description: RULE (owner 16 Dec 2026): the chart's alert / result note never covers the chart; one solid line top left, ▾ opens, ✕ closes
metadata:
  type: feedback
---

Owner, 16 Dec 2026 (CRUDE 3M phone screenshot): "Fix this ..it is coming in every chart". The note opened by an
alert's Telegram link (`?show=…`, `alertFocus` → `alertNote`) and the new-alert banner (`alertBanner`) was a big
see-through card (`--accent-bg`, 12% alpha) centred over the candles, and the 🔔 time tag showed through its words.

**Why:** the owner reads charts on the phone; anything over the candles hides the trade.

**How to apply:**
- Every chart note goes through `chartNote(html, summary, ms)` in `viewer/static/app.js` (one template, all markets):
  `#alertbanner` is one solid line (`--s1`) at the top left, clear of the price scale (`max-width: calc(100% - 92px)`),
  summary = the message on one line; ▾ / tap opens the whole message (stays until closed), ✕ closes, it goes by
  itself after 20–30 s when not open. `drawAlertMark` puts the 🔔 time tag below the note when they would meet.
- **Always check light AND dark mode** (owner 16 Dec: "Always check in light and dark mode"): screenshots of both
  themes (cookie `tg_theme=light|dark`) on phone and laptop before reporting. Chart text colours come from theme tokens
  (`PAL.k(...)`), never a fixed rgb (the Asia H / L labels were fixed lavender, unreadable in light; now `chart-violet`).
- Never add a second popup over the chart; extend `chartNote`. Test phone (Pixel 7) and laptop (1366×768) on the live
  page: Playwright with `page.route` serving the work copy's app.js / index.html CSS over the live viewer (no deploy).
- Static files are read from disk per request (viewer/server.py), so a static-only change deploys with `git pull` on
  the live copy and a page reload; no viewer restart.
- 16 Dec: a `?show=` link whose alert is not in the history must try `alertFocus` once only (`fromLink` cleared in
  `loadAlerts`); before, the note came back every 10 s even after ✕.
- 16 Dec: never run a theme token through `TH.c()` (it flips near-greys for light mode and is only for fixed dark
  colours); Story chips use the `s1` panel colour. The phone switches theme from the ☰ menu (`data-act="theme"`).
