#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail
umask 077
cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
if (( $# != 1 )); then
    echo "Usage: $0 check|start|status|health|restart|install|stop" >&2
    exit 2
fi
case "$1" in check|start|status|health|restart|install|stop) ;; *) exit 2 ;; esac

unset DOCKER_CONTEXT DOCKER_TLS DOCKER_TLS_VERIFY DOCKER_CERT_PATH COMPOSE_PROFILES COMPOSE_ENV_FILES
unset SOHUB_ADMIN_PASSWORD SOHUB_DB_PASSWORD SOHUB_PUSH_KEY SOHUB_PUSH_CONTACT SOHUB_PUSH_PEM
export DOCKER_HOST=unix:///var/run/docker.sock COMPOSE_DISABLE_ENV_FILE=1
compose=(docker compose --project-name sohub-forge --file compose.forge.yaml)
if [[ "$1" == check ]]; then
    export SOHUB_ADMIN_PASSWORD=placeholder SOHUB_DB_PASSWORD=placeholder SOHUB_PUSH_KEY=placeholder
    "${compose[@]}" --env-file /dev/null --profile maintenance config --quiet
    echo "Forge composition valid."
    exit 0
fi
docker version --format '{{.Server.Version}}' >/dev/null
docker network inspect traefik-public --format '{{.Name}}' >/dev/null
private=local/forge
settings="$private/instance.env"
if [[ ! -e "$settings" && "$1" == start ]]; then
    volumes=$(docker volume ls -q --filter label=com.docker.compose.project=sohub-forge)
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
compose+=(--env-file "$settings")
case "$1" in
    start)
        "${compose[@]}" build sohub
        "${compose[@]}" up -d --wait database
        "${compose[@]}" stop sohub worker
        "${compose[@]}" run --rm --no-deps -T setup
        "${compose[@]}" run --rm --no-deps -T setup php scripts/migrate.php
        "${compose[@]}" up -d --no-build --wait sohub worker
        ;;
    status) "${compose[@]}" ps --all ;;
    health) "${compose[@]}" exec -T --user www-data sohub php scripts/health.php ;;
    restart)
        "${compose[@]}" stop sohub worker
        "${compose[@]}" up -d --wait --no-build database
        "${compose[@]}" up -d --wait --no-build sohub worker
        ;;
    install) "${compose[@]}" run --rm --no-deps -T setup php scripts/install.php ;;
    stop) "${compose[@]}" stop sohub worker database ;;
esac
