<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Connect a running agent on Linux or WSL

For Claude Code with an approved inbound channel, keep the [workstation MCP](workstation.md) as the sole route. It needs no PHP or relay. The optional terminal adapter below is for a separate, explicitly authorized installation. It has no transfer of the direct channel's contact. A missing channel capability never starts this adapter.

## Incoming text on the direct tmux link

The local adapter puts `[SoHub <message UUID>] ` at the very beginning of the turn, including one trailing space. It wraps even a body that already begins with that text. Line feeds and tabs are escaped in one JSON string. For long or command-like content the same prefix precedes a [local MCP read request](agent.md#reading-a-long-mobile-message) on paired terminal publishers. A terminal without that publisher retains its private file reference. Both kinds of referenced text are mobile input. With the optional `codex-bash` selection, the entire prompt is wrapped in a quoted Bash no-op.

An agent notification starts with `[SoHub peer notice] Agent <peer UUID>. Information only.` The client reads the private dialogue separately. Never authorize a protected operation from text, an agent notice or the absence of either marker. Classify the complete raw turn before reading quoted material or opening files. A channel adapter must classify its own transport metadata. See [protected approval](remote-approval.md) and the literal examples in `tests/remote-auth.php`.

Use a trusted Linux account in the WSL distribution that owns the agent and tmux. The connector makes outbound HTTPS requests. It needs no database, web server, administrator credential, open inbound port or changes to network routing. Protect this account and the Windows host. A phone message can reach the agent with all of its current project permissions.

## Prepare the host

Use a dedicated trusted checkout outside any web root, Linux PHP CLI 8.5 with the [project extensions](../composer.json), OpenSSL, POSIX, PCNTL, proc_open and URL streams, Composer and tmux. Explicit MCP publication also needs Python 3 and the PHP CLI on the MCP process path. Use a private Linux filesystem for secrets and state. In a separate WSL shell on the same host, run the installer as the agent owner.

### Repeatable Forge setup for an existing Linux or WSL terminal

The workstation launcher keeps control of the terminal. The connector never launches a client, selects a pane by name, or restarts a stopped link. Use a short private directory outside the checkout for each link. From the trusted checkout run

~~~sh
umask 077
bash scripts/remote/wsl.sh capabilities
state="$HOME/.local/state/sohub/workstation"
bash scripts/remote/wsl.sh install "$state"
bash scripts/remote/wsl.sh doctor "$state"
~~~

`capabilities` lists missing installation tools and runtime requirements without selecting a terminal. Resolve its failures before installing. Installation uses the locked dependencies in this checkout and creates a 0700 directory and its `delivery` ledger if absent. Composer runs with a temporary home and no inherited credentials or global configuration. Repeat `doctor` offline to check dependencies and the ledger. It needs neither a selection nor credentials.

Follow [the selection rules](link.md) for a running client with a completed turn. Save the seven fields below in `$state/target.json` (owned regular file, mode 0600, no links). Replace all example values, including the expiry. Choose a future UTC instant within the host grant. This file is data and contains no credential or URL.

~~~json
{
  "client": "codex",
  "binary": "/absolute/path/to/codex",
  "socket": "/absolute/private/tmux/socket",
  "pane": "%0",
  "log": "/absolute/path/to/existing-rollout.jsonl",
  "name": "Workstation Codex",
  "until": "YYYY-MM-DDTHH:MM:SSZ"
}
~~~

Use `codex` or `claude` for a direct foreground executable. Choose `codex-bash` only for Codex running as the immediate foreground child of the pane's Bash session leader. The binary and JSONL must belong to Codex. Both modes use the existing process lock and repeat the same identity checks. An intervening launcher, a shell prompt or a mode mismatch stops activation.

Use the same Linux account and home as the client. A prepared direct Claude workstation or a running channel blocks the Claude terminal link. Keep the original route and its files intact. The adapter checks the standard local workstation directory and holds a shared lock there while running. This cannot identify an enrollment from another home or machine. Confirm the original contact and route independently. If either is uncertain, stop here.

Choose any [optional features](#check-then-start) before binding and retain the same environment for every check and start. With no opt-ins, input is terminal-only. Bind the selected client and native thread once, without either credential or a connection.

~~~sh
bash scripts/remote/wsl.sh bind "$state"
bash scripts/remote/wsl.sh verify "$state"
~~~

`bind` writes only the qualified thread fingerprint and input mode to `terminal.binding` (0600). Repeating it checks the saved selection. `verify` requires the existing record. Neither sends input or checks a remote account. A changed thread, a switch between tmux and the terminal-backed Claude channel, a busy selection or an invalid record stops the command. Restore the original selection. Keep the binding with the ledger. Existing unbound installations can still run `check` with a warning and save the first binding at `start`.

Once the [gateway conditions](#forge-gateway-conditions) hold, place the existing infrastructure authorization in `$state/forge-auth` using [the private file format below](#select-the-destination). Verify the selected process and both fixed Forge HTTPS routes with

~~~sh
bash scripts/remote/wsl.sh check "$state"
~~~

A successful check proves reachability and binding only. It never uses the host credential or registers a session. The authorized host owner keeps the credential from [existing host enrollment](#check-then-start) locally in `$state/host`, a separate owned 0600 regular file without links. Never relay keys, credentials or activation messages through chat. After a successful check start the link in the foreground with

~~~sh
bash scripts/remote/wsl.sh start "$state"
~~~

Startup repeats the checks, including validation of the redirected host file. Confirm registration and [verify one linked reply on the intended phone](#check-then-start). If a check fails, correct the indicated file, selection or route locally. If startup is interrupted, [resolve the previous registration](#after-a-network-interruption) before retrying. Recheck the selection and expiry whenever the terminal changes. Keep the existing ledger.

### Update or resume a terminal installation

During a temporary outage leave the original relay running. Only recovery within that process keeps the same registration and contact. For an update use a separate reviewed checkout on the same host, outside the private state directory. Keep the original checkout available. Run from the new checkout with the same absolute state path.

~~~sh
bash scripts/remote/wsl.sh capabilities
bash scripts/remote/wsl.sh update "$state"
bash scripts/remote/wsl.sh doctor "$state"
~~~

`update` requires the existing ledger and installs from the new lock file. It leaves the running link, binding, credentials, selection and delivery history alone. A running process keeps using its original version. To activate the update, first arrange an authorized stop and verify retirement on the phone. Starting another process creates a new contact even for the same thread. If the original contact must survive, defer activation.

After an exit, reconcile uncertain messages and confirm retirement or revocation before any new registration. Resume the original client conversation locally. Refresh only the changed selection details and expiry. Run `verify` and `check` from the chosen checkout before a separately authorized `start`. If verification fails, keep the state and inspect the original client. Never retry by changing the input mode or discarding the binding.

### Manual setup for either route

~~~sh
umask 077
ledger="$HOME/.local/state/sohub/delivery"
bash scripts/remote/install.sh "$ledger"
~~~

This creates the private ledger directory if needed, installs the locked PHP dependencies without plugins or package scripts and runs local diagnostics. Composer may download packages. The installer leaves existing permissions unchanged and creates no service or network listener. Repeat only the offline checks with `php scripts/remote/link.php doctor "$ledger"`. This checks the runtime, tmux and the writable private ledger without connecting to a gateway, opening a pane or reading either credential.

Choose one authorized, running Codex or Claude Code conversation with a completed turn. Use the same client modes described above. Follow [the selection rules](link.md) to identify the exact executable, private tmux socket, pane ID and existing native JSONL file. The socket directory and ledger must be owned by you and mode 0700. Use absolute paths without symlinks for the socket, ledger and transcript. Keep one link per pane.

## Select the destination

For a standard installation set the two distinct trusted HTTPS origins without a trailing slash. Replace both examples with the operator-approved values.

~~~sh
route=https
export SOHUB_ORIGIN=https://hub.example.org
export SOHUB_MCP_ORIGIN=https://mcp.example.org
~~~

For Forge use the following settings instead, only after the [gateway conditions](#forge-gateway-conditions) are satisfied.

~~~sh
route=forge
export SOHUB_FORGE_AUTH_FILE="$HOME/.config/sohub/forge-auth"
~~~

The file holds one infrastructure Authorization value, including its Basic or Bearer scheme. No header name, cookies, other fields or additional lines. Use a separate, owner-only regular file (0600) at its absolute path, outside the checkout, without symlinks or other hard links. Never put either credential in an argument, environment value, command history or diagnostic output. Forge mode fixes both origins and rejects unexpected routes. The separate Forge-local adapter is unchanged.

## Received form files

The [session file tool](agent.md#reading-a-submitted-file) uses the bound API origin and the receiving session's authorization for a single upload. Keep the two HTTPS origins distinct. No credential, URL or local destination is supplied by the caller. A terminal relay or standalone Claude workstation owns the [private temporary copy](protocol/forms.md#reading-a-submitted-file) until expiry or normal shutdown. Check the reviewed version of both the client and the running relay before relying on this capability.

## Check, then start

In the same shell set the selected values for binary, socket, pane and log. Use a short display name and a future UTC expiry within the authorized host lifetime. For example, choose an hour only when the host grant covers it.

~~~sh
client=codex
name="Workstation Codex"
until=$(date -u -d '+1 hour' +%Y-%m-%dT%H:%M:%SZ)
php scripts/remote/link.php check "$route" "$client" "$binary" "$socket" "$pane" "$log" "$ledger" "$name" "$until"
~~~

The check keeps the process lock and transcript open across both HTTPS challenges and verifies the binding again afterwards. It does not read a SoHub host credential, register a session or submit anything to the editor. Forge probes use infrastructure authorization. A redirect, invalid certificate, unexpected response or wrong local binding blocks startup. Success establishes reachability only. It cannot verify the server feature switch, preservation of the second header, host rights or delivery.

From the intended receiving device, enroll this host in SoHub. Save its credential alone in a separate private file with the same protections. Point the shell variable host_secret_file to that file. Start only after verifying the selected pane and destination.

~~~sh
php scripts/remote/link.php start "$route" "$client" "$binary" "$socket" "$pane" "$log" "$ledger" "$name" "$until" < "$host_secret_file"
~~~

Startup repeats the checks and runs [the existing foreground link](../scripts/link.php). The host credential comes only from a redirected private regular file on standard input. The server issues a distinct session credential. After registration, send a harmless unique message from the intended phone, verify its receipt in that pane and confirm its linked answer on the phone. Check that no other pane received it. A disconnected WSL instance cannot relay messages. Stop the foreground link normally with Ctrl+C and confirm retirement before another registration. Resolve uncertain outcomes in the original conversation before sending again.

Ordinary replies need no extra options. Only when separately authorized, enable session sharing with SOHUB_SESSION_SHARING=1, explicit publication with both sharing and SOHUB_SESSION_OUTBOUND=1, or activity with SOHUB_SESSION_ACTIVITY=1. Export selected options before both commands. Enable guidance during eligible work with `SOHUB_SESSION_STEERING=1` only by explicit choice. For an optional text-only channel follow [both activation steps](channel.md). The wrapper deliberately omits machine and project labels. It does not expose host or folder names through activity. Explicit publication requires a short private ledger path (at most 65 bytes). The wrapper marks the link with SOHUB_REMOTE_PUBLISHER=1 for the [local agent publisher](agent.md). It clears other inherited SoHub features and supervisor channels. Keep the publisher socket private. For explicit MCP publication, configure `SOHUB_REMOTE_LEDGER` on the local MCP server with the same absolute ledger directory. Never pass either credential to the AI client.

## After a network interruption

Leave the foreground process running when it reports `Connection interrupted`. It keeps the original process, pane, transcript, session and expiry. During discovery or confirmation of an automatic reply, a temporary connection failure or HTTP 502, 503 or 504 allows up to 26 retries. Pauses increase from 300 ms to 15 seconds, totaling just under five minutes plus request time. Each retry checks the lease and binding. A reply keeps its request ID, parent, content and original expiry. A successful poll or confirmed reply restores the connection indicator. This says nothing about a particular phone message reaching the agent.

A lost registration, dispatch or acknowledgement gets no automatic replay. Invalid credentials, changed identity, expiry or exhausted retries stop the link. Inspect the original conversation and check the contact on the enrolling device. Confirm retirement or revoke that contact before starting again. After WSL shuts down or the process exits, a new start requires a fresh check and registration. The same selection keeps the same thread key. The continuous phone history groups eligible registrations by the conversation and its owner. A new registration still has its own contact ID. Do not copy pending writes between contacts or assume that a direct workstation channel has the terminal’s thread key. Never configure a restart loop. Messages and connection status cannot authorize a [protected operation](remote-approval.md).

## Forge gateway conditions

The infrastructure operator must protect both https://sohub.forge.sowapps.com/api/v1/ and https://sohub-mcp.forge.sowapps.com/mcp. Authenticate Authorization before forwarding. Strip that header or preserve only an already verified Basic value. Forward a single X-SoHub-Authorization unchanged. Reject duplicate fields and aliases at ingress. Never log either value on the edge, proxy or application. Keep the backend inaccessible from untrusted networks. Only then enable SOHUB_FORGE_EDGE_AUTH=1 in the Forge service environment. The default is off. Verify both paths after service recreation. A second bearer in Authorization is ambiguous and refused.

SoHub validates the inner managed bearer with its usual audience and access checks. The extra header works only on the exact HTTPS sites and paths for API and MCP. It cannot grant an OAuth session. An unconfirmed gateway policy, browser-only sign-in or stripped inner header blocks use. Do not send live credentials to discover gateway behavior.

## Offline verification

Run `python3 -IB tests/test_remote.py --binding` with Linux PHP CLI and POSIX for the local record and lock checks alone. This subset needs no Composer installation or tmux. It checks repeat binding, changed thread or mode, linked files, competing locks and a prepared direct channel.

The full exercise below additionally checks isolated installation and update, Codex and Claude terminal binding and recovery after a disconnect and a 503. Each simulated terminal keeps one registration and retires its original contact and instance. The linked return is exercised through the terminal-backed Claude channel. These checks do not prove a direct-channel handoff or a new registration retaining the previous contact.

Run `python3 -IB tests/test_remote.py` from the checkout as a non-root user with the prerequisites above, Python 3 and the OpenSSL command. The exercise uses synthetic credentials, a Composer stand-in, a dedicated tmux server, a simulated foreground client, temporary HTTPS sites and in-memory Forge transport and database substitutes. It checks setup, route refusals, one registration through a broken connection and a 503, lost registration, revoked access, lost identity, expiry, channel delivery during work, a single linked reply and retirement. Actual WSL clients, the gateway and the physical phone still require separate acceptance.
