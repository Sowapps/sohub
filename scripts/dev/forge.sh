#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail
umask 077
cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
if ! { (( $# == 1 )) && [[ "$1" != extend ]] || [[ "${1:-}" == extend && ( $# == 2 || ( $# == 3 && "$3" == --apply ) ) ]]; }; then
    echo "Usage: $0 check|prepare|plan|build|start|deploy|rollback|check-rollback|revision|status|health|live|receipts|restart|install|stop|sessions|queue|quota|backup" >&2
    echo "       $0 extend SESSION [--apply]" >&2
    exit 2
fi
case "$1" in check|prepare|plan|build|start|deploy|rollback|check-rollback|revision|status|health|live|receipts|restart|install|stop|sessions|queue|quota|extend|backup) ;; *) exit 2 ;; esac

case "$1" in
    start|deploy|rollback|check-rollback|restart|stop|install) python3 -IB scripts/dev/authority.py --hook deploy ;;
    extend) if [[ "${3:-}" == --apply ]]; then python3 -IB scripts/dev/authority.py --hook extend; fi ;;
    backup) python3 -IB scripts/dev/authority.py --hook backup ;;
esac
unset DOCKER_CONTEXT DOCKER_TLS DOCKER_TLS_VERIFY DOCKER_CERT_PATH COMPOSE_PROFILES COMPOSE_ENV_FILES
unset SOHUB_RELEASE SOHUB_RUNTIME SOHUB_REVISION SOHUB_GATEWAY
unset MERCURE_PUBLISHER_JWT_KEY MERCURE_SUBSCRIBER_JWT_KEY
unset SOHUB_ADMIN_PASSWORD SOHUB_DB_PASSWORD SOHUB_PUSH_KEY SOHUB_PUSH_CONTACT SOHUB_PUSH_PEM
export DOCKER_HOST="unix:///run/user/$(id -u)/docker.sock" COMPOSE_DISABLE_ENV_FILE=1
compose=(docker compose --project-name sohub --file docker/compose.forge.yaml)
if [[ "$1" == check ]]; then
    export SOHUB_ADMIN_PASSWORD=placeholder SOHUB_DB_PASSWORD=placeholder SOHUB_PUSH_KEY=placeholder
    "${compose[@]}" --env-file /dev/null --profile maintenance config --quiet
    echo "Forge composition valid."
    exit 0
fi
if [[ "$(docker info --format '{{.SecurityOptions}}')" != *rootless* ]]; then
    echo 'Expected the Forge rootless engine.' >&2
    exit 4
fi
export BUILDX_CONFIG="$PWD/local/forge/buildx"
mkdir -p "$BUILDX_CONFIG"
if [[ "$1" == prepare ]]; then
    recipes=/opt/sowapps/docker/web5
    docker build -t sowapps/sohub-web5-base:26.04 "$recipes/base"
    docker build -t sowapps/sohub-web5-php:8.5 --build-arg PHP_VERSION=8.5 \
        --build-arg BASE_IMAGE=sowapps/sohub-web5-base:26.04 "$recipes/php"
    SOHUB_ADMIN_PASSWORD=x SOHUB_DB_PASSWORD=x SOHUB_PUSH_KEY=x "${compose[@]}" --env-file /dev/null pull gateway hub
    docker image inspect postgres:18 >/dev/null 2>&1 || docker pull postgres:18
    exit 0
fi
private=local/forge
settings="$private/instance.env"
if [[ ! -e "$settings" && "$1" == start ]]; then
    volumes=$(docker volume ls -q --filter label=com.docker.compose.project=sohub)
    if [[ -n "$volumes" ]]; then
        echo 'Existing state detected. Restore the original instance.env first.' >&2
        exit 1
    fi
    mkdir -p "$private"
    temp=$(mktemp "$private/instance.XXXXXXXX")
    trap 'unlink "$temp"' EXIT
    admin=$(openssl rand -hex 32)
    app=$(openssl rand -hex 32)
    push=$(openssl rand -base64 32)
    printf 'SOHUB_ADMIN_PASSWORD=%s\nSOHUB_DB_PASSWORD=%s\nSOHUB_PUSH_KEY=%s\n' "$admin" "$app" "$push" >"$temp"
    ln "$temp" "$settings"
fi
if [[ ! -f "$settings" || -L "$settings" || ! -O "$settings" || "$(stat -c %a "$settings")" != 600 ]]; then
    echo 'Expected private local/forge/instance.env with mode 0600.' >&2
    exit 1
fi
if [[ "$1" == start || "$1" == restart ]]; then
    for key in MERCURE_PUBLISHER_JWT_KEY MERCURE_SUBSCRIBER_JWT_KEY; do
        if ! grep -q "^$key=" "$settings"; then
            secret=$(openssl rand -hex 32)
            printf '\n%s=%s\n' "$key" "$secret" >> "$settings"
        fi
        grep -Eq "^$key=[0-9a-f]{64}$" "$settings" || exit 1
    done
fi
compose+=(--env-file "$settings")
case "$1" in
    plan|build|start|deploy|rollback|check-rollback|revision|install)
        exec python3 -IB scripts/dev/deploy.py "$1"
        ;;
    status) "${compose[@]}" ps --all ;;
    health) "${compose[@]}" exec -T --user www-data sohub php scripts/health.php ;;
    live) timeout 30 "${compose[@]}" exec -T --user www-data sohub php <scripts/dev/live-check.php ;;
    receipts)
        # Instance totals only. Never print identities, message bodies, endpoints or keys.
        "${compose[@]}" exec -T database psql -XqAt -U sohub -d sohub -v ON_ERROR_STOP=1 < scripts/dev/receipts.sql
        ;;
    sessions|queue)
        "${compose[@]}" exec -T database psql -Xq -P pager=off -U sohub -d sohub -v ON_ERROR_STOP=1 < "scripts/dev/$1.sql"
        ;;
    extend)
        "${compose[@]}" exec -T --user www-data sohub php -- "$2" ${3:+"$3"} < scripts/dev/extend.php
        ;;
    backup) exec python3 -IB scripts/dev/backup.py ;;
    quota) exec python3 -IB scripts/dev/quota.py status ;;
    restart) "${compose[@]}" restart sohub worker relay ;;
    stop) "${compose[@]}" stop sohub worker gateway relay hub database ;;
esac
