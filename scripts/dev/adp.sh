#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Resume the SoHub project lead's conversation pinned in this checkout.
set -eu

script="$(realpath -- "${BASH_SOURCE[0]}")"
cd -P -- "$(dirname -- "$script")/../.."

if (( $# > 1 )) || [[ $# == 1 && $1 != --status ]]; then
    echo "Usage: $0 [--status]" >&2
    exit 2
fi

binding=local/supervisor/thread
if [[ ! -f $binding || -L $binding || ! -O $binding ]]; then
    echo "Set $binding to the local SoHub Codex conversation ID." >&2
    exit 1
fi
thread="$(< "$binding")"
if [[ ! $thread =~ ^[[:xdigit:]]{8}(-[[:xdigit:]]{4}){3}-[[:xdigit:]]{12}$ ]]; then
    echo "Invalid conversation ID in $binding." >&2
    exit 1
fi
if [[ ${1:-} == --status ]]; then
    echo 'Configured'
    exit 0
fi
if [[ ! -t 0 || ! -t 1 ]]; then
    echo 'Run the supervisor in an interactive terminal.' >&2
    exit 1
fi

exec codex resume --sandbox workspace-write --no-alt-screen \
    -c 'model_reasoning_effort="high"' \
    -c 'tui.fullscreen_transcript=false' \
    -c 'tui.status_line=["current-dir","git-branch","model-with-reasoning","context-used","five-hour-limit","weekly-limit"]' \
    -c 'tui.status_line_use_colors=true' \
    "$thread"
