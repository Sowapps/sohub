#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail

cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
if (( $# != 0 )) || [[ "${SOHUB_TEST_DSN:-}" != pgsql:* ]]; then
    echo 'Set SOHUB_TEST_DSN to a dedicated PostgreSQL test database. Run without arguments.' >&2
    exit 2
fi
if [[ -z "${PW:-}" ]]; then
    executable="$(command -v playwright)" || { echo 'Set PW to the installed Playwright module.' >&2; exit 2; }
    export PW="$(dirname -- "$(realpath -- "$executable")")"
fi
node -e 'require(process.env.PW).chromium.executablePath()'
find tests src scripts public web -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
php tests/run.php --http
php tests/access.php
php tests/access.php --offers
php tests/access.php --sharing
php tests/access.php --late
php tests/access.php --refresh
php tests/access.php --quote
php tests/access.php --window
php tests/access.php --activity
php tests/access.php --forms
php tests/editor.php
python3 -IB tests/quota.py
php tests/access.php --alerts
php tests/access.php --images
php tests/access.php --browser
php tests/access.php --mobile
php tests/access.php --mobile --browser
php tests/account.php --browser
node tests/access/worker.cjs
php tests/tmux.php
php tests/turn.php
php tests/feed.php
python3 -IB tests/criteria.py
python3 -IB tests/authority.py
python3 -IB tests/review.py
python3 -IB tests/assignments.py
python3 -IB tests/release.py
python3 -IB tests/planning.py
python3 -IB tests/forge.py
python3 -IB tests/links.py
python3 -IB tests/agent.py
python3 -IB tests/driver.py
python3 -IB tests/profile.py
php scripts/dev/plan.php
