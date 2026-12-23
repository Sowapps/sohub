#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
set -euo pipefail
umask 077
cd /var/lib/sohub
if [[ -f ready ]]; then
    for key in issuer.pem audit.key push.pem; do
        [[ -s "$key" ]] || { echo "Missing persistent key. Restore the original volume." >&2; exit 1; }
    done
    exit 0
fi
if [[ -e issuer.pem || -e audit.key || -e push.pem ]]; then
    echo "Partial key set. Review the volume before retrying." >&2
    exit 1
fi
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out issuer.pem 2>/dev/null
openssl rand -out audit.key 32
openssl ecparam -name prime256v1 -genkey -noout -out push.pem
touch ready
