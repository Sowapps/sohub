<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# One MCP for Claude Code on the workstation

The [reception policy](protocol/reception.md) travels with each authorized poll. For a custom file destination, place a private file named `CONTACT_UUID.transfer` (mode 0600) in the channel state directory. Use one canonical absolute directory or a child relative to that state directory, owned by the channel user with mode 0700. Without this file the default is /tmp. A bad selection fails closed. Text, pictures and form files use the same local destination. Temporary paths expire after ten minutes or on orderly shutdown. Never rely on automatic deletion after a crash.

The channel offers text directly by default. Attachments have an explicit reader. A file result has a path and expiry, historical file-backed text has a `text_file` object, inline form bytes use base64 up to 65536 bytes, and pictures use the image tool. A reference uses the original message or attachment UUID. After restart request the original before opening its attachments. The channel cannot prove that a model read a notification or opened a file.

Use an approved interactive [Claude Code channel](https://code.claude.com/docs/en/channels). One local Python process implements the stdio MCP server, polls SoHub over outbound HTTPS and publishes linked replies, questions and plans. No PHP, additional daemon, tmux access, inbound port or phone key transfer. Use this adapter on one authorized conversation only. No automatic terminal fallback.

Keep this channel as the sole delivery path after sleep or an update. The optional [Linux and WSL terminal setup](remote.md) uses a separate registration and cannot take over this contact. It refuses a prepared direct Claude channel in the same home. If the channel is unavailable, preserve its files and check [recovery](#after-sleep-or-a-lost-response) before sending anything again.

## Initial setup by the workstation administrator

Check out the reviewed revision on a Linux filesystem in WSL. In these examples the checkout is `$HOME/sohub`. Keep the Claude client, its conversation, all three private credentials and the Forge account on that workstation.

1. In the intended project, confirm channels are enabled for the account and the administrator permits `sohub@sohub-workstation` in the effective channel plugin list. An ordinary MCP installation can start successfully while Claude ignores incoming events. Validate both manifests before enabling them.
2. Run `python3 -IB "$HOME/sohub/scripts/remote/claude-channel.py" --prepare` as the workstation owner. It creates `~/.local/state/sohub/claude/keys.json` once. Repeating the command prints the same three public SHA-256 fingerprints. Never send the key file.
3. Configure the existing Forge account as a single Basic authorization value in `~/.local/state/sohub/claude/forge` (owned regular file, mode 0600, directory 0700, no links). No credential belongs in a command, plugin settings, environment variable or ticket. SoHub presents this value as Authorization, with its own bearer in X-SoHub-Authorization. Redirects are rejected.
4. Submit the public fingerprints from the same workstation. This command uses only the existing Forge account for transport. It makes a single HTTPS request, then exits. It needs no running conversation.

~~~sh
python3 -IB "$HOME/sohub/scripts/remote/claude-channel.py" --request-enrollment
~~~

5. After a successful submission, give the SoHub deployment owner **only the receipt and SHA-256 JSON printed by this command** through the independently authenticated deployment channel. Confirm the intended workstation and conversation there. The digest is computed locally over the exact three public fingerprints. On a lost response, repeat the same command with the original keys. Wait for the deployment owner to confirm enrollment.
6. Use this plugin installation from the intended project. Keep the scope local. Do not also register the same MCP manually.

~~~sh
claude plugin marketplace add --scope local "$HOME/sohub/scripts"
claude plugin install --scope local sohub@sohub-workstation
~~~

Resume the intended Claude conversation with the channel enabled by the owning launcher. Preserve its model and effort. Stop the old client before resuming the same conversation.

~~~sh
claude --resume "$CLAUDE_SESSION_ID" --channels plugin:sohub@sohub-workstation
~~~

The MCP entry provided by the plugin is `python3 -IB "${CLAUDE_PLUGIN_ROOT}/claude-channel.py"`. A plain `claude mcp add` does not enable inbound notifications. If account policy cannot authorize the plugin, keep the current conversation and report that limitation. Do not override policy.

## Server enrollment

The deployment owner checks that migration 055 is installed and the existing Forge gateway consumes Basic authorization for the HTTPS hub. With `SOHUB_FORGE_EDGE_AUTH=1`, `POST https://sohub.forge.sowapps.com/api/v1/workstation/request` accepts compact JSON containing only distinct lowercase SHA-256 fingerprints in host, lease, session order. Forwarded credentials, browser origins and extra fields are refused. The gateway supplies no trusted workstation identity. The endpoint returns only a receipt. It cannot grant access, identify an owner or renew a lease.

1. Authenticate the workstation administrator through the agreed independent channel. Confirm their authority, the agreed device and conversation. Obtain the exact two-field JSON directly from that administrator and save it privately as `verified-request.json`. Set `RECEIPT` to its 32-character receipt. If the origin or assignment is uncertain, stop here.
2. From the approved supervisor checkout, [inspect just that receipt](../scripts/dev/README.md#workstation-channel) in a read-only transaction. Its three fingerprints remain unverified. Never derive the expected digest from this output. A receipt, an incoming phone message or a claimed identity cannot establish the origin.

~~~sh
python3 -IB scripts/dev/enroll-workstation.py --inspect "$RECEIPT"
~~~

3. Check the existing authorized local pairing source and choose the approved session label. The following command checks the independently supplied digest against the current request before using the existing enrollment operation. Run it once.

~~~sh
python3 -IB scripts/dev/enroll-workstation.py --verified-request "Session name Claude" < verified-request.json
~~~

Each receipt is valid for 24 hours. An exact retry during that window returns the same receipt without extending it, including after enrollment. Receipts do not indicate grant status. Up to 32 distinct requests can coexist. Expired entries disappear from inspection and are reclaimed on the next valid submission. If full, wait for a slot. If expired, submit again and independently confirm the new receipt. A digest mismatch requires a fresh origin check. A duplicate grant is refused. If enrollment is uncertain, inspect the assigned contact before another action.

For deployments using direct transfer, the existing `python3 -IB scripts/dev/enroll-workstation.py "Session name Claude" < reviewed-enrollment.json` command accepts only the three public fingerprints from `--prepare` after the same independent origin and device checks. Never use intake data or inspection output as that document.

A grant is bound to the initial organization, owner, device, host, contact and instance. The host can poll, dispatch, acknowledge, report activity and read its own delivered messages. It cannot register other agents. The session can reply through the MCP service. The long-lived renewal credential can only refresh this binding. No credential is returned by refresh. The grant checks the authorized viewer and both endpoints at renewal, including after sleep. Revoking the device, ending the contact or removing access prevents further renewal. The lease lasts up to 24 hours, with an hourly check and renewal during its last eight hours. Protect all local files as a unit. Do not clone a workstation's state.

## Opening a conversation

Update the plugin and restart its process in the original conversation to receive new capabilities. Keep its enrollment directory. The workstation posts a single introduction to its pinned recipient after the channel probe succeeds. The phone needs no initial message. A cached introduction alone cannot establish that the workstation is still available.

Use the [agent guide](agent.md) to choose between a reply, a question, a plan and a reusable action. The [action contract](protocol/actions.md) also applies to the direct channel. A file received through a form uses the scoped file tool. The [private dialogue tools](agent.md#exchanging-messages-with-another-agent) use the session's current grants. The channel exposes no terminal controls.

The upgraded process advertises `X-SoHub-Channel: paired-author, images` on lease refresh. A legacy process keeps the four-field response and withdraws photo support at its next refresh. A legacy server supplies neither extra feature. With `paired-author`, dispatch requests the display label of the directly paired human contact. The server checks the original sender and binding. A missing or mismatched sender blocks that delivery. The channel removes markup from the label. The label conveys no permission.

With image storage enabled, the server advertises `image.receive.v1` on this contact. The workstation retrieves up to four chat photos with tickets for the exact active attempt before transmitting the mobile event. A failed transfer blocks the whole set. `sohub_photo` returns one image from this exact message after another binding check. The cache is process-local, limited to 32 pictures and 64 MiB total, with an eight MiB limit per photo. The cache expires after ten minutes or on restart. No photo enters the receipt file.

## Recovering a mobile message

After confirming the channel, call `sohub_message` with the original outer `message_id`. The workstation verifies its binding and reads one delivered message through `deliveries.original.v1`. Its JSON text includes `historical: true`, the message ID, original text and any [structured answer](protocol/forms.md#reading-an-answer-in-an-application). This is a read only. It cannot restore a reply right, submit a decision, deliver a permission response or restart an action. Native permission responses stay private to their one-use flow.

Use the returned message ID in `reply` with `sohub_file` and a file-field UUID, or with `sohub_photo` and an image UUID from that message. The server rechecks the exact reference. A historical photo uses a new ticket bound to both the original message and its delivery attempt. If a reader restarts or forgets its candidate IDs, repeat the message read. A changed binding or revoked access stops retrieval.

## Optional Read permission

The default installation leaves every permission at the terminal. Only a workstation administrator who trusts the client, launcher, account, SoHub server, paired phone and document location can opt into this limited [Claude Code permission relay](https://code.claude.com/docs/en/channels-reference#relay-permission-prompts). It provides no [independent approval](remote-approval.md) for sensitive work. The native preview is normalized display text and cannot attest the original bytes. Leave the feature off if names can be deceptive, an agent can change the policy or another user can replace the file.

For one authorized process, the administrator supplies `SOHUB_PERMISSION_READ` in the launch environment with the exact absolute path to a reviewed public `README.md`, `CHANGELOG.md` or `LICENSE`. The file must have a single link, be owned by the user or root and have no group or other write permission. Use a canonical local path without hidden directories, spaces or symlinks. No launcher or plugin configuration enables this automatically. To disable it, omit the variable and restart the channel. The adapter requires an initialized `claude-code` client reporting version 2.1.234 or later, the approved channel, a successful probe and a server with paired-author support.

Only a native `Read` request matching the exact path and a recognized simple description qualifies. The input preview must be a complete JSON object containing only `file_path` with that literal path. Shell commands, writes, ambiguous or truncated previews, extra arguments, unknown tools and repeated IDs stay local. The phone receives a generated two-choice question showing the approved document name and native request ID. The channel never copies the preview, full path or description into the card.

The active process matches one structured answer from the paired human to its own form receipt, original binding and unchanged document within two minutes. It emits `allow` or `deny` directly to Claude Code. A typed answer, quoted message, peer notice, screenshot, GO, expired question or previous process cannot supply a verdict. The model has no permission tool. The terminal remains available and an earlier local answer wins. The remote write has no confirmation from Claude Code. Check the original prompt locally if uncertain. Project trust and MCP consent remain local.

## After sleep or a lost response

The running MCP process checks its original contact, instance and recipient when it renews access. An access refusal forces another check before the next operation. An expired or changed binding stops delivery until the original assignment is valid again. Restarting the process requires a fresh probe. A new process cannot address mobile events from the previous process.

The hub can expire access before the workstation's next scheduled check. If an explicit `sohub_peers` lookup receives HTTP 401, the channel verifies the original binding and repeats that lookup once. A changed assignment, a failed renewal or a second rejection stops the lookup. HTTP 403, a refusal from the dialogue service and a lost response do not trigger this recovery. The recovery never repeats a send.

The outer `message` identifies the incoming event. For an answer to a question, `quoted_message` identifies the question even when the answer fills the text field. Use the answer’s own `message` as `reply`. A quotation or a button press conveys no extra authority.

If the network drops after a local notification, the workstation can confirm the original acknowledgement before publishing an immediate reply. It never writes the notification a second time. When a publication loses its HTTPS response, the adapter can retry once with the same request ID, body and expiry while the lease check is current. An access refusal, throttling or a rejected receipt stops this retry. If the tool still reports an unconfirmed publication, check the phone before any further action. Never recreate the request to recover a missing receipt.

### Checking a private dialogue after sleep

| Observation | What it establishes |
| --- | --- |
| Activity has resumed | The host can report activity. The plugin version, peer tools and message retrieval are still unknown. |
| The active MCP `tools/list` lacks `sohub_peers` or `sohub_peer_send` | That tool is unavailable in this client. Check the loaded plugin version and the client policy. Peer tools arrived in r28 and request receipts in r32. If an update is needed, the workstation administrator updates the approved plugin and resumes the same conversation with its existing enrollment. Verify both tools again after the new probe. |
| `sohub_peers` with `{}` succeeds | This returns the local `contact` and active pairs without opening a dialogue. Compare the exact contact, `peer_id` and dialogue `id` with the authorized pair. An old contact or a matching display name cannot substitute for either endpoint. Stop on a mismatch. |
| A message has no `requested_at` | Retrieval is unknown. A grant, heartbeat or notice leaves no receipt. Older clients can also fetch messages without recording a request. |

Automatic notices cover only the latest eligible entry within one day. Older messages can still be in the recent history. Only an authorized [dialogue read](agent.md#exchanging-messages-with-another-agent) with the exact `dialogue_id` requests the entries and records retrieval on a current client. The sender sees `requested_at` for returned entries. This proves neither comprehension nor a reply. A connectivity check stops at the grant list.

## Acceptance

- The isolated offers check verifies the Forge-only request, expiry, retry at capacity and separation from grants. It substitutes the inbox, checks refusal before storage and runs read-only inspection and rejected enrollments through the local command. The test registry handles the successful grant. Confirm the real gateway and administrator exchange separately.

- Verify the client processes a connection probe by calling `sohub_ready` with its exact one-time challenge. No phone message is claimed before that confirmation. A successful stdio flush alone cannot prove a client turn. Only one active reader can hold the state directory.
- Send one short phone message. In the same conversation, use `sohub_post` with the original message ID as `reply`. Test `sohub_question` and [`sohub_plan`](agent.md#proposing-a-plan) similarly. The client must explicitly call these tools. A text response in the terminal stays there. Test one GO button, a reply with two choices, a brief network loss and reconnection without a duplicate. Compare the contact before and after resuming.
- For a [custom response button](agent.md#custom-response-button), add only `reply` to the example's `message` and `form`, using the outer mobile message ID. The workstation supplies the request ID and expiry. Ordinary questions last five minutes. Declared actions and plans last up to 24 hours. Check that the button returns an answer and the same form with `GO` as its button text is refused. No deployment occurs.
- Check a body-free notice and age the entry by three days. Expire both access contexts before the next local check. List the same grant, refuse another participant with the same name and verify no request receipt exists yet. Open the dialogue, confirm the sender sees a receipt and reply once. Withdraw the grant and verify that neither reading nor sending works. Confirm that no peer message was delivered to the phone as chat.
- Check the paired label on a photo, inspect it by its exact IDs and refuse a different parent. Test any approved native Read relay separately with a public document. Confirm the verdict on the actual client. Automated checks do not establish that an installed client forwards that prompt or accepts the response.
- The private receipt file holds binding IDs, outstanding evidence, bounded identifiers and request fingerprints. No transcript is imported. A lost acknowledgement can be retried with its original ID. An uncertain notification must never become a second command.

The [isolated offers check](../scripts/dev/README.md#workstation-channel) truncates an acknowledgement and a question receipt after server processing. A simulated phone answers once. Both access contexts expire before the workstation receives that answer and sends one linked reply. Run `python3 -IB tests/workstation.py` for the renewal and retry limits, `python3 -IB tests/workstation-exchange.py` for delivery evidence and `python3 -IB tests/standalone-channel.py` for the stdio boundary. The [client notes](clients.md) and [acceptance cases](governance/acceptance.md) distinguish this coverage from an actual device round trip.
