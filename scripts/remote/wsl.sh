#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail
umask 077

if [[ $# == 1 && $1 == capabilities ]]; then
    missing=0
    if [[ $OSTYPE != linux* || $EUID == 0 || ! -r /proc/self/stat ]]; then
        echo 'Missing a non-root Linux or WSL account with /proc.'
        missing=1
    fi
    for tool in php composer tmux realpath stat mktemp; do
        if ! command -v "$tool" >/dev/null; then
            echo "Missing $tool on PATH."
            missing=1
        fi
    done
    if command -v php >/dev/null; then
        php "$(dirname -- "${BASH_SOURCE[0]}")/link.php" capabilities </dev/null || missing=1
    fi
    echo 'Client, exact thread, gateway and phone delivery unverified. No connection attempted.'
    exit "$missing"
fi
if [[ $# != 2 || $EUID == 0 || $2 != /* || $(realpath -m -- "$2") != "$2" ]]; then
    echo 'Use bash scripts/remote/wsl.sh capabilities or install|update|doctor|bind|verify|check|start /absolute/private/directory as the Linux agent owner.' >&2
    exit 2
fi
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.."
home=$2
if [[ $1 == install ]]; then
    mkdir -p -m 0700 -- "$home"
fi
if [[ ! -d $home || ! -O $home || $(stat -c %a -- "$home") != 700 ]]; then
    echo 'Use an owned 0700 directory on the Linux filesystem.' >&2
    exit 2
fi
case "$1" in
    update)
        if [[ ! -d $home/delivery ]]; then
            echo 'Update needs the existing private ledger. Use install for a new link.' >&2
            exit 2
        fi
        exec bash scripts/remote/install.sh "$home/delivery" ;;
    install) exec bash scripts/remote/install.sh "$home/delivery" ;;
    doctor) exec php scripts/remote/link.php doctor "$home/delivery" ;;
    bind|verify|check) exec php scripts/remote/link.php "wsl-$1" "$home" </dev/null ;;
    start)
        if [[ ! -f $home/host || -L $home/host || ! -O $home/host || $(stat -c %a:%h -- "$home/host") != 600:1 ]]; then
            echo 'Use the existing host credential in an owned 0600 regular file named host without links.' >&2
            exit 2
        fi
        exec php scripts/remote/link.php wsl-start "$home" < "$home/host" ;;
    *) echo 'Choose install, update, doctor, bind, verify, check or start.' >&2; exit 2 ;;
esac
