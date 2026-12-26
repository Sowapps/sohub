#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail
umask 077

if [[ $# != 1 || $EUID == 0 || $1 != /* || $(realpath -m -- "$1") != "$1" ]]; then
    echo 'Use bash scripts/remote/install.sh /absolute/private/ledger as the Linux agent owner.' >&2
    exit 2
fi
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.."
if [[ ! -f composer.lock || -L composer.lock || -L vendor ]]; then
    echo 'Use a trusted checkout with the package lock and a local vendor directory.' >&2
    exit 2
fi
mkdir -p -m 0700 -- "$1"
if [[ ! -O $1 || $(stat -c %a -- "$1") != 700 || ! -w $1 ]]; then
    echo 'Select an owned, writable 0700 ledger. Existing permissions were left unchanged.' >&2
    exit 2
fi
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR
composer install --no-dev --no-plugins --no-scripts --no-interaction --no-progress </dev/null
exec php scripts/remote/link.php doctor "$1"
