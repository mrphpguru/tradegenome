---
name: feedback-ubuntu-always-up-to-date
description: RULE owner 23 Nov 2026: keep Ubuntu always up to date (auto updates all sources daily 03:35 IST, reboot-if-needed Sun 04:00 IST; release upgrades to newest LTS)
metadata:
  type: feedback
---
Owner: "we want Ubuntu up to date always".

**Why:** a security-only setup left normal updates and new kernels unapplied.

**How to apply:** the T40 runs ops/linux/os-updates/install.sh (all apt sources daily 03:35 IST, needrestart auto, reboot only if required Sundays 04:00 IST); any new apt source gets added to 52tradegenome-auto-upgrades. Release upgrades to the newest LTS (22.04 → 24.04 → 26.04) each on its own weekend after the server switch-over; first one checked 5 Dec 2026. Related: [[standing-go-ahead-plan-2026-11-23]], [[t40-main-server-decision]].

**29 Dec 2026 finding (T40 thread):** the 5 Dec `do-release-upgrade` stopped after rewriting `/etc/apt/sources.list` to noble (24.04) while the system stayed 22.04.5 (`/var/log/dist-upgrade/main.log` ends at openCache). Since then the nightly unattended upgrades find nothing (their origins are jammy) and 1,482 noble packages wait; never `apt install` in this state. Jammy backup: `/etc/apt/sources.list.save`. Proposed to the owner: restore jammy sources after a market close, catch up, then a planned 24.04 upgrade on a weekend with a backup and a full service check.
