#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Resume the SoHub project lead's conversation pinned in this checkout.
set -eu

script="$(realpath -- "${BASH_SOURCE[0]}")"
cd -P -- "$(dirname -- "$script")/../.."

case "${1:-}" in
    --*) exec python3 -IB scripts/dev/adp.py "$@" ;;
    ""|codex|claude) exec forge agent start ADP -- python3 -IB scripts/dev/adp.py "$@" ;;
    *) echo 'Expected codex, claude or a supervisor option.' >&2; exit 2 ;;
esac
