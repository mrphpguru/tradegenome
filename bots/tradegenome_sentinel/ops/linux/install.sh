#!/usr/bin/env bash
# Install / switch the T40 services (doc 71). Run with sudo from the repo root.
#   sudo bots/tradegenome_sentinel/ops/linux/install.sh shadow   recording, viewers, home, library, news, feed watch
#   sudo bots/tradegenome_sentinel/ops/linux/install.sh live     shadow + alerts, decisions, account sync, trail, daily archive,
#                                                                and the phone links (tailscale serve) incl. home :8760
#   sudo bots/tradegenome_sentinel/ops/linux/install.sh stop     stop and disable every Sentinel job (standby)
# The Laravel queue worker, the scheduler (schedule:work) and the Kotak / Fyers sidecars are enabled in every mode (api-work 16 S1):
# what the scheduler collects is set in .env (MARKETDATA_CAPTURE_ENABLED …), off on the T40 until the switch-over (S2).
set -euo pipefail
MODE=${1:?usage: install.sh shadow|live|stop}
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../../../.." && pwd)
# the one app's paths (config/app_map.json, owner 19 Nov 2026): https://<tailnet>/ journal, /s/ Sentinel, /s/<market>/
app_paths() { (cd "$REPO" && bots/.venv/bin/python -m bots.tradegenome_sentinel.appmap "$1") | while read -r cmd; do $cmd >/dev/null 2>&1 || true; done; }
# SBR and its forward trackers were removed (owner, 18 Nov 2026; doc 74)
read -r -a VIEWERS <<< "$(cd "$REPO" && bots/.venv/bin/python -m bots.tradegenome_sentinel.markets viewers)"  # config/markets.json
# doc 96 §7 step 2: a market switched to its compute worker (live/compute_markets.json "worker") also runs compute-<market>
read -r -a COMPUTE <<< "$(cd "$REPO" && bots/.venv/bin/python -m bots.tradegenome_sentinel.live.compute_worker units)"
RECORD=(feed-coindcx "${COMPUTE[@]}" "${VIEWERS[@]}" home library news news-book strategy-stats chart-lines stories)
LIVE=(alerts decisions account trail lens auto legs leg-watch)
read -r -a PORTS <<< "$(cd "$(dirname "$0")/../../../.." && bots/.venv/bin/python -m bots.tradegenome_sentinel.appmap ports)"  # config/app_map.json

cp "$HERE"/systemd/* /etc/systemd/system/
systemctl daemon-reload
systemctl disable --now tradegenome-scheduler.timer 2>/dev/null || true  # replaced by the long-lived service (22 Nov 2026)
systemctl enable --now tradegenome-queue.service tradegenome-dbbackup.timer tradegenome-scheduler.service
systemctl enable --now tradegenome-sidecar-kotak.service tradegenome-sidecar-fyers.service  # broker gateways; no login at start

if [ "$MODE" = stop ]; then
  systemctl disable --now sentinel.target sentinel-feedwatch.service sentinel-archive.timer sentinel-slowtests.timer 2>/dev/null || true
  systemctl disable --now tradegenome-market-archive.timer tradegenome-market-verify.timer 2>/dev/null || true
  for j in "${RECORD[@]}" "${LIVE[@]}"; do systemctl disable --now "sentinel@$j.service" 2>/dev/null || true; done
  for p in "${PORTS[@]}"; do tailscale serve --https="$p" off 2>/dev/null || true; done
  app_paths serve-off
  echo "standby: no Sentinel jobs run"; exit 0
fi

JOBS=("${RECORD[@]}")
if [ "$MODE" = live ]; then
  JOBS+=("${LIVE[@]}")
else
  for j in "${LIVE[@]}"; do systemctl disable --now "sentinel@$j.service" 2>/dev/null || true; done
  systemctl disable --now sentinel-archive.timer 2>/dev/null || true
  systemctl disable --now tradegenome-market-archive.timer tradegenome-market-verify.timer 2>/dev/null || true
fi
for j in "${JOBS[@]}"; do systemctl enable "sentinel@$j.service"; done
systemctl enable sentinel-feedwatch.service sentinel.target
systemctl start sentinel.target sentinel-feedwatch.service
for j in "${JOBS[@]}"; do systemctl start "sentinel@$j.service"; done

if [ "$MODE" = live ]; then
  systemctl enable --now sentinel-archive.timer
  systemctl enable --now sentinel-slowtests.timer  # nightly slow tests 04:40 IST (run_slow_tests.sh)
  systemctl enable --now tradegenome-market-archive.timer tradegenome-market-verify.timer  # docs/api-work/15
  for p in "${PORTS[@]}"; do tailscale serve --bg --https="$p" "http://127.0.0.1:$p" >/dev/null; done
  app_paths serve   # the TradeGenome app: the journal at the root, Sentinel under /s/ (config/app_map.json)
else
  # shadow: no phone links, and above all no :8760 on the tailnet, which the live guard reads as "this machine is live"
  for p in "${PORTS[@]}"; do tailscale serve --https="$p" off 2>/dev/null || true; done
  app_paths serve-off
fi
echo "mode $MODE: ${#JOBS[@]} jobs enabled"
