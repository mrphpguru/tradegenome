#!/usr/bin/env bash
# Ubuntu always up to date (owner 23 Nov 2026): every installed source updated daily at 03:35 IST, services restarted on
# new libraries, a reboot only when an update needs one, Sundays 04:00 IST; Python + uv patches Sundays 03:45 IST. Idempotent; run with sudo on the T40.
set -euo pipefail
cd "$(dirname "$0")"
install -m 644 52tradegenome-auto-upgrades /etc/apt/apt.conf.d/52tradegenome-auto-upgrades
install -D -m 644 apt-daily-upgrade.timer.conf /etc/systemd/system/apt-daily-upgrade.timer.d/tradegenome.conf
install -D -m 644 needrestart.conf /etc/needrestart/conf.d/tradegenome.conf
install -m 644 tradegenome-reboot-if-needed.service tradegenome-reboot-if-needed.timer tradegenome-python-patches.service tradegenome-python-patches.timer /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now unattended-upgrades.service tradegenome-reboot-if-needed.timer tradegenome-python-patches.timer
systemctl restart apt-daily-upgrade.timer
unattended-upgrade --dry-run 2>&1 | tail -1
