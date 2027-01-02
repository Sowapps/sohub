#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Run from the checkout being verified. Never read credentials from the Forge deployment.
set -euo pipefail
umask 077
cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
project=$PWD
results=$project/local/checks
action=${1:-status}
if [[ $action == endurance ]]; then
    cycles=${SOHUB_ENDURANCE:-20}
    if [[ ! $cycles =~ ^[1-9][0-9]{0,5}$ ]]; then echo "Invalid endurance count" >&2; exit 2; fi
    if (( cycles > 180 )) && [[ ${SOHUB_EXTENDED_RUN:-} != 1 ]]; then
        echo "Extended exercise requires a separately scheduled run. The release suite uses 20 cycles." >&2
        exit 2
    fi
fi
revision=$(git rev-parse HEAD)
short=${revision:0:10}
if [[ "$action" == status && $# -le 1 ]]; then
    TZ=Europe/Paris date '+%H:%M:%S'
    git status --short --branch
    if [[ -f local/supervisor/active.json ]]; then python3 -IB scripts/dev/review.py work; fi
    python3 -IB - <<'PY'
from pathlib import Path
import importlib.util
import json
spec = importlib.util.spec_from_file_location('claude_runner', 'scripts/dev/claude.py')
runner = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runner)
for job in sorted(p.parent for p in Path('local/assignments').glob('*/status.json')):
    try:
        seconds = json.loads((job/'status.json').read_text()).get('seconds','')
    except (OSError, ValueError, AttributeError):
        seconds = ''
    print(job.name, runner.assignment_state(job), seconds)
for path in sorted(Path('local/checks').glob('*.log'),key=lambda p:p.stat().st_mtime)[-10:]:
    with path.open('rb') as stream:
        stream.seek(max(0,path.stat().st_size-5000))
        lines=stream.read().decode(errors='replace').splitlines()
    print(path.stem, *[line[:160] for line in lines[-2:]],sep=' | ')
PY
    exit 0
fi
if [[ "$action" == review && $# == 2 && $2 =~ ^[a-z][a-z0-9-]{0,40}$ ]]; then
    file=local/assignments/$2/report.txt
    if [[ -s "$file" ]]; then cat "$file"; else echo 'Review not yet available.'; fi
    exit 0
fi
if [[ "$action" == log && $# == 2 && $2 =~ ^[a-zA-Z0-9-]+$ ]]; then
    tail -n 40 "$results/$2.log"
    exit 0
fi
case "$action" in
    feature-api|work-client|spoken-input|account-page) ;;
    session-ports|session-mcp|session-api|session-phone) ;;
    tooling|browser-phone|message-receipts|message-phone|supervisor-unit|supervisor-integration|version-check|foxie-api|foxie-services|terminal-draft) ;;
    recovery|interactions|archive-core|archive-access[12]|archive-phone|archive-web[1-3]|restore|remote|endurance|inbox|activity|archive|offers|sharing|window|browser|account|codex|claude|outage|permission|terminal|console|peers|pictures) ;;
    *) echo 'Usage: checks.sh status|review NAME|log RUN|feature-api|work-client|spoken-input|account-page|tooling|message-receipts|message-phone|supervisor-unit|supervisor-integration|version-check|foxie-api|foxie-services|terminal-draft|session-ports|session-mcp|session-api|session-phone|archive[-core|-access1|-access2|-phone|-web1|-web2|-web3]|restore|remote|endurance|inbox|activity|offers|sharing|interactions|recovery|window|browser|browser-phone|account|codex|claude|outage|permission|terminal|console|peers|pictures' >&2; exit 2 ;;
