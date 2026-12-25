#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# End as soon as a phone message is held for three minutes by something else than the agent's current work.
# Meant for a background run of the supervisor. Reads the queue only, never a text.
set -euo pipefail
cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
[[ $# == 0 ]] || { echo 'Usage: scripts/dev/held.sh' >&2; exit 2; }
seen=0 failed=0
while true; do
    if rows=$(bash scripts/dev/forge.sh queue 2>/dev/null); then
        failed=0
        # Only the first message of a series tells the cause. The others wait behind it.
        held=$(awk -F'|' '$2 ~ /^ *1 *$/ && $6 !~ /agent working/ {gsub(/^ +| +$/, "", $1); gsub(/^ +| +$/, "", $6); print $1 ": " $6}' <<<"$rows")
        if [[ -n "$held" ]]; then seen=$((seen + 1)); else seen=0; fi
        if ((seen >= 4)); then
            echo 'Held phone messages, first cause by session:'
            echo "$held"
            exit 0
        fi
    else
        failed=$((failed + 1))
        ((failed < 3)) || { echo 'The queue cannot be read. Check forge.sh health.'; exit 1; }
    fi
    sleep "${SOHUB_HELD_PAUSE:-60}"
done
