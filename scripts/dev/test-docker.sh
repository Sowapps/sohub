#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail

cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
export BUILDX_CONFIG="$PWD/local/forge/buildx"
export SOHUB_TEST_PASSWORD="$(php -r 'echo bin2hex(random_bytes(24));')"
project="sohub-test-$(php -r 'echo bin2hex(random_bytes(6));')"
compose=(docker compose --project-name "$project" --file docker/compose.test.yaml)
"${compose[@]}" config --quiet
if [[ $# == 1 && $1 == --check ]]; then
    echo 'Valid test composition'
    exit 0
fi
if (( $# > 0 )); then
    echo "Usage: $0 [--check]" >&2
    exit 2
fi
mkdir -p "$BUILDX_CONFIG"
docker version --format '{{.Server.Version}}' >/dev/null
trap '"${compose[@]}" down --volumes --rmi local' EXIT
"${compose[@]}" up --build --abort-on-container-exit --exit-code-from tests
