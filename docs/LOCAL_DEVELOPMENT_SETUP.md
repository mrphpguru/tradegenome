# TradeGenome — Local Development Setup (Laragon / Windows)

Isolated local environment. Do **not** reuse GlobeTrader databases, hosts, or `.env` files.

## Stack (verified on this machine)

| Component | Version / value |
|-----------|-----------------|
| Laragon | `D:\laragon` |
| PHP | 8.3.30 (`D:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe`) |
| Composer | 2.9.4 |
| Laravel | 13.9.0 (lockfile) |
| Livewire | 3.8.0 |
| Node | 22.22.0 (`D:\laragon\bin\nodejs\node-v22`) |
| npm | 10.9.4 |
| MySQL | 8.4.3 |
| Database | `tradegenome` |
| Local URL | http://tradegenome.test |
| Document root | `D:\laragon\www\tradegenome\public` |

## Frontend

- Vite 7 + Tailwind CSS v4 + Laravel Vite plugin
- Font Awesome + lightweight-charts
- Build: `npm ci` then `npm run build` (or `npm run dev` while developing)

## Clone & install

```powershell
cd D:\laragon\www
git clone https://github.com/mrphpguru/tradegenome.git
cd tradegenome

$env:Path = "D:\laragon\bin\git\bin;D:\laragon\bin\nodejs\node-v22;" + $env:Path
$php = "D:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe"
$composer = "D:\laragon\bin\composer\composer.phar"

& $php $composer install --no-interaction --prefer-dist --optimize-autoloader
copy .env.example .env   # if .env missing
```

## Database

Create a dedicated MySQL database (never `bb` or `globetrader_modernization`):

```sql
CREATE DATABASE IF NOT EXISTS tradegenome CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Configure `.env`:

```env
APP_ENV=local
APP_DEBUG=true
APP_URL=http://tradegenome.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=tradegenome
DB_USERNAME=root
DB_PASSWORD=

MAIL_MAILER=log
BROADCAST_CONNECTION=log
QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database

MARKETDATA_CAPTURE_ENABLED=false
MARKETDATA_FUTURES_ACQUISITION_ENABLED=false
KOTAK_SIDECAR_SECRET=
TWELVEDATA_API_KEY=
DB_PULL_SSH_HOST=
```

Then:

```powershell
& $php artisan key:generate
& $php artisan migrate
& $php artisan storage:link
```

Do **not** run `migrate:fresh`, `migrate:refresh`, or `db:wipe` unless you intentionally wipe this local DB.

## Seeders (optional)

| Seeder | Purpose |
|--------|---------|
| `DatabaseSeeder` | Creates `test@example.com` if missing; calls `DemoDataSeeder` |
| `DemoDataSeeder` | Idempotent demo user + sample strategies/executions for local walkthroughs |

Not required for boot. Only run if you want demo data:

```powershell
& $php artisan db:seed
```

## Frontend commands

```powershell
$env:Path = "D:\laragon\bin\nodejs\node-v22;" + $env:Path
npm ci
npm run build
# or while developing:
npm run dev
```

## Laragon / Apache

1. **Hosts** (`C:\Windows\System32\drivers\etc\hosts`, admin edit):

   ```text
   127.0.0.1 tradegenome.test
   ```

2. **Vhost**: `D:\laragon\etc\apache2\sites-enabled\tradegenome.test.conf`  
   DocumentRoot → `D:/laragon/www/tradegenome/public`, ServerName `tradegenome.test`.

3. Restart Apache from Laragon (or stop/start `httpd.exe`).

Do **not** change GlobeTrader hosts/vhosts:

- `globetrader.test` / `admin.globetrader.test` / `market.globetrader.test`
- `globetradernew.test` / `admin.globetradernew.test` / `market.globetradernew.test`

## External service safety (local)

| Setting | Local expectation |
|---------|-------------------|
| Mail | `MAIL_MAILER=log` (no real email) |
| Broadcast | `log` |
| Broker sidecar | Empty secrets; sidecar optional (`sidecar/`) |
| Market capture | `MARKETDATA_CAPTURE_ENABLED=false` |
| Futures acquisition | `MARKETDATA_FUTURES_ACQUISITION_ENABLED=false` |
| TwelveData / DB pull | Empty keys/hosts unless you intentionally enable |

Do not copy production credentials into this `.env`.

## Smoke checks

```powershell
& $php artisan --version
& $php artisan about
& $php artisan migrate:status
# Browser: http://tradegenome.test  and  http://tradegenome.test/login
```

## Keeping local DB = production (`db:pull`)

`php artisan db:pull` pulls prod → local over SSH (append-only tables by id watermark; other tables full reload). Scheduled every **2 hours** IST when `DB_PULL_SSH_HOST` is set and `DB_PULL_SCHEDULE_ENABLED=true`.

**One-time per machine**

1. SSH key (preferred): `DB_PULL_SSH_KEY="C:/Users/<you>/.ssh/tradegenome_db_pull"` (forward slashes).
2. Remote MySQL: `DB_PULL_REMOTE_DB_USER` / `DB_PULL_REMOTE_DB_PASS`.
3. MySQL binaries if needed: `DB_PULL_MYSQL_BIN` / `DB_PULL_MYSQLDUMP_BIN`.

**Windows Task Scheduler** (so sync runs even when `composer dev` is not open):

```powershell
# Already registered as "TradeGenome Schedule Runner" on this machine if setup ran.
# Re-create:
$php = "D:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe"
$action = New-ScheduledTaskAction -Execute $php -Argument "artisan schedule:run" -WorkingDirectory "D:\laragon\www\tradegenome"
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650)
Register-ScheduledTask -TaskName "TradeGenome Schedule Runner" -Action $action -Trigger $trigger -Description "Runs Laravel schedule:run every minute (fires db:pull every 2h)" -Force
```

Manual: `php artisan db:pull --force` · pause schedule: `DB_PULL_SCHEDULE_ENABLED=false`.

## Git hygiene

Do not commit:

- `.env`
- `vendor/`
- `node_modules/`
- logs / local dumps / secrets

These are gitignored by the project defaults.
