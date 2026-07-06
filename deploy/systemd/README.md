# systemd supervision (TD-1)

Puts the two long-running processes under `systemd` (`Restart=always`) so nothing runs unattended on
a bare `nohup`. This is the reliability prerequisite for Step 4 (Market Data Gateway).

## Install (on the production host, in a CLOSED/STOPPED market window)

```bash
# 1. Stop the current nohup processes first (they are NOT supervised today)
pkill -f 'artisan schedule:work'
pkill -f 'uvicorn main:app'          # this drops the Neo session briefly — do it when market is CLOSED

# 2. Install the units
cp /var/www/tradegenome/deploy/systemd/tradegenome-sidecar.service   /etc/systemd/system/
cp /var/www/tradegenome/deploy/systemd/tradegenome-scheduler.service /etc/systemd/system/
systemctl daemon-reload

# 3. Enable + start (survives reboot, auto-restarts on crash)
systemctl enable --now tradegenome-sidecar.service
systemctl enable --now tradegenome-scheduler.service

# 4. Verify
systemctl status tradegenome-sidecar.service tradegenome-scheduler.service
curl -s http://127.0.0.1:8765/health
```

## Operational notes

- **Sidecar is single-instance** — one Neo session per account; a second login evicts the first.
  Never run a second sidecar against the same Neo credentials (operations manual §0).
- **Restart only in a CLOSED window.** `systemctl restart tradegenome-sidecar` briefly drops the Neo
  session for *all* consumers (chains + ticks). Deploy sidecar changes between sessions / pre-PREOPEN.
- **Scheduler is single-instance** — the schedule uses `withoutOverlapping`; two `schedule:work`
  daemons double-fire (we hit exactly that on 2026-07-06).
- Follow-up hardening (TD): run the sidecar under a dedicated non-root user; add a systemd health-check
  gate. Deferred, tracked in the Technical Debt Register.
