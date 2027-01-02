#!/usr/bin/env bash
# shellcheck disable=SC2016
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
image="${MIRVMON_IMAGE:-mirvmon:test}"
old_app_image="${MIRVMON_OLD_IMAGE:-ghcr.io/mirivlad/mirvmon:0.11.0@sha256:a455b7434a53c833dec3440025eac1e9d181ec8d2dee64abd904bf72203295fa}"
old_db_image="timescale/timescaledb:2.28.3-pg17@sha256:9372c578c11ea83c56e4a8f7af6ec4156646722d270f5ade79559ccb101161a9"
new_db_image="timescale/timescaledb:2.28.5-pg17@sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135"
old_compose="$root/tests/Acceptance/fixtures/v0.11.0-compose.yml"
new_compose="$root/docker/docker-compose.yml"

# Shell variables take precedence over --env-file in Compose. Clear the
# production/CI variable names captured above so each isolated fixture uses
# only the generated values from its own env file.
unset MIRVMON_IMAGE APP_BIND_ADDRESS APP_PORT APP_TIMEZONE PUBLIC_BASE_URL \
    TRUSTED_PROXIES SESSION_SECURE APP_KEY SETUP_TOKEN DB_NAME DB_USERNAME \
    DB_PASSWORD APP_CPUS APP_MEMORY_LIMIT DB_CPUS DB_MEMORY_LIMIT \
    DB_STARTUP_ATTEMPTS OFFLINE_CHECK_INTERVAL CONNECTIVITY_CHECK_INTERVAL \
    WEBSITE_CHECK_LOOP_INTERVAL NOTIFICATION_POLL_INTERVAL NOTIFICATION_BATCH_SIZE \
    DR_WORKER_INTERVAL AUDIT_RETENTION_CHECK_INTERVAL BACKUP_MAX_UPLOAD_BYTES \
    NOTIFICATION_SENT_RETENTION_DAYS NOTIFICATION_DEAD_RETENTION_DAYS

workdir="$(mktemp -d "${TMPDIR:-/tmp}/mirvmon-compose-upgrade.XXXXXX")"
suffix="$$-$RANDOM"
main_project="mirvmon-upgrade-main-$suffix"
fresh_project="mirvmon-upgrade-fresh-$suffix"
neg_net="mirvmon-upgrade-neg-net-$suffix"
neg_vol="mirvmon-upgrade-neg-vol-$suffix"
neg_perm_vol="mirvmon-upgrade-neg-perm-vol-$suffix"
neg_old="mirvmon-upgrade-neg-old-$suffix"
neg_db="mirvmon-upgrade-neg-db-$suffix"
neg_app1="mirvmon-upgrade-neg-app1-$suffix"
neg_app2="mirvmon-upgrade-neg-app2-$suffix"
neg_fail="mirvmon-upgrade-neg-fail-$suffix"
neg_interrupt="mirvmon-upgrade-neg-interrupt-$suffix"
neg_perm_old="mirvmon-upgrade-neg-perm-old-$suffix"
neg_perm_db="mirvmon-upgrade-neg-perm-db-$suffix"
neg_perm_app="mirvmon-upgrade-neg-perm-app-$suffix"
neg_nopath_app="mirvmon-upgrade-neg-nopath-app-$suffix"

main_old_env="$workdir/main-old.env"
main_new_env="$workdir/main-new.env"
fresh_env="$workdir/fresh.env"

compose_cmd() {
    local project="$1" envfile="$2" composefile="$3"
    shift 3
    docker compose -p "$project" --env-file "$envfile" -f "$composefile" "$@"
}

cleanup() {
    set +e
    if [ -f "$main_new_env" ]; then
        compose_cmd "$main_project" "$main_new_env" "$new_compose" \
            down --volumes --remove-orphans >/dev/null 2>&1
    fi
    if [ -f "$fresh_env" ]; then
        compose_cmd "$fresh_project" "$fresh_env" "$new_compose" \
            down --volumes --remove-orphans >/dev/null 2>&1
    fi
    for container in \
        "$neg_old" "$neg_db" "$neg_app1" "$neg_app2" "$neg_fail" "$neg_interrupt" \
        "$neg_perm_old" "$neg_perm_db" "$neg_perm_app" "$neg_nopath_app"; do
        docker rm -f "$container" >/dev/null 2>&1
    done
    docker volume rm "$neg_vol" "$neg_perm_vol" >/dev/null 2>&1
    docker network rm "$neg_net" >/dev/null 2>&1
    rm -rf "$workdir"
}
trap cleanup EXIT INT TERM

assert_eq() {
    local label="$1" expected="$2" actual="$3"
    if [ "$expected" != "$actual" ]; then
        echo "FAIL: $label: expected '$expected', got '$actual'" >&2
        exit 1
    fi
    echo "ok - $label"
}

assert_file_contains() {
    local label="$1" needle="$2" file="$3"
    if ! grep -Fq -- "$needle" "$file"; then
        echo "FAIL: $label: missing '$needle'" >&2
        exit 1
    fi
    echo "ok - $label"
}

compose_db_query() {
    local project="$1" envfile="$2" composefile="$3" sql="$4"
    printf '%s\n' "$sql" | compose_cmd "$project" "$envfile" "$composefile" \
        exec -T db sh -c \
        'PGPASSWORD="$POSTGRES_PASSWORD" psql -X -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -At'
}

container_volume_name() {
    local container="$1" destination="$2"
    docker inspect --format \
        "{{range .Mounts}}{{if eq .Destination \"$destination\"}}{{.Name}}{{end}}{{end}}" \
        "$container"
}

