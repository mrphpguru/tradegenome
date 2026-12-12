# Public site (thetradegenome.com) on the Hetzner server — doc 111 §10

Lab-only copy of the app (`PUBLIC_SITE_ONLY=true`): /lab pages, images, the owner's comment + weekly pages. No owner
data, brokers, Sentinel or Telegram keys. The T40 builds the lab files and pushes them one way.

| File | Runs on | What |
|---|---|---|
| `install.sh` | server, as root, once (and to update: same script) | code from a T40 `git archive` tarball, composer, npm build, `.env` from `env.template` (DB login copied server-side from the previous `.env`, never printed), migrate, caches, permissions |
| `env.template` | — | the server `.env` without secrets; APP_KEY generated on the server |
| `nginx-8080-private.conf` | server | :8080 answers only 127.0.0.1 until DNS + "publish" (preview through an SSH tunnel) |
| `push.sh` | T40, timer every 5 min | `rsync` of `storage/bot-sentinel/public/` to the server's `labpush` user (rrsync, only /srv/lab-public) |
| `backup.sh` | T40, timer daily | `mysqldump` of the lab database over SSH (tgsync, read-only MySQL user) → `~/backups/lab/`, 14 kept |

Preview from the T40: `ssh -L 8081:127.0.0.1:8080 root@157.90.244.59` then http://127.0.0.1:8081/lab.
