#!/usr/bin/env bash
# End-to-end check of Step 5 "Save and backtest" in a real browser on MySQL (owner 21 Dec 2026; START_HERE definition of
# done). MySQL's JSON column reorders keys and SQLite never does: a bug that only shows on MySQL passed every PHP test.
# Uses a THROW-AWAY MySQL database whose name starts with tg_test (migrate:fresh wipes it) and a temp storage folder;
# refuses any other database and a cached config. Never run it in the live checkout.
#   TG_E2E_DB=tg_test DB_USERNAME=tg DB_PASSWORD=tg tests/e2e/save_and_backtest.sh
# Another journey on the same app: TG_E2E_JOURNEY=rule_drafts_list (Ideas and rule drafts, mockup 123), rule_drafts_retire (archive / delete, mockup 124), strategy_versions (TG_E2E_VERSIONS=1, mockup 128), find_better_version (TG_E2E_VERSIONS=1, mockup 129), play_story (TG_E2E_REDIS=1, mockup 131), search_held (TG_E2E_VERSIONS=1 TG_E2E_HELD=1, trades of weeks).
set -euo pipefail
cd "$(dirname "$0")/../.."
db="${TG_E2E_DB:?set TG_E2E_DB to a throw-away MySQL database named tg_test…}"
[[ "$db" =~ ^tg_test(_[a-z0-9]+)?$ ]] || { echo "REFUSED: $db is not a tg_test… database" >&2; exit 1; }
[[ -f bootstrap/cache/config.php ]] && { echo "REFUSED: config is cached (live machine?)" >&2; exit 1; }
[[ "$(pwd)" == */sentinel/tradegenome ]] && { echo "REFUSED: the live checkout" >&2; exit 1; }
tmp="$(mktemp -d /tmp/tg-e2e-XXXX)"
port="${TG_E2E_PORT:-8097}"
mkdir -p "$tmp"/storage/{logs,app,framework/{views,sessions,cache/data}}
export DB_CONNECTION=mysql DB_HOST="${DB_HOST:-127.0.0.1}" DB_PORT="${DB_PORT:-3306}" DB_DATABASE="$db" \
       LARAVEL_STORAGE_PATH="$tmp/storage" APP_ENV=local APP_URL="http://127.0.0.1:$port" SESSION_DRIVER=file CACHE_STORE=file QUEUE_CONNECTION=sync
php artisan migrate:fresh --force -q
php artisan tinker --execute='App\Models\User::factory()->create(["email" => "e2e@x.test", "password" => bcrypt("password"), "is_super_admin" => true]);' >/dev/null
if [[ -n "${TG_E2E_REDIS:-}" ]]; then  # a throw-away Redis on its own port, for what Sentinel would have answered
  export REDIS_HOST=127.0.0.1 REDIS_PORT="${TG_E2E_REDIS_PORT:-6397}" REDIS_PASSWORD=
  redis-server --port "$REDIS_PORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$tmp" >"$tmp/redis.log" 2>&1 &
  redis=$!
fi
before="$(git status --porcelain -- storage)"
(cd public && exec php -S "127.0.0.1:$port" ../tests/e2e/server.php) >"$tmp/serve.log" 2>&1 &
srv=$!
trap 'kill $srv ${redis:-} 2>/dev/null; rm -rf "$tmp"' EXIT
sleep 3
TG_E2E_BASE="http://127.0.0.1:$port" TG_E2E_TMP="$tmp" node "tests/e2e/${TG_E2E_JOURNEY:-save_and_backtest}.mjs"
[[ "$(git status --porcelain -- storage)" == "$before" ]] || { echo "FAIL the run wrote into the tracked storage folder:" >&2; git status --porcelain -- storage >&2; exit 1; }
