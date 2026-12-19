#!/bin/sh
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
TEST_DIR="$ROOT/tests/integration"
PROJECT=apc-nc35-integration
RUNTIME_ROOT="${TMPDIR:-/tmp}/apc-nc35-integration-${UID:-$(id -u)}"
MARKER="$RUNTIME_ROOT/.apc-integration-owned"
COMPOSE_FILE="$TEST_DIR/compose.yaml"
APP_DIR="$RUNTIME_ROOT/stage/apple_photos_connector"
DB_PASSWORD=${APC_IT_DB_PASSWORD:-apc-it-database-only}
ADMIN_PASSWORD=${APC_IT_ADMIN_PASSWORD:-apc-it-admin-only}
OWNER_PASSWORD=${APC_IT_OWNER_PASSWORD:-apc-it-owner-only}
SECOND_PASSWORD=${APC_IT_SECOND_PASSWORD:-apc-it-second-only}
TEST_BASE_URL=${APC_IT_TEST_URL:-http://127.0.0.1:${APC_IT_HTTP_PORT:-18835}}
export APC_IT_APP_DIR="$APP_DIR" APC_IT_DB_PASSWORD="$DB_PASSWORD"
export APC_IT_ADMIN_PASSWORD="$ADMIN_PASSWORD"
export APC_IT_OWNER_PASSWORD="$OWNER_PASSWORD" APC_IT_SECOND_PASSWORD="$SECOND_PASSWORD"

usage() {
    cat <<'EOF'
Usage: tests/integration/run.sh {up|smoke|performance|large-file|refresh-source|status|down|clean}

  up           Build the app package in /tmp, start isolated NC35/PostgreSQL,
               install the app and enable cron mode.
  smoke        Run regressions in the test container and real HTTP/API/background-job checks.
  performance  Run the 100/1,000/4,999/5,001-file synthetic directory checks.
  large-file   Upload 256 MiB + 1 byte and verify hashDeferred behavior.
  refresh-source  Rebuild the staged app package while its web container is stopped.
  status       Show only this integration project's containers and image IDs.
  down         Stop/remove this project's containers; retain named test volumes.
  clean        After typed confirmation, remove only this project's containers,
               named volumes, and marked /tmp package staging directory.

Passwords default to synthetic test-only values. Override with APC_IT_* variables.
EOF
}

fail() { echo "ERROR: $*" >&2; exit 1; }

docker_check() {
    command -v docker >/dev/null 2>&1 || fail 'Docker is not installed or not on PATH.'
    docker compose version >/dev/null 2>&1 || fail 'Docker Compose v2 is not available.'
    docker info >/dev/null 2>&1 || fail 'The Docker daemon is not available to this user.'
}

compose() {
    APC_IT_APP_DIR="$APP_DIR" APC_IT_DB_PASSWORD="$DB_PASSWORD" \
    APC_IT_ADMIN_PASSWORD="$ADMIN_PASSWORD" \
        docker compose --project-name "$PROJECT" -f "$COMPOSE_FILE" "$@"
}

runtime_marker_valid() {
    [ ! -L "$RUNTIME_ROOT" ] || return 1
    [ ! -L "$MARKER" ] || return 1
    [ -f "$MARKER" ] || return 1
    [ "$(sed -n '1p' "$MARKER")" = "repo=$ROOT" ] || return 1
    [ "$(sed -n '2p' "$MARKER")" = "owner=$(id -u)" ] || return 1
}

prepare_app() {
    if [ -e "$RUNTIME_ROOT" ]; then
        runtime_marker_valid || fail "Refusing to touch unmarked runtime path: $RUNTIME_ROOT"
        [ -d "$RUNTIME_ROOT" ] || fail "Runtime path is not a directory: $RUNTIME_ROOT"
    else
        mkdir -m 700 "$RUNTIME_ROOT"
        {
            printf 'repo=%s\n' "$ROOT"
            printf 'owner=%s\n' "$(id -u)"
        } > "$MARKER"
    fi

    if [ -f "$APP_DIR/appinfo/info.xml" ]; then
        echo "Using the already staged app package at $APP_DIR"
        return
    fi
    [ ! -L "$RUNTIME_ROOT/packages" ] || fail 'Refusing to remove a linked package path.'
    [ ! -L "$RUNTIME_ROOT/stage" ] || fail 'Refusing to remove a linked staging path.'
    rm -rf "$RUNTIME_ROOT/packages" "$RUNTIME_ROOT/stage"
    mkdir -p "$RUNTIME_ROOT/stage"
    "$ROOT/build-package.sh" "$RUNTIME_ROOT/packages"
    archive="$RUNTIME_ROOT/packages/apple_photos_connector-0.9.1.tar.gz"
    [ -f "$archive" ] || fail 'Package build did not produce the expected 0.9.1 archive.'
    tar -xzf "$archive" -C "$RUNTIME_ROOT/stage"
    [ -f "$APP_DIR/appinfo/info.xml" ] || fail 'Extracted app package is incomplete.'
}

resource_label() {
    kind=$1 name=$2
    if [ "$kind" = container ]; then
        docker inspect --format '{{ index .Config.Labels "com.docker.compose.project" }}' "$name" 2>/dev/null || return 1
    else
        docker volume inspect --format '{{ index .Labels "com.docker.compose.project" }}' "$name" 2>/dev/null || return 1
    fi
}

assert_existing_resources_owned() {
    for name in apc-nc35-it-web apc-nc35-it-db; do
        label=$(resource_label container "$name") || continue
        [ "$label" = "$PROJECT" ] || fail "Container $name exists but is not labeled as this test project; leaving it untouched."
    done
    for name in apc_nc35_it_pgdata apc_nc35_it_html apc_nc35_it_data; do
        label=$(resource_label volume "$name") || continue
        [ "$label" = "$PROJECT" ] || fail "Volume $name exists but is not labeled as this test project; leaving it untouched."
    done
    label=$(docker network inspect --format '{{ index .Labels "com.docker.compose.project" }}' "${PROJECT}_isolated" 2>/dev/null) || return 0
    [ "$label" = "$PROJECT" ] || fail "Network ${PROJECT}_isolated exists but is not labeled as this test project; leaving it untouched."
}

occ() {
    compose exec -T -u www-data web php occ "$@"
}

up() {
    docker_check
    prepare_app
    assert_existing_resources_owned
    compose up -d --wait
    occ app:enable apple_photos_connector
    occ background:cron
    occ status
    occ app:list --enabled
    echo 'PostgreSQL image:'
    compose exec -T db postgres --version
    echo 'PHP image:'
    compose exec -T web php -v | sed -n '1,2p'
    echo "HTTP endpoint: http://127.0.0.1:${APC_IT_HTTP_PORT:-18835}"
}

create_test_users() {
    for spec in "apc_owner:$OWNER_PASSWORD" "apc_second:$SECOND_PASSWORD"; do
        user=${spec%%:*}
        password=${spec#*:}
        if ! occ user:info "$user" >/dev/null 2>&1; then
            OC_PASS="$password" compose exec -T -e OC_PASS -u www-data web \
                php occ user:add --password-from-env "$user" >/dev/null
        fi
    done
}

smoke() {
    up
    create_test_users
    occ app:disable apple_photos_connector
    occ app:enable apple_photos_connector
    "$TEST_DIR/check-postgres.sh"
    compose exec -T -u www-data web php /opt/apc-source/tests/run.php > "$RUNTIME_ROOT/local-tests.log"
    tail -1 "$RUNTIME_ROOT/local-tests.log"
    compose exec -T -u www-data web php /opt/apc-source/tests/lint.php
    if git -C "$ROOT" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        git -C "$ROOT" diff --check
    else
        echo 'Skipping git diff --check: source copy has no Git metadata; check was run before transfer.'
    fi
    python3 -c 'import xml.etree.ElementTree as ET; ET.parse("'"$ROOT"'/appinfo/info.xml")'
    docker_check
    python3 "$TEST_DIR/api-test.py" --mode smoke \
        --url "$TEST_BASE_URL"
    "$TEST_DIR/check-postgres.sh"
}

performance() {
    up
    create_test_users
    python3 "$TEST_DIR/api-test.py" --mode performance \
        --url "$TEST_BASE_URL"
}

large_file() {
    up
    create_test_users
    python3 "$TEST_DIR/api-test.py" --mode large-file \
        --url "$TEST_BASE_URL"
}

down() {
    docker_check
    assert_existing_resources_owned
    compose down
    echo 'Containers stopped and removed. Named test volumes are retained.'
}

refresh_source() {
    docker_check
    runtime_marker_valid || fail "Refusing to refresh unmarked runtime path: $RUNTIME_ROOT"
    [ -z "$(docker ps -aq --filter name='^/apc-nc35-it-web$')" ] \
        || fail 'Remove the web container with the down command before refreshing the staged app source.'
    [ ! -L "$RUNTIME_ROOT/packages" ] || fail 'Refusing to remove a linked package path.'
    [ ! -L "$RUNTIME_ROOT/stage" ] || fail 'Refusing to remove a linked staging path.'
    rm -rf "$RUNTIME_ROOT/packages" "$RUNTIME_ROOT/stage"
    prepare_app
    echo "Staged package refreshed from $(git -C "$ROOT" rev-parse --short HEAD). Persistent volumes were not touched."
}

clean() {
    docker_check
    assert_existing_resources_owned
    for volume in apc_nc35_it_pgdata apc_nc35_it_html apc_nc35_it_data; do
        label=$(resource_label volume "$volume") || continue
        [ "$label" = "$PROJECT" ] || fail "Refusing to remove volume without expected ownership label: $volume"
        users=$(docker ps -aq --filter "volume=$volume")
        for container in $users; do
            label=$(resource_label container "$container") || fail "Cannot verify container $container using $volume"
            [ "$label" = "$PROJECT" ] || fail "Foreign container $container uses $volume; leaving it untouched."
        done
    done
    runtime_marker_valid || fail "Refusing to clean unmarked runtime path: $RUNTIME_ROOT"
    printf 'This removes only containers/volumes labeled for %s and the marked package directory:\n' "$PROJECT"
    printf '  volumes: apc_nc35_it_pgdata, apc_nc35_it_html, apc_nc35_it_data\n  %s\nType %s to continue: ' "$RUNTIME_ROOT" "$PROJECT"
    IFS= read -r answer
    [ "$answer" = "$PROJECT" ] || fail 'Confirmation did not match; nothing was removed.'
    compose down --volumes
    rm -rf "$RUNTIME_ROOT"
    echo 'Exact, project-owned test data and package staging removed.'
}

case ${1:-} in
    up) up ;;
    refresh-source) refresh_source ;;
    smoke) smoke ;;
    performance) performance ;;
    large-file) large_file ;;
    status) docker_check; assert_existing_resources_owned; compose ps; docker image inspect "${APC_IT_NEXTCLOUD_IMAGE:-nextcloud:35.0.1-apache}" --format 'Nextcloud image ID: {{.Id}}' 2>/dev/null || true; docker image inspect "${APC_IT_POSTGRES_IMAGE:-postgres:16.10-alpine3.21}" --format 'PostgreSQL image ID: {{.Id}}' 2>/dev/null || true ;;
    down) down ;;
    clean) clean ;;
    *) usage; exit 2 ;;
esac