container_db_query() {
    local container="$1" sql="$2"
    printf '%s\n' "$sql" | docker exec -i "$container" sh -c \
        'PGPASSWORD="$POSTGRES_PASSWORD" psql -X -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -At'
}

wait_db_container() {
    local container="$1" attempt=0
    until docker exec "$container" sh -c \
        'head -1 /var/lib/postgresql/data/postmaster.pid | grep -qx 1 && pg_isready -U mirvmon -d mirvmon' \
        >/dev/null 2>&1; do
        attempt=$((attempt + 1))
        if [ "$attempt" -ge 90 ]; then
            docker logs "$container" >&2 || true
            echo "Database container $container did not become ready." >&2
            exit 1
        fi
        sleep 1
    done
}

wait_http_ready() {
    local base="$1" attempt=0
    until curl --silent --show-error --fail "$base/readyz" >/dev/null 2>&1; do
        attempt=$((attempt + 1))
        if [ "$attempt" -ge 120 ]; then
            echo "HTTP endpoint $base did not become ready." >&2
            exit 1
        fi
        sleep 1
    done
}

wait_container_ready() {
    local container="$1" attempt=0
    while [ "$attempt" -lt 120 ]; do
        if [ "$(docker inspect --format '{{.State.Running}}' "$container" 2>/dev/null || true)" != "true" ]; then
            echo "Container $container exited before becoming ready." >&2
            docker logs "$container" >&2 || true
            exit 1
        fi
        if docker exec "$container" curl --fail --silent --show-error \
            http://127.0.0.1:8080/readyz >/dev/null 2>&1; then
            return 0
        fi
        attempt=$((attempt + 1))
        sleep 1
    done
    echo "Container $container did not become ready." >&2
    docker logs "$container" >&2 || true
    exit 1
}

free_port() {
    python3 - <<'PY'
import socket
sock = socket.socket()
sock.bind(("127.0.0.1", 0))
print(sock.getsockname()[1])
sock.close()
PY
}

write_env_file() {
    local file="$1" app_image="$2" port="$3" app_key="$4" setup_token="$5" db_password="$6"
    cat > "$file" <<EOF
MIRVMON_IMAGE=$app_image
APP_BIND_ADDRESS=127.0.0.1
APP_PORT=$port
APP_TIMEZONE=UTC
PUBLIC_BASE_URL=
TRUSTED_PROXIES=private_ranges
SESSION_SECURE=0
APP_KEY=$app_key
SETUP_TOKEN=$setup_token
DB_NAME=mirvmon
DB_USERNAME=mirvmon
DB_PASSWORD=$db_password
APP_CPUS=1.0
APP_MEMORY_LIMIT=512m
DB_CPUS=1.0
DB_MEMORY_LIMIT=1g
DB_STARTUP_ATTEMPTS=60
OFFLINE_CHECK_INTERVAL=60
CONNECTIVITY_CHECK_INTERVAL=60
WEBSITE_CHECK_LOOP_INTERVAL=60
NOTIFICATION_POLL_INTERVAL=60
NOTIFICATION_BATCH_SIZE=20
DR_WORKER_INTERVAL=60
AUDIT_RETENTION_CHECK_INTERVAL=3600
BACKUP_MAX_UPLOAD_BYTES=8589934592
NOTIFICATION_SENT_RETENTION_DAYS=7
NOTIFICATION_DEAD_RETENTION_DAYS=30
EOF
    chmod 600 "$file"
}

csrf_name_from() {
    sed -n 's/.*name="csrf_name"[^>]*value="\([^"]*\)".*/\1/p' "$1" | sed -n '1p'
}

csrf_value_from() {
    sed -n 's/.*name="csrf_value"[^>]*value="\([^"]*\)".*/\1/p' "$1" | sed -n '1p'
}

http_get() {
    local base="$1" path="$2" file="$3" cookie_jar="$4"
    curl --silent --show-error --fail \
        --cookie "$cookie_jar" --cookie-jar "$cookie_jar" \
        --output "$file" "$base$path"
}

http_post_form() {
    local base="$1" path="$2" file="$3" cookie_jar="$4"
    shift 4
    local args=()
    for pair in "$@"; do
        args+=(--data-urlencode "$pair")
    done
    curl --silent --show-error \
        --cookie "$cookie_jar" --cookie-jar "$cookie_jar" \
        --output "$file" --write-out '%{http_code}' \
        "${args[@]}" "$base$path"
}

main_app_key="$(openssl rand -base64 32 | tr -d '\n')"
main_setup_token="$(openssl rand -hex 32)"
main_db_password="$(openssl rand -hex 24)"
main_port="$(free_port)"
write_env_file "$main_old_env" "$old_app_image" "$main_port" \
    "$main_app_key" "$main_setup_token" "$main_db_password"
write_env_file "$main_new_env" "$image" "$main_port" \
    "$main_app_key" "$main_setup_token" "$main_db_password"

echo "== 1. Old Compose v0.11.0 + TimescaleDB 2.28.3 on persistent volume =="
compose_cmd "$main_project" "$main_old_env" "$old_compose" up -d --wait
main_base="http://127.0.0.1:$main_port"
wait_http_ready "$main_base"
main_cookie_jar="$workdir/main-cookies.txt"
touch "$main_cookie_jar"
chmod 600 "$main_cookie_jar"
main_db_container="$(compose_cmd "$main_project" "$main_old_env" "$old_compose" ps -q db)"
main_app_container="$(compose_cmd "$main_project" "$main_old_env" "$old_compose" ps -q app)"
main_db_volume="$(container_volume_name "$main_db_container" "/var/lib/postgresql/data")"
main_app_volume="$(container_volume_name "$main_app_container" "/app/var")"
assert_eq "old database volume name" "${main_project}_db_data" "$main_db_volume"
assert_eq "old app_data volume name" "${main_project}_app_data" "$main_app_volume"

