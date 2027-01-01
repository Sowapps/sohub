<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Private assistant service

[Bridge contract](assistant-tunnel.md) · [Qualification](assistant.md) ·
[User unit](../scripts/dev/assistant_service.service)

Run `python3 -IB tests/assistant-service.py` on Linux with Python 3.14 or
later. It uses synthetic data, a disposable executable and simulated
provider replies. It does not activate a tunnel. Existing foreground
deployments remain unchanged.

## Before activation

The account owner must verify a dedicated restricted key, **Tunnels Read
and Use only**, the intended tunnel, its single workspace, the public OAuth
client and registered callback. Reject admin keys and unrelated grants.
The owner must have current evidence that no real money can be charged
for the entire authorized interval, including after promotional credits
run out. A displayed balance or delayed spending limit is insufficient.
**Leave the service disabled if any of this is unknown.**

The service relies on a dated owner attestation. It cannot verify pricing
or infer effective permissions from a key. Its only direct provider call
reads the named tunnel. It checks the ID and exact workspace list before
starting the pinned client. No billing or model query is made. Neither
the service nor a successful readiness check grants consent or establishes
which assistant is connected.

Use a trusted Linux user account with a persistent user manager, a private
home and the reviewed checkout. Other processes under that account can
read its files. If that boundary is insufficient, stop before provisioning.
Verify `loginctl show-user "$USER" -p Linger` reports `Linger=yes` and
`systemctl --user is-system-running` reaches the manager. If necessary
set `XDG_RUNTIME_DIR=/run/user/$(id -u)` in the maintenance shell.
Keep the existing backend and loopback namespace described in the bridge
contract. Stop any previous trial before enabling this listener.

## Private files

Under the account home outside the checkout, prepare
`.config/sohub-assistant/` (0700). Use only owner-controlled regular files,
no symlinks or additional hard links. Place the independently verified
official Linux executable at `tunnel-client` (0700). Check its release
digest and support for the named API key descriptor, auto discovery and
Unix health socket before use. Store the following exact fields in
`authorization.json` (0600). Keep the record and its evidence private.

| Field | Verified value |
| --- | --- |
| `client_id`, `callback` | Dedicated canonical UUID and exact ChatGPT HTTPS callback |
| `tunnel`, `workspace` | Existing tunnel ID and intended canonical workspace UUID |
| `binary_sha256` | Lowercase hex SHA-256 of the reviewed executable |
| `permissions` | JSON array `["tunnels.read", "tunnels.use"]` |
| `cost` | `no-paid-use-possible` only with the guarantee above |
| `evidence` | Private reference to the verification record, 1–128 ASCII letters, digits, underscores or hyphens |
| `checked_at`, `expires_at` | Integer Unix seconds of verification and earliest expiry of proof, permission or key |

Run `python3 -IB scripts/dev/assistant_service.py provision` in the account
owner's private terminal. Input is masked with asterisks. Never send the
key via chat, arguments, source files, clipboard logs or environment.
The command atomically writes `credential.json` (0600), bound to the exact
attestation. It does not start the service. This file is plaintext under
account access control. Only use a revocable credential.

## Operation

Install the [guide unit](../scripts/dev/assistant_guide.service) beside
the tunnel unit as `sohub-assistant-guide.service` with the same working
directory. Publish the [guide](assistant.md#trial-diagnostics) and enable
the guide unit before starting the tunnel. It runs one read-only inspection
every 30 seconds while ready. Stopping the tunnel stops the companion.
Any status older than 90 seconds disables instructions. The only workshop
output is a fixed stage and timestamp on the signed-in project site. Do not
deploy it to a public share. Remove the units together when retiring it.

With separate activation authority, install the template as
`~/.config/systemd/user/sohub-assistant.service` after replacing the working
directory with the absolute reviewed checkout. Run `systemctl --user daemon-reload`,
then `systemctl --user enable --now sohub-assistant.service`. Check
`python3 -IB scripts/dev/assistant_service.py status` after closing the
shell and after a separately authorized restart. The service retries
process failures after 15 seconds. Configuration refusals exit with 78.
Correct the cause and restart explicitly. No interactive prompt is issued
on startup.

The private runtime directory `/run/user/<uid>/sohub-assistant/` contains
`status.json` and the bridge's `observations.json`. Read the former through
`status` to reject missing, malformed, future or older than five seconds
as stale. A ready result means the loopback worker was alive and the
current tunnel process returned HTTP 200 on its private health socket.
Check observations separately for discovery, authorization and tool calls.
They reset at bridge startup. A missing workspace field or empty list
produces `workspace-missing`. A mismatched target yields `workspace`.
Confirm the association at the provider before another attempt. The
service rechecks the local records every cycle and stops 30 seconds ahead
of the declared expiry. Provider permissions can change independently.

For rotation stop the service first, revoke the old key, verify the new
rights and cost evidence, update the attestation, provision once and start
the service again. For a reviewed bridge update with unchanged credentials
use `systemctl --user restart sohub-assistant.service`. After interruption
check the original operation before retrying. To withdraw, disable and
stop the unit with `systemctl --user disable --now sohub-assistant.service`,
revoke the key and withdraw the separate SoHub grant. Verify offline
status and refusal of the withdrawn grant independently.
