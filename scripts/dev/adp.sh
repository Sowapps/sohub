#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Resume the SoHub project lead's conversation pinned in this checkout.
set -eu

script="$(realpath -- "${BASH_SOURCE[0]}")"
cd -P -- "$(dirname -- "$script")/../.."

if [[ $# -gt 1 || ( $# -eq 1 && -z ${1:-} ) ]]; then
    echo 'Expected codex, claude or no argument.' >&2
    exit 2
fi
case "${1:-}" in
    ""|codex|claude) exec forge agent start ADP -- python3 -IB scripts/dev/adp.py "$@" ;;
    *) echo 'Expected codex, claude or no argument.' >&2; exit 2 ;;
esac