esac
[[ $# == 1 ]] || exit 2
python3 -IB scripts/dev/authority.py --hook verify
# Keep cleanup and the completion record with the exercise, independently
# of the terminal process group used by the interactive launcher.
if [[ ${SOHUB_CHECK_CHILD:-} != "$PPID" ]]; then
    exec python3 -IB scripts/dev/check_time.py run "$action"
fi
unset SOHUB_CHECK_CHILD
python3 -IB scripts/dev/matrix.py authorize "$action"
mkdir -p "$results"
record=$(mktemp --suffix=.log "$results/$short-$action-XXXXXXXX")
echo "Run $(basename "$record" .log)"
exec >>"$record" 2>&1
start=$SECONDS
echo "Start $revision $action"
work=
cluster=
finish() {
    code=$?
    trap - EXIT
    trap '' TERM INT
    if [[ -n "$cluster" && -e "$cluster/postmaster.pid" ]]; then
        pg_ctl -D "$cluster" -m fast -w stop || code=1
    fi
    if [[ -n "$work" && ! -e "$cluster/postmaster.pid" ]]; then
        python3 -IB -c 'import shutil,sys;shutil.rmtree(sys.argv[1])' "$work" || code=1
    fi
    printf '\nComplete %s\n' "$(basename "$record" .log)"
    echo "End $action $((SECONDS-start))s exit $code"
    exit "$code"
}
trap finish EXIT
trap 'exit 143' TERM
trap 'exit 130' INT
if [[ $action == version-check ]]; then
    python3 -IB scripts/dev/version-manifest.py
    exit
fi
if [[ $action == tooling || $action == supervisor-unit ]]; then
    bash -n scripts/dev/checks.sh
    if [[ $action == supervisor-unit ]]; then
        groups=(test_impact test_diagnostic test_review_cost)
        if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi
        node tests/browser-health.cjs
    else
        groups=(matrix test_work evidence review authority preflight specs test_budget)
    fi
    for group in "${groups[@]}"; do
        python3 -IB "tests/$group.py"
    done
    exit
fi
if [[ -f local/runtime/env.sh ]]; then
    source local/runtime/env.sh
    export SOHUB_TEST_PREFIX="$ROOT"
fi
unset SOHUB_TEST_CANCEL SOHUB_REMOTE_CYCLES SOHUB_TEST_OFFER SOHUB_TEST_NGINX SOHUB_TEST_SHARING SOHUB_TEST_RENEWAL SOHUB_TEST_DIALOG SOHUB_CODEX_BASH_CHILD SOHUB_TEST_DSN
# A focused case can only narrow an explicit working-tree browser run.
# Archive and release checks always exercise their complete assigned share.
if [[ "$action" != browser ]]; then unset SOHUB_BROWSER_ONLY SOHUB_BROWSER_PART; fi
case "$action" in
    foxie-api|foxie-services|terminal-draft|session-ports|session-mcp|session-api) ;;
    *)
        export PW="$(dirname "$(realpath "$(command -v playwright)")")"
        export SOHUB_TEST_SHOTS=${record%.log}
        mkdir "$SOHUB_TEST_SHOTS" ;;
esac
case "$action" in
    codex|claude) python3 -IB scripts/dev/renewal.py "$action"; exit ;;
esac
work=$(mktemp -d /tmp/sohub-check-XXXXXXXX)
database=()
case "$action" in
    feature-api|work-client|spoken-input|account-page|archive*|outage|permission|terminal|restore|console|message-receipts|message-phone|foxie-api|terminal-draft|session-ports|session-mcp|session-api|session-phone)
        if [[ -n ${SOHUB_ARCHIVE_POOL:-} ]]; then
            # Only groups using a new local cluster receive a copy of the
            # never-started template. Restore drills still initialise their own.
            case "$action" in
                feature-api|work-client|spoken-input|account-page|message-receipts|message-phone|foxie-api|session-api|session-phone)
                    database=("$work/pgdata") ;;
            esac
            python3 -IB scripts/dev/fixtures.py "$revision" "$work/source" "${database[@]}"
            cd "$work/source"
        else
            mkdir "$work/source"
            git archive "$revision" | tar -xf - -C "$work/source"
            cd "$work/source"
            python3 -IB scripts/dev/renewal.py --archive
        fi
        ;;
esac
unset SOHUB_ARCHIVE_POOL SOHUB_SPOKEN_FIXTURE
case "$action" in
    feature-api|work-client|spoken-input|account-page|session-phone|message-phone)
        export TMPDIR="${SOHUB_BROWSER_SCRATCH:?Missing browser scratch directory}" ;;
esac
case "$action" in
    session-ports)
        python3 -IB tests/architecture.py
        php tests/port-driver.php
        exit ;;
    session-mcp)
        python3 -IB tests/workstation-exchange.py
        python3 -IB tests/mcp-install.py
        python3 -IB tests/test_mcp_client.py
        python3 -IB tests/mcp-policy.py
        exit ;;
    terminal-draft) python3 -IBu tests/terminal.py codex-wrap; exit ;;
    foxie-services)
        python3 -IB tests/assistant-tunnel.py
        python3 -IB tests/assistant-service.py
        python3 -IB tests/assistant-guide.py
        exit ;;
    supervisor-integration)
        for group in test_effort evidence continuation test_work test_assignments memory test_budget matrix test_watch authority review test_incident; do
            python3 -IB "tests/$group.py"
        done
        exit ;;
    restore) python3 -IBu tests/recovery.py; exit ;;
    console) python3 -IBu tests/console.py; exit ;;
    pictures)
        php tests/transfer.php
        python3 -IB tests/test_mcp_client.py
        python3 -IB tests/mcp-policy.py
        python3 -IB tests/preflight.py
        python3 -IBu tests/terminal.py codex-incoming claude-incoming
        exit ;;
    outage) SOHUB_TEST_OFFER=1 python3 -IBu tests/bridge.py codex; exit ;;
    permission|terminal)
        SOHUB_TEST_CANCEL=1 python3 -IBu tests/bridge.py codex claude
        if [[ "$action" == permission ]]; then
            SOHUB_TEST_CANCEL=choice python3 -IBu tests/bridge.py codex claude
            python3 -IBu tests/mcp-launch.py scope
            python3 -IBu tests/mcp-launch.py tasks codex
            python3 -IBu tests/mcp-launch.py all
            exit 0
        fi
        python3 -IBu tests/terminal.py codex-incoming claude-incoming
        python3 -IB tests/interrupt.py
        php tests/editor.php
        # Independent private sockets and models. Every exit status counts.
        SOHUB_CODEX_BASH_CHILD=1 python3 -IBu tests/terminal.py codex & first=$!
        python3 -IBu tests/terminal.py claude & second=$!
        python3 -IBu tests/terminal.py claude-full & third=$!
        python3 -IBu tests/terminal.py claude-left & fourth=$!
        SOHUB_CODEX_BASH_CHILD=1 python3 -IBu tests/terminal.py claude-shell & fifth=$!
        failed=0
        for job in "$first" "$second" "$third" "$fourth" "$fifth"; do wait "$job" || failed=1; done
        exit "$failed" ;;
