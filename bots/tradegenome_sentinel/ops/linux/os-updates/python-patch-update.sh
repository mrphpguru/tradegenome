#!/usr/bin/env bash
# Python always up to date (owner 23 Nov 2026), part 1: patches. uv itself and every installed Python minor move to their
# newest patch; the venvs follow (they point at the minor link, e.g. cpython-3.15-linux-x86_64-gnu). If anything moved,
# the Sunday 04:00 window reboots, so every Python service restarts on it. Runs as root, acts as the owner of uv.
set -u
U=sunanda
UV=/home/$U/.local/bin/uv
before=$(sudo -u $U $UV python list --only-installed 2>/dev/null | awk '{print $1}' | sort | tr '\n' ' ')
sudo -u $U $UV self update >/dev/null 2>&1 || true
sudo -u $U $UV python upgrade 2>&1 | logger -t tradegenome-python
after=$(sudo -u $U $UV python list --only-installed 2>/dev/null | awk '{print $1}' | sort | tr '\n' ' ')
if [ "$before" != "$after" ]; then
  logger -t tradegenome-python "python patches: $before -> $after (reboot in the window)"
  touch /var/run/reboot-required
  echo "python: $after" >> /var/run/reboot-required.pkgs
else
  logger -t tradegenome-python "python: already newest patches ($after)"
fi
