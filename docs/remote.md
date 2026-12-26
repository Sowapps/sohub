# Connect a running agent on WSL

Use a trusted Linux account in the WSL distribution that owns the agent and tmux. The connector makes outbound HTTPS requests. It needs no database, web server, administrator credential, open inbound port or changes to network routing. Protect this account and the Windows host. A phone message can reach the agent with all of its current project permissions.

## Prepare the host

Use a trusted checkout outside any web root, Linux PHP CLI 8.5 with the [project extensions](../composer.json), OpenSSL, POSIX, PCNTL, proc_open and URL streams, Composer and tmux. Install the locked PHP packages with `composer install --no-dev --no-plugins --no-scripts --no-interaction`. Explicit MCP publication also needs Python 3 and the PHP CLI on the MCP process path. Use a private Linux filesystem for secrets and state. In a separate shell on the same host prepare a persistent directory.

~~~sh
umask 077
ledger="$HOME/.local/state/sohub/delivery"
mkdir -p "$ledger"
~~~

Choose one authorized, running Codex or Claude Code conversation with a completed turn. Use a direct foreground executable with no fallback shell. Follow [the selection rules](link.md) to identify the exact executable, private tmux socket, pane ID and existing native JSONL file. The socket directory and ledger must be owned by you and mode 0700. Use absolute paths without symlinks for the socket, ledger and transcript. Keep one link per pane.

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

## Check, then start

In the same shell set the selected values for binary, socket, pane and log. Use a short display name and a future UTC expiry within the authorized host lifetime. For example, choose an hour only when the host grant covers it.

~~~sh
client=codex
name="Workstation Codex"
until=$(date -u -d '+1 hour' +%Y-%m-%dT%H:%M:%SZ)
php scripts/remote/link.php check "$route" "$client" "$binary" "$socket" "$pane" "$log" "$ledger" "$name" "$until"
~~~

The check briefly takes the same local process lock used by the driver. It checks the binding and both HTTPS challenges without reading a SoHub host credential, registering a session or submitting anything to the editor. Forge probes use infrastructure authorization. A redirect, invalid certificate, unexpected response or wrong local binding blocks startup. Success establishes reachability only. It cannot verify the server feature switch, preservation of the second header, host rights or delivery.

From the intended receiving device, enroll this host in SoHub. Save its credential alone in a separate private file with the same protections. Point the shell variable host_secret_file to that file. Start only after verifying the selected pane and destination.

~~~sh
php scripts/remote/link.php start "$route" "$client" "$binary" "$socket" "$pane" "$log" "$ledger" "$name" "$until" < "$host_secret_file"
~~~

Startup repeats the checks and runs [the existing foreground link](../scripts/link.php). The host credential comes only from a redirected private regular file on standard input. The server issues a distinct session credential. After registration, send a harmless unique message from the intended phone, verify its receipt in that pane and confirm its linked answer on the phone. Check that no other pane received it. A disconnected WSL instance cannot relay messages. Stop the foreground link normally with Ctrl+C and confirm retirement before another registration. Resolve uncertain outcomes in the original conversation before sending again.

Ordinary replies need no extra options. Only when separately authorized, enable session sharing with SOHUB_SESSION_SHARING=1, explicit publication with both sharing and SOHUB_SESSION_OUTBOUND=1, or activity with SOHUB_SESSION_ACTIVITY=1. Export selected options before both commands. Enable guidance during eligible work with `SOHUB_SESSION_STEERING=1` only by explicit choice. For an optional text-only channel follow [both activation steps](channel.md). The wrapper deliberately omits machine and project labels. It does not expose host or folder names through activity. Explicit publication requires a short private ledger path (at most 65 bytes). The wrapper marks the link with SOHUB_REMOTE_PUBLISHER=1 for the [local agent publisher](agent.md). It clears other inherited SoHub features and supervisor channels. Keep the publisher socket private. For explicit MCP publication, configure `SOHUB_REMOTE_LEDGER` on the local MCP server with the same absolute ledger directory. Never pass either credential to the AI client.

## Forge gateway conditions

The infrastructure operator must protect both https://sohub.forge.sowapps.com/api/v1/ and https://sohub-mcp.forge.sowapps.com/mcp. Authenticate Authorization before forwarding. Strip that header or preserve only an already verified Basic value. Forward a single X-SoHub-Authorization unchanged. Reject duplicate fields and aliases at ingress. Never log either value on the edge, proxy or application. Keep the backend inaccessible from untrusted networks. Only then enable SOHUB_FORGE_EDGE_AUTH=1 in the Forge service environment. The default is off. This setting is deliberately absent from the current deployment. When the edge is approved, add `SOHUB_FORGE_EDGE_AUTH: "1"` to the PHP service environment, then recreate that service and verify both paths. A second bearer in Authorization is ambiguous and refused.

SoHub validates the inner managed bearer with its usual audience and access checks. The extra header works only on the exact HTTPS sites and paths for API and MCP. It cannot grant an OAuth session. An unconfirmed gateway policy, browser-only sign-in or stripped inner header blocks use. Do not send live credentials to discover gateway behavior.

## Offline verification

Run `python3 -IB tests/test_remote.py` from the checkout as a non-root user with the prerequisites above, Python 3 and the OpenSSL command. The exercise uses synthetic credentials, a dedicated tmux server, a simulated foreground client, temporary HTTPS sites and in-memory Forge transport and database substitutes. It checks route refusals, registration, polling, channel delivery during work, a single linked reply and retirement. Actual WSL clients, the gateway and the physical phone still require separate acceptance.