assert_eq "old TimescaleDB extension version" "2.28.3" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
old_pg_version="$(compose_db_query "$main_project" "$main_old_env" "$old_compose" "SHOW server_version;")"
case "$old_pg_version" in
    17.10*) echo "ok - old PostgreSQL $old_pg_version" ;;
    *)
        echo "FAIL: expected PostgreSQL 17.10, got $old_pg_version" >&2
        exit 1
        ;;
esac
assert_eq "old migration version" "041_service_activation_metadata.sql" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1;")"
assert_eq "old migration count" "41" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT count(*) FROM schema_migrations;")"

seed_sql="
CREATE TABLE upgrade_probe (id integer PRIMARY KEY, note text, created_at timestamptz NOT NULL DEFAULT now());
INSERT INTO upgrade_probe (id, note) VALUES (1, 'before-upgrade');
INSERT INTO servers (name, address) VALUES ('upgrade-probe', '127.0.0.1');
INSERT INTO metric_samples (sample_time, server_id, metric_id, sample_id, value)
SELECT now() - interval '2 days' - interval '1 hour', s.id, m.id,
       '11111111-1111-4111-8111-111111111111', 42.5
FROM servers s, metric_names m
WHERE s.name = 'upgrade-probe' AND m.name = 'cpu_load';
INSERT INTO process_snapshots (sample_time, server_id, sample_id, processes)
SELECT now() - interval '2 hours', s.id, '22222222-2222-4222-8222-222222222222',
       '[{\"pid\":1,\"name\":\"init\"}]'::jsonb
FROM servers s WHERE s.name = 'upgrade-probe';
CALL refresh_continuous_aggregate('metric_samples_hourly', now() - interval '4 days', now() - interval '1 hour');
CALL refresh_continuous_aggregate('metric_samples_daily', now() - interval '5 days', now() - interval '1 hour');
"
compose_db_query "$main_project" "$main_old_env" "$old_compose" "$seed_sql" >/dev/null
assert_eq "old metric sample stored" "42.5" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT value::text FROM metric_samples WHERE sample_id = '11111111-1111-4111-8111-111111111111';")"
assert_eq "old hypertables present" "metric_samples,process_snapshots,website_check_samples" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT string_agg(DISTINCT hypertable_name, ',' ORDER BY hypertable_name) FROM timescaledb_information.hypertables WHERE hypertable_name IN ('metric_samples', 'process_snapshots', 'website_check_samples');")"
assert_eq "old continuous aggregates present" "2" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT count(DISTINCT view_name) FROM timescaledb_information.continuous_aggregates WHERE view_name IN ('metric_samples_hourly', 'metric_samples_daily');")"
assert_eq "old hourly aggregate has data" "yes" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT CASE WHEN count(*) > 0 THEN 'yes' ELSE 'no' END FROM metric_samples_hourly;")"
assert_eq "old daily aggregate has data" "yes" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT CASE WHEN count(*) > 0 THEN 'yes' ELSE 'no' END FROM metric_samples_daily;")"

http_get "$main_base" "/setup" "$workdir/setup.html" "$main_cookie_jar"
csrf_name="$(csrf_name_from "$workdir/setup.html")"
csrf_value="$(csrf_value_from "$workdir/setup.html")"
if [ -z "$csrf_name" ] || [ -z "$csrf_value" ]; then
    echo "FAIL: setup CSRF token not found" >&2
    exit 1
fi
admin_password="Upgrade-Admin-$(openssl rand -hex 8)!A"
setup_code="$(http_post_form "$main_base" "/setup" "$workdir/setup-response.html" "$main_cookie_jar" \
    "csrf_name=$csrf_name" \
    "csrf_value=$csrf_value" \
    "setup_token=$main_setup_token" \
    "username=upgrade-admin" \
    "email=admin@example.test" \
    "password=$admin_password" \
    "password_confirmation=$admin_password")"
assert_eq "first administrator setup response" "302" "$setup_code"
http_get "$main_base" "/" "$workdir/home-old.html" "$main_cookie_jar"

http_get "$main_base" "/admin/notifications" "$workdir/notifications-old.html" "$main_cookie_jar"
csrf_name="$(csrf_name_from "$workdir/notifications-old.html")"
csrf_value="$(csrf_value_from "$workdir/notifications-old.html")"
if [ -z "$csrf_name" ] || [ -z "$csrf_value" ]; then
    echo "FAIL: notification settings CSRF token not found" >&2
    exit 1
fi
smtp_secret="smtp-upgrade-secret-$(openssl rand -hex 8)"
telegram_secret="tg-upgrade-secret-$(openssl rand -hex 8)"
save_code="$(http_post_form "$main_base" "/admin/notifications/save" \
    "$workdir/notifications-save.html" "$main_cookie_jar" \
    "csrf_name=$csrf_name" \
    "csrf_value=$csrf_value" \
    "email_enabled=1" \
    "smtp_host=smtp.example.test" \
    "smtp_port=587" \
    "smtp_username=upgrade-user" \
    "smtp_password=$smtp_secret" \
    "smtp_encryption=tls" \
    "smtp_from_email=monitor@example.test" \
    "smtp_recipients=ops@example.test" \
    "telegram_enabled=1" \
    "telegram_bot_token=$telegram_secret" \
    "telegram_chat_id=-1001234567890" \
    "cooldown_seconds=60" \
    "notify_on_warning=1" \
    "notify_on_critical=1")"