esac
export PGHOST="$work"
cluster="$work/pgdata"
# Disposable local data only. Never change durability on an existing cluster.
if (( ${#database[@]} == 0 )); then
    python3 -IB "$project/scripts/dev/fixtures.py" --database "$cluster"
fi
pg_ctl -D "$cluster" -o "-c listen_addresses='' -k $work -c jit=off -c shared_buffers=16MB" -l "$work/pgsql.log" -w start
createdb sohub_test
export SOHUB_TEST_DSN="pgsql:host=$work;dbname=sohub_test"
case "$action" in
    feature-api)
        php tests/access.php --launches ;;
    work-client)
        python3 -IB tests/standalone-channel.py
        SOHUB_BROWSER_ONLY=ongoing php tests/access.php --browser ;;
    spoken-input)
        node tests/dictation-edits.cjs
        # Use the same browser with independent standalone and signed-in contexts.
        SOHUB_SPOKEN_FIXTURE=1 SOHUB_BROWSER_ONLY=forms-r27,dictate,folder-runs,trees,thread-drawer php tests/access.php --browser ;;
    account-page) php tests/account.php --browser ;;
    session-api)
        php tests/access.php --window
        php tests/device-guides.php
        php tests/access.php --guides ;;
    session-phone)
        SOHUB_BROWSER_ONLY=peers,locations,session-control,lots,terminal-live php tests/access.php --browser ;;
    message-receipts)
        php tests/run.php
        for area in actions activity late batch forms; do php tests/access.php "--$area"; done ;;
    message-phone)
        SOHUB_BROWSER_ONLY=acceptance,continuity,message-recovery,steady,pending-menu php tests/access.php --browser ;;
    foxie-api)
        php tests/access.php --assistant
        python3 -IB tests/assistant-journey.py
        php tests/access.php --agents
        php tests/account.php ;;
    remote) SOHUB_REMOTE_CYCLES=1 php tests/access.php --browser ;;
    endurance) SOHUB_REMOTE_CYCLES="${SOHUB_ENDURANCE:-20}" php tests/access.php --browser ;;
    inbox)
        php tests/access.php --late
        php tests/access.php --alerts
        node tests/access/worker.cjs
        node tests/access/push-recovery.cjs
        node tests/access/background.cjs ;;
    activity) php tests/access.php --activity ;;
    recovery)
        # A shared entry point for the same scenarios used in full acceptance.
        # Each fixture creates its own schema or private provider.
        php tests/terminal-reception.php
        python3 -IB tests/reception.py
        for scenario in reception batch activity images forms agents offers; do
            php tests/access.php "--$scenario"
        done
        python3 -IB tests/form-files-r27.py
        python3 -IB tests/workstation-exchange.py
        python3 -IB tests/standalone-channel.py
        python3 -IB tests/test_mcp_client.py
        python3 -IBu tests/terminal.py codex-incoming claude-incoming ;;
    peers)
        node tests/peer-start.cjs
        php tests/access.php --agents
        php tests/peer-notices.php
        python3 -IB tests/workstation-exchange.py
        python3 -IBu tests/terminal.py codex-peer claude-peer ;;
    offers) php tests/upgrade-launch.php && php tests/access.php --launches && php tests/access.php --offers && php tests/access.php --folders && python3 -IB tests/folder-agents.py ;;
    interactions)
        php tests/device-guides.php
        php tests/access.php --guides
        node tests/access/launch-cache.cjs
        node tests/access/form-schema.cjs
        php tests/forms-r27.php
        python3 -IB tests/forms-r27.py
        php tests/access.php --forms
        php tests/access.php --actions ;;
    sharing) php tests/feed.php && php tests/access.php --sharing ;;
    window) php tests/access.php --batch && php tests/access.php --window && php tests/access.php --refresh && python3 -IB tests/forge.py && python3 -IB tests/links.py && python3 -IB tests/driver.py ;;
    archive) bash scripts/dev/acceptance.sh ;;
    archive-*) bash scripts/dev/acceptance.sh "${action#archive-}" ;;
    browser) php tests/access.php --browser ;;
    browser-phone) SOHUB_BROWSER_ONLY=phone php tests/access.php --browser ;;
    account) php tests/account.php --browser ;;
esac
