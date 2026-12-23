#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail

if (( $# != 0 )); then
    echo "Usage: $0" >&2
    exit 2
fi

cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
# Only the development account's rootless engine is in scope.
unset DOCKER_CONTEXT DOCKER_TLS DOCKER_TLS_VERIFY DOCKER_CERT_PATH
socket="/run/user/$(id -u)/docker.sock"
export DOCKER_HOST="unix://$socket"
export COMPOSE_DISABLE_ENV_FILE=1
if ! command -v docker >/dev/null || ! compose_version=$(docker compose version --short); then
    echo 'Docker CLI and Docker Compose are required.' >&2
    exit 3
fi
echo "Docker Compose $compose_version"
if ! bash scripts/dev/test-docker.sh --check; then
    echo 'The test composition could not be validated.' >&2
    exit 3
fi
if [[ ! -S "$socket" || ! -O "$socket" ]]; then
    echo 'The local Docker socket is absent.' >&2
    exit 4
fi
if ! engine_version=$(docker version --format '{{.Server.Version}}') || [[ -z $engine_version ]]; then
    echo 'The local Docker engine is unavailable to this account.' >&2
    exit 4
fi

if [[ "$(docker info --format '{{.SecurityOptions}}')" != *rootless* ]]; then
    echo 'Expected the Forge rootless engine.' >&2
    exit 4
fi
echo "Rootless Docker engine $engine_version"
# Inspect only the two base images. Never pull, build or launch a container.
status=0
for image in "${SOHUB_PHP_IMAGE:-sowapps/sohub-web5-php:8.5}" postgres:18; do
    if ! docker image inspect --format 'Local image {{.Id}}' -- "$image"; then
        echo 'A required base image could not be verified locally.' >&2
        status=5
    fi
done
exit "$status"