assert_eq "save notification settings response" "302" "$save_code"
assert_eq "old notification settings persisted" \
    "1|1|smtp.example.test|-1001234567890|1|1" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT CASE WHEN email_enabled THEN '1' ELSE '0' END || '|' || CASE WHEN telegram_enabled THEN '1' ELSE '0' END || '|' || smtp_host || '|' || telegram_chat_id || '|' || CASE WHEN smtp_password_encrypted IS NOT NULL THEN '1' ELSE '0' END || '|' || CASE WHEN telegram_bot_token_encrypted IS NOT NULL THEN '1' ELSE '0' END FROM notification_settings WHERE id = 1;")"
old_smtp_cipher="$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
    "SELECT encode(smtp_password_encrypted, 'hex') FROM notification_settings WHERE id = 1;")"
old_telegram_cipher="$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
    "SELECT encode(telegram_bot_token_encrypted, 'hex') FROM notification_settings WHERE id = 1;")"
assert_eq "smtp secret stored encrypted" "0" \
    "$(compose_db_query "$main_project" "$main_old_env" "$old_compose" \
        "SELECT CASE WHEN position(convert_to('$smtp_secret', 'UTF8') in smtp_password_encrypted) > 0 THEN 1 ELSE 0 END FROM notification_settings WHERE id = 1;")"

echo "== 2. Normal Compose redeploy to candidate image + TimescaleDB 2.28.5 =="
compose_cmd "$main_project" "$main_new_env" "$new_compose" up -d --wait
wait_http_ready "$main_base"
main_db_container_after="$(compose_cmd "$main_project" "$main_new_env" "$new_compose" ps -q db)"
main_app_container_after="$(compose_cmd "$main_project" "$main_new_env" "$new_compose" ps -q app)"
assert_eq "database volume preserved across redeploy" "$main_db_volume" \
    "$(container_volume_name "$main_db_container_after" "/var/lib/postgresql/data")"
assert_eq "app_data volume preserved across redeploy" "$main_app_volume" \
    "$(container_volume_name "$main_app_container_after" "/app/var")"
compose_cmd "$main_project" "$main_new_env" "$new_compose" logs app \
    > "$workdir/app-upgrade.log" 2>&1
assert_file_contains "automatic extension update logged" \
    "Updated TimescaleDB extension 2.28.3 -> 2.28.5." "$workdir/app-upgrade.log"

assert_eq "new TimescaleDB extension version" "2.28.5" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
new_pg_version="$(compose_db_query "$main_project" "$main_new_env" "$new_compose" "SHOW server_version;")"
case "$new_pg_version" in
    17.12*) echo "ok - new PostgreSQL $new_pg_version" ;;
    *)
        echo "FAIL: expected PostgreSQL 17.12, got $new_pg_version" >&2
        exit 1
        ;;
esac
assert_eq "new migration version" "044_storage_identity_transition_tuple.sql" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1;")"
assert_eq "new migration count" "44" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT count(*) FROM schema_migrations;")"
assert_eq "old marker data preserved" "before-upgrade" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT note FROM upgrade_probe WHERE id = 1;")"
assert_eq "old server row preserved" "upgrade-probe|127.0.0.1" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT name || '|' || address FROM servers WHERE name = 'upgrade-probe';")"
assert_eq "old metric sample preserved" "42.5" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT value::text FROM metric_samples WHERE sample_id = '11111111-1111-4111-8111-111111111111';")"
assert_eq "old process snapshot preserved" "init" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT processes->0->>'name' FROM process_snapshots WHERE sample_id = '22222222-2222-4222-8222-222222222222';")"
assert_eq "hypertables preserved after upgrade" "metric_samples,process_snapshots,storage_health_samples,website_check_samples" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT string_agg(DISTINCT hypertable_name, ',' ORDER BY hypertable_name) FROM timescaledb_information.hypertables WHERE hypertable_name IN ('metric_samples', 'process_snapshots', 'website_check_samples', 'storage_health_samples');")"
assert_eq "continuous aggregates preserved after upgrade" "2" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT count(DISTINCT view_name) FROM timescaledb_information.continuous_aggregates WHERE view_name IN ('metric_samples_hourly', 'metric_samples_daily');")"
assert_eq "hourly aggregate data preserved after upgrade" "yes" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT CASE WHEN count(*) > 0 THEN 'yes' ELSE 'no' END FROM metric_samples_hourly;")"
assert_eq "daily aggregate data preserved after upgrade" "yes" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT CASE WHEN count(*) > 0 THEN 'yes' ELSE 'no' END FROM metric_samples_daily;")"

compose_db_query "$main_project" "$main_new_env" "$new_compose" \
    "INSERT INTO metric_samples (sample_time, server_id, metric_id, sample_id, value)
     SELECT now() - interval '5 minutes', s.id, m.id,
            '33333333-3333-4333-8333-333333333333', 43.75
     FROM servers s, metric_names m
     WHERE s.name = 'upgrade-probe' AND m.name = 'cpu_load';" >/dev/null
