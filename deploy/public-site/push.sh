#!/usr/bin/env bash
# T40 → public server: the lab files (doc 111 §10). Only changed files travel; files appear whole (--delay-updates).
# The server's labpush user may only write /srv/lab-public (rrsync in its authorized_keys).
set -o pipefail
cd "$(dirname "$0")/../.." || exit 1
SRC=storage/bot-sentinel/public/
[ -f "$SRC/index.json" ] || exit 0
exec rsync -a --delete-after --delay-updates --exclude '*.tmp' --exclude '*.part' \
  -e "ssh -i $HOME/.ssh/tg_labpush_ed25519 -o IdentitiesOnly=yes -o BatchMode=yes -o ConnectTimeout=20" \
  "$SRC" labpush@157.90.244.59:
