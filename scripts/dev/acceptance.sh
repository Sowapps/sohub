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
    step php tests/tmux.php
    step php tests/turn.php
    step php tests/feed.php
    step python3 -IB tests/criteria.py
    step python3 -IB tests/authority.py
    step python3 -IB tests/review.py
    step python3 -IB tests/matrix.py
    step python3 -IB tests/assignments.py
    step python3 -IB tests/release.py
    step python3 -IB tests/planning.py
    step python3 -IB tests/forge.py
    step python3 -IB tests/links.py
    step python3 -IB tests/agent.py
    step python3 -IB tests/snapshot.py
    step python3 -IB tests/driver.py
    step python3 -IB tests/profile.py
    step php scripts/dev/plan.php
fi
if in_part access1; then
    step php tests/access.php
    step php tests/access.php --late
    step php tests/access.php --sharing
    step php tests/access.php --activity
    step php tests/access.php --quote
fi
if in_part access2; then
    step php tests/access.php --offers
    step php tests/access.php --refresh
    step php tests/access.php --window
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
fi
if [[ "$part" == web? ]]; then
    export SOHUB_BROWSER_PART="${part#web}/3"
    step php tests/access.php --browser
elif in_part web; then
    step php tests/access.php --browser
fi
