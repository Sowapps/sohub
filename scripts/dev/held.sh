#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# End as soon as a phone message is held for three minutes by something else than the agent's current work.
# Meant for a background run of the supervisor. Reads the queue only, never a text.
set -euo pipefail
cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
[[ $# == 0 ]] || { echo 'Usage: scripts/dev/held.sh' >&2; exit 2; }
declare -A since=()
failed=0
while true; do
    if rows=$(bash scripts/dev/forge.sh queue 2>/dev/null); then
        failed=0
        # Only the first message of a series tells the cause. Follow this same message, not any held one.
        declare -A now=()
        report=
        while IFS=$'\t' read -r key session reason; do
            [[ -n "$key" ]] || continue
            now[$key]=$((${since[$key]:-0} + 1))
            ((now[$key] < 4)) || report+="$session: $reason"$'\n'
        done < <(awk -F'|' '$2 ~ /^ *1 *$/ && $6 !~ /agent working/ {for (i = 1; i <= 6; i++) gsub(/^ +| +$/, "", $i); print $1 "@" $3 "\t" $1 "\t" $6}' <<<"$rows")
        since=()
        for key in "${!now[@]}"; do since[$key]=${now[$key]}; done
        unset now
        if [[ -n "$report" ]]; then
            printf 'Held phone messages, first cause by session:\n%s' "$report"
            exit 0
        fi
    else
        failed=$((failed + 1))
        ((failed < 3)) || { echo 'The queue cannot be read. Check forge.sh health.'; exit 1; }
    fi
    sleep "${SOHUB_HELD_PAUSE:-60}"
done
