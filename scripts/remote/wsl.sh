#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail
umask 077

if [[ $# != 2 || $EUID == 0 || $2 != /* || $(realpath -m -- "$2") != "$2" ]]; then
    echo 'Use bash scripts/remote/wsl.sh install|doctor|check|start /absolute/private/directory as the Linux agent owner.' >&2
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
    install) exec bash scripts/remote/install.sh "$home/delivery" ;;
    doctor) exec php scripts/remote/link.php doctor "$home/delivery" ;;
    check) exec php scripts/remote/link.php wsl-check "$home" </dev/null ;;
    start)
        if [[ ! -f $home/host || -L $home/host || ! -O $home/host || $(stat -c %a:%h -- "$home/host") != 600:1 ]]; then
            echo 'Use the existing host credential in an owned 0600 regular file named host without links.' >&2
            exit 2
        fi
        exec php scripts/remote/link.php wsl-start "$home" < "$home/host" ;;
    *) echo 'Choose install, doctor, check or start.' >&2; exit 2 ;;
esac
