---
name: public-site-hetzner
description: "The public site (thetradegenome.com, Lab first) runs on the Hetzner server as a git checkout in lab-only mode; code only via git pull + update.sh, lab files pushed by the T40, owner confirmed 12 Dec 2026"
metadata:
  type: project
---

12 Dec 2026 (owner: "On server everything is via git pull right" → "Correct"): the Hetzner server (157.90.244.59)
hosts the public TradeGenome site. `/var/www/tradegenome` is a git checkout of main (read-only deploy key
`/root/.ssh/tg_github_deploy`); **code changes only via GitHub: T40 → push → on the server
`bash /var/www/tradegenome/deploy/public-site/update.sh`**. Never edit code on the server.

Not in git, by design: the server `.env` (PUBLIC_SITE_ONLY=true, no broker / Telegram keys) and the Lab files in
`/srv/lab-public` (pushed by the T40 every 5 min: `tradegenome-lab-push.timer`, kept fresh by `sentinel@public-lab`;
daily `tradegenome-lab-daily.timer` = gallery, covers, weekly, lab DB backup to `~/backups/lab`).

Release 1 = Lab only, no login; release 2 = sign-in + limited journal on the same install. The owner's own data,
Sentinel, brokers and admin stay on the T40. Root access from the T40: `~/.ssh/tg_hetzner_root_ed25519`. Globetrader
and marketplace share the server: never touch them. Details: doc 111 §10, `deploy/public-site/README.md`.
Related: [[truth-lab]], [[t40-main-server-decision]], [[deploy-procedure]].

**Owner, 24 Dec 2026:** "No, as right now we are doing testing and developing we will not make public." So the public server's code is NOT updated. It stays on its pre-v9 code, so thetradegenome.com/lab shows no strategies; that is expected. The T40 keeps pushing lab files. Do not ask again until the owner brings it up.