assert_eq "new metric sample written after upgrade" "43.75" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT value::text FROM metric_samples WHERE sample_id = '33333333-3333-4333-8333-333333333333';")"
assert_eq "old and new metric samples present" "2" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT count(*) FROM metric_samples WHERE sample_id IN ('11111111-1111-4111-8111-111111111111', '33333333-3333-4333-8333-333333333333');")"
assert_eq "readyz after upgrade" "ready" \
    "$(curl --silent --show-error --fail "$main_base/readyz")"
assert_eq "livez after upgrade" "alive" \
    "$(curl --silent --show-error --fail "$main_base/livez")"

assert_eq "notification settings preserved after upgrade" \
    "1|1|smtp.example.test|-1001234567890|1|1" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT CASE WHEN email_enabled THEN '1' ELSE '0' END || '|' || CASE WHEN telegram_enabled THEN '1' ELSE '0' END || '|' || smtp_host || '|' || telegram_chat_id || '|' || CASE WHEN smtp_password_encrypted IS NOT NULL THEN '1' ELSE '0' END || '|' || CASE WHEN telegram_bot_token_encrypted IS NOT NULL THEN '1' ELSE '0' END FROM notification_settings WHERE id = 1;")"
assert_eq "smtp ciphertext unchanged" "$old_smtp_cipher" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT encode(smtp_password_encrypted, 'hex') FROM notification_settings WHERE id = 1;")"
assert_eq "telegram ciphertext unchanged" "$old_telegram_cipher" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT encode(telegram_bot_token_encrypted, 'hex') FROM notification_settings WHERE id = 1;")"
assert_eq "administrator account preserved" "upgrade-admin|admin|1" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT username || '|' || role || '|' || CASE WHEN is_active THEN '1' ELSE '0' END FROM users WHERE username = 'upgrade-admin';")"

http_get "$main_base" "/admin/notifications" "$workdir/notifications-after.html" "$main_cookie_jar"
assert_file_contains "existing session and settings page survive upgrade" \
    "smtp.example.test" "$workdir/notifications-after.html"
new_cookie_jar="$workdir/new-login-cookies.txt"
touch "$new_cookie_jar"
chmod 600 "$new_cookie_jar"
http_get "$main_base" "/login" "$workdir/login.html" "$new_cookie_jar"
csrf_name="$(csrf_name_from "$workdir/login.html")"
csrf_value="$(csrf_value_from "$workdir/login.html")"
if [ -z "$csrf_name" ] || [ -z "$csrf_value" ]; then
    echo "FAIL: login CSRF token not found" >&2
    exit 1
fi
login_code="$(http_post_form "$main_base" "/login" "$workdir/login-response.html" "$new_cookie_jar" \
    "csrf_name=$csrf_name" \
    "csrf_value=$csrf_value" \
    "username=upgrade-admin" \
    "password=$admin_password")"
assert_eq "administrator login after upgrade" "302" "$login_code"
http_get "$main_base" "/admin/notifications" "$workdir/notifications-login.html" "$new_cookie_jar"
assert_file_contains "settings accessible with preserved credentials" \
    "smtp.example.test" "$workdir/notifications-login.html"

cat > "$workdir/check-secrets.php" <<'PHP'
<?php

declare(strict_types=1);

require '/app/vendor/autoload.php';

use App\Database\ConnectionFactory;
use App\Repositories\NotificationSettingsRepository;
use App\Security\SecretCipher;

$pdo = ConnectionFactory::fromEnvironment();
$key = base64_decode((string) getenv('APP_KEY'), true);
if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
    fwrite(STDERR, "APP_KEY is invalid.\n");
    exit(1);
}
$settings = (new NotificationSettingsRepository($pdo, new SecretCipher($key)))->getForDelivery();
if (
    ($settings['smtp_password'] ?? null) !== getenv('EXPECTED_SMTP_SECRET')
    || ($settings['telegram_bot_token'] ?? null) !== getenv('EXPECTED_TELEGRAM_SECRET')
) {
    fwrite(STDERR, "Notification secret decryption mismatch.\n");
    exit(1);
}
echo "secrets-ok\n";
PHP
compose_cmd "$main_project" "$main_new_env" "$new_compose" \
    exec -T app sh -c 'cat > /tmp/check-secrets.php' < "$workdir/check-secrets.php"
decrypt_result="$(compose_cmd "$main_project" "$main_new_env" "$new_compose" \
    exec -T -e EXPECTED_SMTP_SECRET="$smtp_secret" \
    -e EXPECTED_TELEGRAM_SECRET="$telegram_secret" \
    app php /tmp/check-secrets.php)"
assert_eq "APP_KEY decrypts preserved notification secrets" "secrets-ok" "$decrypt_result"

compose_cmd "$main_project" "$main_new_env" "$new_compose" logs app db \
    > "$workdir/main-logs.txt" 2>&1 || true
for secret_name in main_app_key main_setup_token main_db_password admin_password smtp_secret telegram_secret; do
    secret_value="${!secret_name}"
    if grep -Fq -- "$secret_value" "$workdir/main-logs.txt"; then
        echo "FAIL: $secret_name leaked into container logs" >&2
        exit 1
    fi
done
echo "ok - no secrets in application or database logs"

echo "== 3. Repeated redeploy with current extension version =="
compose_cmd "$main_project" "$main_new_env" "$new_compose" up -d --force-recreate --wait
wait_http_ready "$main_base"
assert_eq "repeated redeploy extension version" "2.28.5" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "repeated redeploy migration count" "44" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT count(*) FROM schema_migrations;")"
assert_eq "repeated redeploy marker data" "before-upgrade" \
    "$(compose_db_query "$main_project" "$main_new_env" "$new_compose" \
        "SELECT note FROM upgrade_probe WHERE id = 1;")"
