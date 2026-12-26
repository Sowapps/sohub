#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Usage: bash scripts/dev/pressure.sh [explain|run]
set -euo pipefail
(( $# <= 1 )) || exit 2
umask 077
cd -- "$(dirname -- "$0")/../.."
case "${1:-run}" in
    explain) export SOHUB_EXPLAIN=1 ;;
    run) export SOHUB_EXPLAIN=0 ;;
    *) exit 2 ;;
esac
if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi
export DOCKER_HOST="unix:///run/user/$(id -u)/docker.sock"
unset DOCKER_CONTEXT DOCKER_TLS_VERIFY DOCKER_CERT_PATH PGPASSWORD PGOPTIONS
unset PGSERVICE PGSERVICEFILE PGHOSTADDR PGHOST PGPORT PGDATABASE PGUSER PGPASSFILE
[[ "$(docker info --format '{{.SecurityOptions}}')" == *rootless* ]]
base=$(mktemp -d /tmp/sohub-pressure-XXXXXXXX)
mkdir -m 777 "$base/socket"
container=
finish() {
    if [[ -n "$container" ]]; then docker stop -t 10 "$container" >/dev/null; fi
    unlink "$base/socket/.s.PGSQL.5432" 2>/dev/null || true
    unlink "$base/socket/.s.PGSQL.5432.lock" 2>/dev/null || true
    rmdir "$base/socket" "$base"
}
trap finish EXIT
# The socket directory is inside a private parent. No host port or project volume.
container=$(docker run --rm --detach --pull=never --init --network none --memory 512m --cpus 1 --pids-limit 128 \
    --name "sohub-pressure-${base##*-}" --mount "type=bind,src=$base/socket,dst=/probe" \
    -e POSTGRES_HOST_AUTH_METHOD=trust -e POSTGRES_DB=sohub_test postgres:18 \
    -c listen_addresses= -c unix_socket_directories=/var/run/postgresql,/probe -c log_min_duration_statement=500)
for attempt in {1..100}; do
    if [[ -S "$base/socket/.s.PGSQL.5432" ]] && docker logs "$container" 2>&1 | grep -q 'init process complete' &&
        docker exec "$container" pg_isready -h /probe -U postgres -d sohub_test >/dev/null; then break; fi
    sleep .2
done
export SOHUB_TEST_DSN="pgsql:host=$base/socket;dbname=sohub_test" PGUSER=postgres
probe="SELECT pg_postmaster_start_time(),pg_is_in_recovery(),current_setting('jit')"
before=$(psql -X -h "$base/socket" -d sohub_test -Atqc "$probe")
echo "Started $before"
exit_code=0
php tests/access.php --pressure || exit_code=$?
docker logs "$container" 2>&1 | grep -E 'duration:.*COMMIT|timeout|deadlock|out of memory|signal 9' | cut -c 1-140 || true
echo "Peak bytes $(docker exec "$container" cat /sys/fs/cgroup/memory.peak)"
events=$(docker exec "$container" cat /sys/fs/cgroup/memory.events)
echo "$events"
grep -qx 'oom_kill 0' <<<"$events"
[[ "$before" == "$(psql -X -h "$base/socket" -d sohub_test -Atqc "$probe")" ]]
if docker logs "$container" 2>&1 | grep -E 'all server processes terminated|automatic recovery in progress'; then exit 1; fi
exit "$exit_code"
