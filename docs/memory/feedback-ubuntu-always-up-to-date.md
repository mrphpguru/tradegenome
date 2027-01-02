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

**31 Dec 2026 fixed (owner "Yah do all" 07:56 IST):** `/etc/apt/sources.list` and the ondrej PHP list restored from their `.distUpgrade` copies (jammy; backup of the noble state in `/root/apt-backup-2026-12-31`), `apt-get update`: 179 jammy updates visible, 0 noble. A one-off timer `tg-catchup-upgrade` runs `unattended-upgrade` on 1 Jan 2027 00:10 IST (after the MCX close, before the 03:30 backup); the kernel needs the Sunday reboot. The 24.04 upgrade itself still waits for a weekend the owner picks.

**1 Jan 2027 finding:** the 00:10 IST catch-up FAILED at `mysql-server-8.0` (its stop of MySQL was cancelled); `mysql-server-core-8.0` is unpacked, not configured, and 66 packages with kernel 6.8.0-163 still wait. Repair with the MySQL users (Sentinel, queue, scheduler, feed watch) stopped first, at a time the owner agrees, before 24.04.

**2 Jan 2027 07:45 IST repaired:** all 76 waiting packages are in (MySQL 8.0.46-…22.04.6, kernel 6.8.0-163, active after the next restart). How: download first, stop `sentinel-feedwatch`, `sentinel.target`, scheduler, queue, ticks, sidecars, php-fpm and the lab timers, then MySQL, then `apt-get -f --with-new-pkgs upgrade`, run through `systemd-run` so a Claude restart cannot cut it. About 3 minutes offline.
