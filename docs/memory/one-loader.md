---
name: one-loader
description: 31 Dec 2026 - the one animated loader (market ticks become the logo, whole screen, the same everywhere) for every tap that waits, on Laravel and Sentinel pages; tgloader.js, mockup 139
metadata:
  type: project
---
Owner 31 Dec 2026, 11:05 IST: "When we click a link it takes time. I want a beautiful animated loader using our logo with name tradeGenome.
It must be default to every click where loader req to wait."

Built as one file, `bots/tradegenome_sentinel/home/static/tgloader.js`: Laravel imports it in `app.js` and `lab.js`, Sentinel pages get it from
`applinks.js` (address: the home page's folder). It watches page changes (Navigation API, `livewire:navigate`) and the requests that follow a
tap (`fetch`), so no page calls it. Polls show nothing. On a chart only a day, a story or the strategies count.

**Why:** a slow tap looked dead. Measured on the T40 itself the same day: most pages answer in 0.1 to 0.5 s, the first opening after a
quiet spell up to 1.4 s (Account, Today); the rest of a phone's wait is probably its connection (not measured).
**How to apply:** never add another spinner. The logo's shapes also live in `tgshell.js` (launch, [[app-launch-screen]]) and `test-wait.js`; a test
keeps the three equal. LIVE 31 Dec 2026 (`26185c80`). A change to it needs `npm run build` for Laravel and only a pull for Sentinel; no restart.
Lesson: Livewire 3.8 with `navigate.show_progress_bar` false does not start at all ("Alpine is not defined"), so its bar is hidden in `app.css`.
A browser test without the T40's `tg_test` password: a private `mysqld --datadir=<scratch>` on its own port, then the same journey script.
**Look (his words, 31 Dec):** 12:15 "Eye does not look good" (a small outlined eye), 12:17 "Some thing new some thing diff i want. Background is also
look very bad" (a see-through blur), then 12:28 "Use Ticks become the logo. Every where on click loader must be same from side panel to
every where. Deployee it". So: one look, whole screen, opaque ground, no small card or strip. Never a blurred copy of the page behind it.