assert_eq "repeated redeploy readyz" "ready" \
    "$(curl --silent --show-error --fail "$main_base/readyz")"
compose_cmd "$main_project" "$main_new_env" "$new_compose" logs app \
    > "$workdir/app-redeploy.log" 2>&1
assert_file_contains "repeated redeploy reports current extension" \
    "already current" "$workdir/app-redeploy.log"

echo "== 4. Fresh install =="
fresh_app_key="$(openssl rand -base64 32 | tr -d '\n')"
fresh_setup_token="$(openssl rand -hex 32)"
fresh_db_password="$(openssl rand -hex 24)"
fresh_port="$(free_port)"
write_env_file "$fresh_env" "$image" "$fresh_port" \
    "$fresh_app_key" "$fresh_setup_token" "$fresh_db_password"
compose_cmd "$fresh_project" "$fresh_env" "$new_compose" up -d --wait
fresh_base="http://127.0.0.1:$fresh_port"
wait_http_ready "$fresh_base"
assert_eq "fresh install extension version" "2.28.5" \
    "$(compose_db_query "$fresh_project" "$fresh_env" "$new_compose" \
        "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "fresh install migration count" "44" \
    "$(compose_db_query "$fresh_project" "$fresh_env" "$new_compose" \
        "SELECT count(*) FROM schema_migrations;")"
assert_eq "fresh install readyz" "ready" \
    "$(curl --silent --show-error --fail "$fresh_base/readyz")"
compose_cmd "$fresh_project" "$fresh_env" "$new_compose" logs app \
    > "$workdir/app-fresh.log" 2>&1
if ! grep -Eq 'already current|not installed yet' "$workdir/app-fresh.log"; then
    echo "FAIL: fresh install did not report an idempotent extension state" >&2
    exit 1
fi
echo "ok - fresh install reports idempotent extension state"

echo "== 5. Timeout, interruption, retry and concurrent starts =="
neg_app_key="$(openssl rand -base64 32 | tr -d '\n')"
neg_setup_token="$(openssl rand -hex 32)"
neg_db_password="$(openssl rand -hex 24)"
neg_app_env=(
    -e APP_ENV=production
    -e "APP_KEY=$neg_app_key"
    -e "SETUP_TOKEN=$neg_setup_token"
    -e APP_TIMEZONE=UTC
    -e SESSION_SECURE=0
    -e DB_HOST=db
    -e DB_PORT=5432
    -e DB_NAME=mirvmon
    -e DB_USERNAME=mirvmon
    -e "DB_PASSWORD=$neg_db_password"
    -e DB_SSLMODE=disable
    -e DB_STARTUP_ATTEMPTS=10
    -e OFFLINE_CHECK_INTERVAL=60
    -e CONNECTIVITY_CHECK_INTERVAL=60
    -e WEBSITE_CHECK_LOOP_INTERVAL=60
    -e NOTIFICATION_POLL_INTERVAL=60
    -e DR_WORKER_INTERVAL=60
    -e AUDIT_RETENTION_CHECK_INTERVAL=3600
)
docker network create "$neg_net" >/dev/null
docker volume create "$neg_vol" >/dev/null
docker run -d --name "$neg_old" --network "$neg_net" --network-alias db \
    -v "${neg_vol}:/var/lib/postgresql/data" \
    -e POSTGRES_USER=mirvmon \
    -e POSTGRES_PASSWORD="$neg_db_password" \
    -e POSTGRES_DB=mirvmon \
    -e TIMESCALEDB_TELEMETRY=off \
    "$old_db_image" >/dev/null
wait_db_container "$neg_old"
container_db_query "$neg_old" \
    "CREATE TABLE upgrade_probe (id integer PRIMARY KEY, note text);
     INSERT INTO upgrade_probe VALUES (1, 'safe');" >/dev/null
docker stop -t 60 "$neg_old" >/dev/null
docker rm "$neg_old" >/dev/null
docker run -d --name "$neg_db" --network "$neg_net" --network-alias db \
    -v "${neg_vol}:/var/lib/postgresql/data" \
    -e POSTGRES_USER=mirvmon \
    -e POSTGRES_PASSWORD="$neg_db_password" \
    -e POSTGRES_DB=mirvmon \
    -e TIMESCALEDB_TELEMETRY=off \
    "$new_db_image" >/dev/null
wait_db_container "$neg_db"
assert_eq "negative fixture starts at old extension" "2.28.3" \
    "$(container_db_query "$neg_db" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "negative fixture marker stored" "safe" \
    "$(container_db_query "$neg_db" "SELECT note FROM upgrade_probe WHERE id = 1;")"

cat > "$workdir/upgrade-lock.sql" <<'SQL'
BEGIN;
SELECT oid FROM pg_extension WHERE extname = 'timescaledb' FOR UPDATE;
SELECT pg_sleep(300);
ROLLBACK;
SQL
docker cp "$workdir/upgrade-lock.sql" "$neg_db":/tmp/upgrade-lock.sql
docker exec -d -e PGAPPNAME=mirvmon-upgrade-lock "$neg_db" sh -c \
    'PGPASSWORD="$POSTGRES_PASSWORD" psql -X -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -At -f /tmp/upgrade-lock.sql'
