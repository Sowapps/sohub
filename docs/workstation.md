# One MCP for Claude Code on the workstation

Use an approved interactive [Claude Code channel](https://code.claude.com/docs/en/channels). One local Python process implements the stdio MCP server, polls SoHub over outbound HTTPS and publishes linked replies, questions and plans. No PHP, additional daemon, tmux access, inbound port or phone key transfer. Use this adapter on one authorized conversation only. No automatic terminal fallback.

## Initial setup by the workstation administrator

Check out the reviewed revision on a Linux filesystem in WSL. In these examples the checkout is `$HOME/sohub`. Keep the Claude client, its conversation, all three private credentials and the Forge account on that workstation.

1. In the intended project, confirm channels are enabled for the account and the administrator permits `sohub@sohub-workstation` in the effective channel plugin list. An ordinary MCP installation can start successfully while Claude ignores incoming events. Validate both manifests before enabling them.
2. Run `python3 -IB "$HOME/sohub/scripts/remote/claude-channel.py" --prepare` as the workstation owner. It creates `~/.local/state/sohub/claude/keys.json` once. Repeating the command prints the same three SHA-256 fingerprints. Send **only that public JSON** to the SoHub administrator through the authenticated deployment channel. Check its origin and agreed device before enrollment. Never send the key file.
3. Configure the existing Forge account as a single Basic authorization value in `~/.local/state/sohub/claude/forge` (owned regular file, mode 0600, directory 0700, no links). No credential belongs in a command, plugin settings, environment variable or ticket. SoHub presents this value as Authorization, with its own bearer in X-SoHub-Authorization. Redirects are rejected.
4. Use this plugin installation from the intended project. Keep the scope local. Do not also register the same MCP manually.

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

The deployment owner selects the existing authorized local pairing source. Verify the three fingerprints with the workstation administrator. Use the [scoped enrollment command](../scripts/dev/README.md#workstation-channel) once. A duplicate request is refused. If the result is uncertain, inspect the assigned contact before another action. No deployment operator needs the workstation's credentials.

A grant is bound to the initial organization, owner, device, host, contact and instance. The host can only poll, dispatch, acknowledge and report activity. It cannot register other agents. The session can reply through the MCP service. The long-lived renewal credential can only refresh this binding. No credential is returned by refresh. The grant checks the authorized viewer and both endpoints at renewal, including after sleep. Revoking the device, ending the contact or removing access prevents further renewal. The lease lasts up to 24 hours, with an hourly check and renewal during its last eight hours. Protect all local files as a unit. Do not clone a workstation's state.

## Acceptance

- Verify the client processes a connection probe by calling `sohub_ready` with its exact one-time challenge. No phone message is claimed before that confirmation. A successful stdio flush alone cannot prove a client turn. Only one active reader can hold the state directory.
- Send one short phone message. In the same conversation, use `sohub_post` with the original message ID as `reply`. Test `sohub_question` and `sohub_plan` similarly. The client must explicitly call these tools. A text response in the terminal stays there. Test one GO button, a reply with two choices, a brief network loss and reconnection without a duplicate. Compare the contact before and after resuming.
- For a [custom response button](agent.md#custom-response-button), add only `reply` to the example's `message` and `form`, using the outer mobile message ID. The workstation supplies the request ID and expiry. Ordinary questions last five minutes. Declared actions and plans last up to 24 hours. Check that the button returns an answer and the same form with `GO` as its button text is refused. No deployment occurs.
- Peer notices carry the author and dialogue ID only. They are informational and grant no permission. A phone message or a button press cannot replace a [protected approval](remote-approval.md). The channel does not offer remote permission relay, terminal access or image input.
- The private receipt file holds binding IDs, outstanding evidence, bounded identifiers and request fingerprints. No transcript is imported. A lost acknowledgement can be retried with its original ID. An uncertain notification must never become a second command.

Use the [client notes](clients.md) and [acceptance cases](governance/acceptance.md) to separate simulated coverage from a verified round trip on the actual device.
