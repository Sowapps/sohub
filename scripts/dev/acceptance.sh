#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail

cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
# Without argument: everything, in order. With one: an independent share, so that several can run at the same time.
part=${1:-all}
if (( $# > 1 )) || [[ ! "$part" =~ ^(all|core|access[12]|phone|web[1-3])$ || "${SOHUB_TEST_DSN:-}" != pgsql:* ]]; then
    echo 'Set SOHUB_TEST_DSN to a dedicated PostgreSQL test database. Usage: acceptance.sh [core|access1|access2|phone|web1|web2|web3]' >&2
    exit 2
fi
in_part() { [[ "$part" == all || "$part" == "$1" ]]; }
step() {
    local begun=$SECONDS
    "$@"
    echo "Step $((SECONDS-begun))s $*"
}
if [[ -z "${PW:-}" ]]; then
    executable="$(command -v playwright)" || { echo 'Set PW to the installed Playwright module.' >&2; exit 2; }
    export PW="$(dirname -- "$(realpath -- "$executable")")"
fi
node -e 'require(process.env.PW).chromium.executablePath()'
if in_part core; then
    step bash -c "find tests src scripts public web -name '*.php' -print0 | xargs -0 -n1 -P4 php -l >/dev/null"
    step php tests/run.php --http
    step php tests/editor.php
    step php tests/permission.php
    step php tests/permission-trace.php
    step php tests/reactions.php
    step python3 -IB tests/icons.py
    step php tests/terminal-batch.php
    step php tests/terminal-reception.php
    step python3 -IB tests/reception.py
    step php tests/tmux.php
    step php tests/port-driver.php
    step php tests/channel.php
    step php tests/peer-notices.php
    step node tests/peer-start.cjs
    step node tests/dictation-edits.cjs
    step php tests/explore-names.php
    step php tests/agent-launcher.php
    step python3 -IB tests/architecture.py
    step python3 -IB tests/specs.py
    step python3 -IB tests/test_policy.py
    step python3 -IB tests/test_effort.py
    step python3 -IB tests/test_work.py
    step python3 -IB tests/test_reconnect.py
    step python3 -IB tests/test_budget.py
    step python3 -IB tests/test_assignments.py
    step python3 -IB tests/test_channel.py
    step python3 -IB tests/standalone-channel.py
    step python3 -IB tests/workstation-exchange.py
    step python3 -IB tests/workstation.py
    step python3 -IB tests/test_remote.py
    step python3 -IB tests/test_relay_check.py
    step python3 -IB tests/check-share.py
    step php tests/approval/offline.php
    step php tests/turn.php
    step php tests/feed.php
    step python3 -IB tests/authority.py
    step python3 -IB tests/review.py
    step python3 -IB tests/evidence.py
    step python3 -IB tests/preflight.py
    step python3 -IB tests/matrix.py
    step python3 -IB tests/release.py
    step python3 -IB tests/forge.py
    step python3 -IB tests/links.py
    step python3 -IB tests/agent.py
    step python3 -IB tests/test_mcp_client.py
    step python3 -IB tests/mcp-policy.py
    step python3 -IB tests/test_speech.py
    step python3 -IB tests/transfer.py
    step python3 -IB tests/android-check.py
    step python3 -IB tests/version-manifest.py
    step python3 -IB tests/snapshot.py
    step python3 -IB tests/renderer.py
    step python3 -IB tests/driver.py
fi
if in_part access1; then
    step php tests/access.php
    step php tests/access.php --agents
    step php tests/access.php --actions
    step node tests/access/launch-cache.cjs
    step node tests/access/form-schema.cjs
    step node tests/editor-compact.cjs
    step php tests/forms-r27.php
    step python3 -IB tests/forms-r27.py
    step python3 -IB tests/task-bridges.py
    step php tests/task-publisher.php
    step python3 -IB tests/form-files-r27.py
    step php tests/access/receipt-report.php
    step php tests/access.php --late
    step php tests/access.php --sharing
    step php tests/access.php --activity
    step php tests/access.php --reception
    step php tests/access.php --quote
fi
if in_part access2; then
    step php tests/access.php --offers
    step php tests/upgrade-launch.php
    step php tests/access.php --launches
    step php tests/access.php --folders
    step python3 -IB tests/folder-agents.py
    step php tests/device-profile.php
    step php tests/access.php --refresh
    step php tests/access.php --window
    step php tests/access.php --batch
    step php tests/access.php --forms
    step php tests/access.php --alerts
fi
if in_part phone; then
    step python3 -IB tests/quota.py
    step php tests/access.php --images
    step php tests/access.php --mobile
    step php tests/access.php --mobile --browser
    step php tests/account.php --browser
    step node tests/access/worker.cjs
    step node tests/access/background.cjs
    step node tests/device-profile.cjs
    step node tests/browser-handoff.cjs
    step node tests/access/push-recovery.cjs
fi
if [[ "$part" == web? ]]; then
    export SOHUB_BROWSER_PART="${part#web}/3"
    step php tests/access.php --browser
elif in_part web; then
    step php tests/access.php --browser
fi