lock_waiters=0
for _ in $(seq 1 30); do
    lock_waiters="$(container_db_query "$neg_db" \
        "SELECT count(*) FROM pg_stat_activity WHERE application_name = 'mirvmon-upgrade-lock' AND state = 'active';")"
    if [ "$lock_waiters" = "1" ]; then
        break
    fi
    sleep 1
done
assert_eq "extension row lock holder active" "1" "$lock_waiters"
sleep 1

set +e
timeout 60 docker run --name "$neg_fail" --network "$neg_net" \
    -e TIMESCALEDB_UPGRADE_LOCK_TIMEOUT_MS=1000 \
    "${neg_app_env[@]}" "$image" > "$workdir/lock-timeout.log" 2>&1
lock_timeout_rc=$?
set -e
docker rm -f "$neg_fail" >/dev/null 2>&1 || true
if [ "$lock_timeout_rc" -eq 0 ] || [ "$lock_timeout_rc" -eq 124 ]; then
    echo "FAIL: lock timeout attempt exited with unexpected status $lock_timeout_rc" >&2
    exit 1
fi
echo "ok - lock timeout attempt failed closed (exit $lock_timeout_rc)"
assert_file_contains "lock timeout diagnosis" \
    "timed out waiting for a database lock" "$workdir/lock-timeout.log"
assert_file_contains "lock timeout rollback diagnosis" \
    "rolled the statement back" "$workdir/lock-timeout.log"
assert_file_contains "lock timeout observed state diagnosis" \
    "Observed installed extension version after failure: 2.28.3." "$workdir/lock-timeout.log"
assert_eq "extension unchanged after lock timeout" "2.28.3" \
    "$(container_db_query "$neg_db" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "marker unchanged after lock timeout" "safe" \
    "$(container_db_query "$neg_db" "SELECT note FROM upgrade_probe WHERE id = 1;")"
assert_eq "no migration table after lock timeout" "0" \
    "$(container_db_query "$neg_db" "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'schema_migrations';")"

docker run -d --name "$neg_interrupt" --network "$neg_net" \
    "${neg_app_env[@]}" "$image" >/dev/null
sleep 3
assert_eq "interrupted container still running while waiting on lock" "true" \
    "$(docker inspect --format '{{.State.Running}}' "$neg_interrupt")"
docker rm -f "$neg_interrupt" >/dev/null
assert_eq "extension unchanged after interruption" "2.28.3" \
    "$(container_db_query "$neg_db" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "no migration table after interruption" "0" \
    "$(container_db_query "$neg_db" "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'schema_migrations';")"

docker run -d --name "$neg_app1" --network "$neg_net" \
    "${neg_app_env[@]}" "$image" >/dev/null
docker run -d --name "$neg_app2" --network "$neg_net" \
    "${neg_app_env[@]}" "$image" >/dev/null
waiting_alters=0
for _ in $(seq 1 60); do
    for container in "$neg_app1" "$neg_app2"; do
        if [ "$(docker inspect --format '{{.State.Running}}' "$container" 2>/dev/null || true)" != "true" ]; then
            echo "FAIL: concurrent container $container exited before upgrade lock release" >&2
            docker logs "$container" >&2 || true
            exit 1
        fi
    done
    waiting_alters="$(container_db_query "$neg_db" \
        "SELECT count(*) FROM pg_stat_activity WHERE state = 'active' AND query LIKE 'ALTER EXTENSION timescaledb%';")"
    if [ "$waiting_alters" -ge 2 ] 2>/dev/null; then
        break
    fi
    sleep 1
done
assert_eq "two concurrent app containers wait on ALTER EXTENSION" "2" "$waiting_alters"
container_db_query "$neg_db" \
    "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = 'mirvmon-upgrade-lock';" >/dev/null
wait_container_ready "$neg_app1"
wait_container_ready "$neg_app2"
assert_eq "extension after concurrent starts" "2.28.5" \
    "$(container_db_query "$neg_db" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "migrations after concurrent starts" "44" \
    "$(container_db_query "$neg_db" "SELECT count(*) FROM schema_migrations;")"
assert_eq "marker preserved after concurrent starts" "safe" \
    "$(container_db_query "$neg_db" "SELECT note FROM upgrade_probe WHERE id = 1;")"
assert_eq "concurrent app1 readyz" "ready" \
    "$(docker exec "$neg_app1" curl --fail --silent --show-error http://127.0.0.1:8080/readyz)"
assert_eq "concurrent app2 readyz" "ready" \
    "$(docker exec "$neg_app2" curl --fail --silent --show-error http://127.0.0.1:8080/readyz)"

echo "== 6. Missing ALTER privilege and unsupported extension state =="
docker rm -f "$neg_app1" "$neg_app2" "$neg_db" >/dev/null
docker volume rm "$neg_vol" >/dev/null
perm_db_password="$(openssl rand -hex 24)"
limited_password="$(openssl rand -hex 16)"
docker volume create "$neg_perm_vol" >/dev/null
docker run -d --name "$neg_perm_old" --network "$neg_net" --network-alias db \
    -v "${neg_perm_vol}:/var/lib/postgresql/data" \
    -e POSTGRES_USER=mirvmon \
    -e POSTGRES_PASSWORD="$perm_db_password" \
    -e POSTGRES_DB=mirvmon \
    -e TIMESCALEDB_TELEMETRY=off \
    "$old_db_image" >/dev/null
wait_db_container "$neg_perm_old"
container_db_query "$neg_perm_old" \
    "CREATE TABLE upgrade_probe (id integer PRIMARY KEY, note text);
     INSERT INTO upgrade_probe VALUES (1, 'safe');" >/dev/null
