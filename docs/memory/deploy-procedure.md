---
name: deploy-procedure
description: "How to deploy to the T40 live copy (verified 2 Dec 2026): pull, Feed Guard viewer restart, restart only units that load changed code, config:cache, health check"
metadata:
  type: reference
---

Verified end to end on 2 Dec 2026 (registry + Windows removal + pop-up switch + Feed Guard fix). Ask the owner for the
time first: viewers restarting = Replay unavailable ~5 min, alerts pause briefly. Never edit or test in the live copy.

1. Work copy: commit + push to `main` (tests passed there).
2. Live copy `~/sentinel/tradegenome`: `git pull --ff-only origin main` (its `storage/bot-sentinel` data changes are
   normal and never overlap code).
3. Import check under the live venv (no tests): `bots/.venv/bin/python -I -c "import sys; sys.path.insert(0,'.'); import <changed modules>"`.
4. Viewers (only if viewer code changed): `bots/.venv/bin/python -m bots.tradegenome_sentinel.feedguard restart-viewers all`
   (one at a time, waits; ~6 min) — never `systemctl restart` all six ([[feedback-restart-viewers-via-feed-guard]]).
5. Other jobs: restart ONLY the units whose entry module loads changed code. Check by importing each entry module
   (`bots.tradegenome_sentinel.<job>.__main__`, `home.server`, `live.feed_worker`) and testing `sys.modules`. Leave
   `auto`, `trail` and `feed-coindcx` alone unless their code changed (trading-critical / feed gap). One at a time:
   `sudo -n systemctl restart sentinel@<job>.service`, then `systemctl is-active` AND the job's own log
   (`storage/bot-sentinel/logs/<job>.service.log`, wait for its first good line): "active" alone also shows during a
   crash loop's restart window. 15 Dec 2026: sentinel@public-lab crash-looped ~29 h after a deploy that only looked at
   "active" (a local `run` shadowed the job loop). Feed watch: `sentinel-feedwatch.service`.
6. Laravel: `php artisan config:cache` if config/ or config/*.json changed; `php artisan route:cache` if routes/ changed
   (the T40 keeps a route cache: on 11 Dec it was from 30 Nov and /lab 404ed until rebuilt; compare `route:list` before and
   after); `npm --prefix <live> run build` if resources/css or js / vite.config.js changed; Blade recompiles by itself.
7. New systemd units: copy from `bots/tradegenome_sentinel/ops/linux/systemd/` to `/etc/systemd/system/`,
   `daemon-reload`, `enable --now` (sudo -n works on the T40).
8. Check: `php artisan market:health-json` (all ok), `storage/bot-sentinel/logs/feed_health.json` (every market LIVE),
   `tail storage/bot-sentinel/logs/supervisor.log` (no new 🔴), each `/api/live/status` answers.
9. A market whose viewer starts or stops (registry stage): `systemctl enable --now` / `disable --now
   sentinel@viewer-<key>`, restart `sentinel-feedwatch`, `sentinel@home`, `sentinel@alerts`, and set the phone route:
   `bots/.venv/bin/python -m bots.tradegenome_sentinel.appmap serve` prints the `tailscale serve` lines (add the new
   path, `--set-path /s/<slug> off` for a stopped one). Done this way 4 Dec 2026 (NIFTY on, BTC / ETH paused).
9b. Story / Replay / Strategies page (owner 7 Dec 2026: "end to end work is not happening"): BEFORE pushing a change to
   viewer/static or the story engines, run the journeys on the new files: `node bots/tradegenome_sentinel/tests/e2e/story_journeys.cjs
   --static bots/tradegenome_sentinel/viewer/static` (phone + laptop, ~10 min, must end "0 failed"); AFTER the deploy
   run it again without `--static` on the live pages. Journeys: doc 102 §5.
10. Update docs/task.md + a dated docs/TODO.md line, push.

- 14 Dec 2026: the T40 live copy has a ROUTE CACHE (bootstrap/cache/routes-v7.php). A deploy that adds or changes routes must run `php /home/sunanda/sentinel/tradegenome/artisan route:cache` after the pull, or new routes 404 and pages that link to them 500 (strategy builder deploy, ~3 min).
- 28 Dec 2026: run every live-copy step (git merge, npm run build, artisan caches) under the normal umask 0022. A shell that
  had `umask 077` (set to write a private DB file) made the new build files mode 600, so nginx (www-data) gave 404 on
  every css/js and all pages lost their styles for ~7 min (01:01–01:08 IST). Put any `umask 077` inside a `( … )` subshell.
  Check after a build: `curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1/build/<an app-*.css>` must say 200.
- 29 Dec 2026 (owner: "That's why I told you to update doc so that other agents know what we have done and what not to do"):
  several agents deploy to the T40. **Before any deploy:** `git -C ~/sentinel/tradegenome log --oneline -1` and read
  `docs/RECENT_WORK.md` §1 and the newest `docs/TODO.md` lines; if the live commit is not the one written there, find
  out who moved it before doing anything. **Right after any deploy, in the same turn:** the TODO line AND the
  `RECENT_WORK.md` §1 "is at `<commit>`" line, pushed ([[feedback-git-updated-every-deploy]]). On 28 Dec 21:15 one agent
  deployed 64b18472 with a TODO line but left RECENT_WORK saying b442a114, and the T40 thread was still preparing the same deploy.
- 31 Dec 2026: the nightly backup (`ops/linux/db_backup.sh`, 03:30 IST) also writes `~/backups/files-YYYY-MM-DD.tgz` (mode 600, newest 3):
  `.env`, `sidecar*/.env`, `bots/tradegenome_sentinel/.env`, `storage/app/private` (broker logins) and `storage/bot-sentinel`
  (owner 29 Dec 08:50 IST yes, 31 Dec 07:56 IST "Yah do all"). Tested 29 Dec: 617 MB, 2 min. `storage/bot-sentinel` holds HARD
  LINKS, so restore the whole archive (`tar -xzf files-….tgz -C <dir>`), not single files. Nothing leaves the T40 yet (OptiPlex
  closed); the external HDD copy comes when the owner has the disk.

1 Jan 2027: restarting sentinel@public-lab kills a running search (its children die with the unit). Check `ps -eo args | grep "publiclab search\|luck-world"` first; a stopped search can be set back to queued and the job starts it again.
