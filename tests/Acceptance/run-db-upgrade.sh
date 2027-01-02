#!/bin/sh
set -eu

image="${MIRVMON_IMAGE:-mirvmon:test}"
old_db_image="timescale/timescaledb:2.28.3-pg17@sha256:9372c578c11ea83c56e4a8f7af6ec4156646722d270f5ade79559ccb101161a9"
new_db_image="timescale/timescaledb:2.28.5-pg17@sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135"
suffix="$$"
network="mirvmon-db-upgrade-net-${suffix}"
volume="mirvmon-db-upgrade-data-${suffix}"
old_container="mirvmon-db-upgrade-old-${suffix}"
new_container="mirvmon-db-upgrade-new-${suffix}"
password="upgrade-${suffix}-$(openssl rand -hex 12)"
database="mirvmon"

cleanup() {
    docker rm -f "$old_container" "$new_container" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
    docker volume rm "$volume" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

wait_for_db() {
    container="$1"
    attempt=0
    until docker exec "$container" sh -c \
        'head -1 /var/lib/postgresql/data/postmaster.pid | grep -qx 1 && pg_isready -U mirvmon -d mirvmon' \
        >/dev/null 2>&1; do
        attempt=$((attempt + 1))
        if [ "$attempt" -ge 90 ]; then
            docker logs "$container" >&2 || true
            echo "Database $container did not become ready." >&2
            exit 1
        fi
        sleep 1
    done
}

start_db() {
    container="$1"
    db_image="$2"
    docker run -d --name "$container" --network "$network" --network-alias db \
        -v "${volume}:/var/lib/postgresql/data" \
        -e POSTGRES_USER=mirvmon \
        -e POSTGRES_PASSWORD="$password" \
        -e POSTGRES_DB="$database" \
        -e TIMESCALEDB_TELEMETRY=off \
        "$db_image" >/dev/null
    wait_for_db "$container"
}

psql_query() {
    container="$1"
    query="$2"
    docker exec -e PGPASSWORD="$password" "$container" \
        psql -U mirvmon -d "$database" -v ON_ERROR_STOP=1 -Atc "$query"
}

run_migrate() {
    docker run --rm --network "$network" --entrypoint php \
        -e DB_HOST=db \
        -e DB_PORT=5432 \
        -e DB_NAME="$database" \
        -e DB_USERNAME=mirvmon \
        -e DB_PASSWORD="$password" \
        -e DB_SSLMODE=disable \
        "$image" /app/bin/migrate
}

docker network create "$network" >/dev/null
start_db "$old_container" "$old_db_image"

old_pg_version="$(psql_query "$old_container" 'SHOW server_version;')"
old_extension="$(psql_query "$old_container" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
[ "$old_extension" = "2.28.3" ] || {
    echo "Expected old TimescaleDB extension 2.28.3, got $old_extension" >&2
    exit 1
}
run_migrate
migrations_before="$(psql_query "$old_container" 'SELECT count(*) FROM schema_migrations;')"
hypertables_before="$(psql_query "$old_container" "SELECT count(*) FROM timescaledb_information.hypertables;")"
psql_query "$old_container" \
    "CREATE TABLE upgrade_probe (id integer PRIMARY KEY, note text, created_at timestamptz); INSERT INTO upgrade_probe VALUES (1, 'before-upgrade', '2027-01-02T00:00:00Z');" \
    >/dev/null

docker stop -t 60 "$old_container" >/dev/null
docker rm "$old_container" >/dev/null
start_db "$new_container" "$new_db_image"

new_pg_version="$(psql_query "$new_container" 'SHOW server_version;')"
case "$new_pg_version" in
    17.12*) ;;
    *)
        echo "Expected PostgreSQL 17.12, got $new_pg_version" >&2
        exit 1
        ;;
esac
probe_before_extension_update="$(psql_query "$new_container" 'SELECT note FROM upgrade_probe WHERE id = 1;')"
[ "$probe_before_extension_update" = "before-upgrade" ] || {
    echo "Probe data changed after new database image start." >&2
    exit 1
}
extension_before_update="$(psql_query "$new_container" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
psql_query "$new_container" 'ALTER EXTENSION timescaledb UPDATE;' >/dev/null
extension_after_update="$(psql_query "$new_container" "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb';")"
[ "$extension_after_update" = "2.28.5" ] || {
    echo "Expected TimescaleDB extension 2.28.5 after update, got $extension_after_update" >&2
    exit 1
}
migrations_after="$(psql_query "$new_container" 'SELECT count(*) FROM schema_migrations;')"
hypertables_after="$(psql_query "$new_container" "SELECT count(*) FROM timescaledb_information.hypertables;")"
probe_after="$(psql_query "$new_container" 'SELECT note FROM upgrade_probe WHERE id = 1;')"
[ "$migrations_before" = "$migrations_after" ] || {
    echo "Migration count changed unexpectedly: $migrations_before -> $migrations_after" >&2
    exit 1
}
[ "$hypertables_before" = "$hypertables_after" ] || {
    echo "Hypertable count changed unexpectedly: $hypertables_before -> $hypertables_after" >&2
    exit 1
}
[ "$probe_after" = "before-upgrade" ] || {
    echo "Probe data missing after extension update." >&2
    exit 1
}
run_migrate
migrations_final="$(psql_query "$new_container" 'SELECT count(*) FROM schema_migrations;')"
[ "$migrations_before" = "$migrations_final" ] || {
    echo "Migrations changed after post-upgrade app check." >&2
    exit 1
}
# A real server row and metric sample exercise application tables after upgrade.
psql_query "$new_container" \
    "INSERT INTO servers (name, address) VALUES ('upgrade-probe', '127.0.0.1'); INSERT INTO metric_samples (sample_time, server_id, metric_id, sample_id, value) SELECT '2027-01-02T00:00:00Z', s.id, m.id, '00000000-0000-0000-0000-000000000001', 42.5 FROM servers s CROSS JOIN metric_names m WHERE s.name = 'upgrade-probe' ORDER BY m.id LIMIT 1;" \
    >/dev/null
sample_value="$(psql_query "$new_container" "SELECT ms.value FROM metric_samples ms JOIN servers s ON s.id = ms.server_id WHERE s.name = 'upgrade-probe' ORDER BY ms.sample_time DESC LIMIT 1;")"
[ "$sample_value" = "42.5" ] || {
    echo "Real metric sample insert/read failed after upgrade: $sample_value" >&2
    exit 1
}
printf 'DB upgrade PASS: PG %s -> %s; extension %s -> %s (pre-update image start %s); migrations=%s; hypertables=%s; probe=ok\n' \
    "$old_pg_version" "$new_pg_version" "$old_extension" "$extension_after_update" "$extension_before_update" "$migrations_final" "$hypertables_after"