docker stop -t 60 "$neg_perm_old" >/dev/null
docker rm "$neg_perm_old" >/dev/null
docker run -d --name "$neg_perm_db" --network "$neg_net" --network-alias db \
    -v "${neg_perm_vol}:/var/lib/postgresql/data" \
    -e POSTGRES_USER=mirvmon \
    -e POSTGRES_PASSWORD="$perm_db_password" \
    -e POSTGRES_DB=mirvmon \
    -e TIMESCALEDB_TELEMETRY=off \
    "$new_db_image" >/dev/null
wait_db_container "$neg_perm_db"
container_db_query "$neg_perm_db" \
    "CREATE ROLE app_limited LOGIN PASSWORD '$limited_password';
     GRANT CONNECT ON DATABASE mirvmon TO app_limited;" >/dev/null
perm_common_env=(
    -e APP_ENV=production
    -e "APP_KEY=$neg_app_key"
    -e "SETUP_TOKEN=$neg_setup_token"
    -e APP_TIMEZONE=UTC
    -e SESSION_SECURE=0
    -e DB_HOST=db
    -e DB_PORT=5432
    -e DB_NAME=mirvmon
    -e DB_SSLMODE=disable
    -e DB_STARTUP_ATTEMPTS=10
    -e OFFLINE_CHECK_INTERVAL=60
    -e CONNECTIVITY_CHECK_INTERVAL=60
    -e WEBSITE_CHECK_LOOP_INTERVAL=60
    -e NOTIFICATION_POLL_INTERVAL=60
    -e DR_WORKER_INTERVAL=60
    -e AUDIT_RETENTION_CHECK_INTERVAL=3600
)
perm_admin_env=("${perm_common_env[@]}" -e DB_USERNAME=mirvmon -e "DB_PASSWORD=$perm_db_password")
perm_limited_env=("${perm_common_env[@]}" -e DB_USERNAME=app_limited -e "DB_PASSWORD=$limited_password")

set +e
timeout 60 docker run --name "$neg_perm_app" --network "$neg_net" \
    "${perm_limited_env[@]}" "$image" > "$workdir/permission.log" 2>&1
permission_rc=$?
set -e
docker rm -f "$neg_perm_app" >/dev/null 2>&1 || true
if [ "$permission_rc" -eq 0 ] || [ "$permission_rc" -eq 124 ]; then
    echo "FAIL: missing ALTER privilege attempt exited with unexpected status $permission_rc" >&2
    exit 1
fi
echo "ok - missing ALTER privilege failed closed (exit $permission_rc)"
assert_file_contains "missing ALTER privilege diagnosis" \
    'database role "app_limited" cannot update extension "timescaledb"' \
    "$workdir/permission.log"
assert_file_contains "missing ALTER privilege owner diagnosis" \
    "extension owner" "$workdir/permission.log"
assert_file_contains "missing ALTER privilege superuser guidance" \
    "superuser" "$workdir/permission.log"
if grep -Fq -- "$limited_password" "$workdir/permission.log"; then
    echo "FAIL: limited role password leaked into logs" >&2
    exit 1
fi
assert_eq "extension unchanged after missing privilege" "2.28.3" \
    "$(container_db_query "$neg_perm_db" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "marker unchanged after missing privilege" "safe" \
    "$(container_db_query "$neg_perm_db" "SELECT note FROM upgrade_probe WHERE id = 1;")"
assert_eq "no migration table after missing privilege" "0" \
    "$(container_db_query "$neg_perm_db" "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'schema_migrations';")"

# Simulate a database image without an update path from the installed
# extension version by moving the update script inside the ephemeral container.
docker exec -u 0 "$neg_perm_db" sh -c \
    'mkdir -p /tmp/ts-extension-backup && mv /usr/local/share/postgresql/extension/timescaledb--2.28.3--*.sql /tmp/ts-extension-backup/'
assert_eq "unsupported fixture has no update path" "0" \
    "$(container_db_query "$neg_perm_db" \
        "SELECT count(*) FROM pg_extension_update_paths('timescaledb') WHERE source = '2.28.3' AND target = '2.28.5' AND path IS NOT NULL;")"
set +e
timeout 60 docker run --name "$neg_nopath_app" --network "$neg_net" \
    "${perm_admin_env[@]}" "$image" > "$workdir/no-path.log" 2>&1
no_path_rc=$?
set -e
docker rm -f "$neg_nopath_app" >/dev/null 2>&1 || true
if [ "$no_path_rc" -eq 0 ] || [ "$no_path_rc" -eq 124 ]; then
    echo "FAIL: unsupported update path attempt exited with unexpected status $no_path_rc" >&2
    exit 1
fi
echo "ok - unsupported update path failed closed (exit $no_path_rc)"
assert_file_contains "unsupported update path diagnosis" \
    "no supported TimescaleDB extension update path from 2.28.3 to 2.28.5" \
    "$workdir/no-path.log"
assert_eq "extension unchanged after unsupported path" "2.28.3" \
    "$(container_db_query "$neg_perm_db" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
assert_eq "marker unchanged after unsupported path" "safe" \
    "$(container_db_query "$neg_perm_db" "SELECT note FROM upgrade_probe WHERE id = 1;")"
assert_eq "no migration table after unsupported path" "0" \
    "$(container_db_query "$neg_perm_db" \
        "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'schema_migrations';")"

echo "Compose v0.11.0 / TimescaleDB 2.28.3 -> 2.28.5 acceptance PASS"
