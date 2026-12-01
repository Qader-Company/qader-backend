#!/bin/sh

set -eu

smoke_db="$(mktemp /tmp/qader-auth-smoke-XXXXXX.sqlite)"
server_log="$(mktemp /tmp/qader-auth-smoke-server-XXXXXX.log)"
server_pid=""

cleanup() {
    if [ -n "$server_pid" ]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    rm -f "$smoke_db" "$server_log"
}
trap cleanup EXIT INT TERM

export APP_ENV=testing
export APP_DEBUG=false
export DB_CONNECTION=sqlite
export DB_DATABASE="$smoke_db"
export DB_URL=""
export CACHE_STORE=array
export QUEUE_CONNECTION=sync
export SESSION_DRIVER=array
export API_KEY_ACCESS_LOG_ENABLED=false
export LOG_CHANNEL=stderr

php artisan package:discover --no-interaction --quiet
php artisan migrate:fresh --force --no-interaction --quiet
php artisan db:seed --force --no-interaction --quiet

(cd public && exec env PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8081 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >"$server_log" 2>&1 &
server_pid="$!"

attempt=0
until curl --silent --output /dev/null http://127.0.0.1:8081; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 20 ]; then
        cat "$server_log" >&2
        exit 1
    fi
    sleep 0.2
done

if ! php tests/Load/authenticated-read-smoke.php; then
    tail -n 100 "$server_log" >&2
    exit 1
fi
