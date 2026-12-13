# Public site (thetradegenome.com) on the Hetzner server — doc 111 §10

Lab-only copy of the app (`PUBLIC_SITE_ONLY=true`): /lab pages, images, the owner's comment + weekly pages. No owner
data, brokers, Sentinel or Telegram keys. The T40 builds the lab files and pushes them one way.

| File | Runs on | What |
|---|---|---|
| `update.sh` | server, as root, every update | `git pull` (read-only deploy key), composer --no-dev, npm build, migrate, caches, php-fpm reload, maintenance page meanwhile |
| `install.sh` | server, as root, first install only (done 12 Dec 2026) | code from a T40 `git archive` tarball, composer, npm build, `.env` from `env.template` (DB login copied server-side from the previous `.env`, never printed), migrate, caches, permissions |
| `env.template` | — | the server `.env` without secrets; APP_KEY generated on the server |
| `nginx-8080-private.conf` | server | :8080 private until DNS + "publish": the server itself without a password, everyone else needs the owner's preview password (he creates it on the server himself) |
| `nginx-thetradegenome.conf` | server | the domain site (HTTP first; certbot --nginx adds HTTPS + redirect, auto-renew); www → bare domain |
| `nginx-8080-redirect.conf` | server | after the domain: the old :8080 address forwards to https://thetradegenome.com |
| `push.sh` | T40, timer every 5 min | `rsync` of `storage/bot-sentinel/public/` to the server's `labpush` user (rrsync, only /srv/lab-public) |
| `systemd/tradegenome-lab-push.*` | T40 | every 5 min: push.sh (nice 15, idle IO) |
| `systemd/tradegenome-lab-daily.*` | T40 | 03:40 IST: gallery, covers, weekly, then backup.sh |
| `systemd/tradegenome-lab-channel.*` | T40 | every minute: `publiclab channel tick` — the owner's ✅/✖ taps, the weekly post at the configured time, new tests (only when `channel.live`) |
| `backup.sh` | T40, timer daily | `mysqldump` of the lab database over SSH (tgsync, read-only MySQL user) → `~/backups/lab/`, 14 kept |

Preview: Mobile http://157.90.244.59:8080/lab (preview password) · T40 the same, or `ssh -L 8081:127.0.0.1:8080 root@157.90.244.59` then http://127.0.0.1:8081/lab.
Checked 12 Dec in a scratch copy: `composer install --no-dev` + PUBLIC_SITE_ONLY=true → /up, /lab, strategy, pictures, trade, /login 200; /admin/journal, /internal/sentinel/strategies, /register, /dashboard 404; / and /admin/dashboard redirect.

The files themselves are kept fresh on the T40 by the Sentinel job `public-lab` (`sentinel@public-lab`, publiclab run).
