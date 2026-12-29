<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# What a session connection offers

Open [session details](design/sessions-r33.html#details) for the current conversation. The summary describes this contact. It grants no access. The existing controls and server checks still decide whether a specific action can proceed. A name ending in Claude or Codex supplies no evidence.

## Connection evidence for v1.2.0-r33

| Connection | Terminal | Images sent from the phone | Agent conversations | Quota source |
| --- | --- | --- | --- | --- |
| [Codex or Claude terminal relay](link.md#temporary-terminal-images--v110-r1) | Requires sharing, explicit capture and a recent announcement | Requires the separate image capability | Requires outbound sharing and permission for the pair | A shared reading for that provider and server, if unambiguous |
| [Terminal-backed Claude channel](channel.md) | Same opt-in checks on its terminal relay | The text channel rejects image enrollment | Pair permission still applies. Peer notices have additional limits. | Same matching rule if the relay reports its server |
| [Standalone MCP workstation](workstation.md) | No pane access | Depends on the current workstation declaration | Supported only with the required capabilities and pair permission | The channel reports no quota. Never substitute a terminal account. |
| Awaiting first workstation connection | No pane access | No current availability until connected | No current availability until connected | No channel reading |
| Archived session or ordinary contact | The connection summary is hidden | No session inference | Existing history controls remain separate | No session attribution |

- [Registration](../scripts/link.php) separates images, sharing, outbound messages and terminal capture. [Session access](../src/Infrastructure/SessionAccess.php) records the capabilities. The [workstation grant](../src/Infrastructure/WorkstationGrant.php) can change image support on renewal.
- [Directory results](../src/Infrastructure/DirectoryQuery.php) expose `terminal.capture.v1` for the viewer and current binding after a host announcement within 20 seconds. This is eligibility at the last directory read. A frame needs its own [authorized request](../src/Infrastructure/TerminalImage.php). A missing announcement on a terminal can be temporary.
- The [directory](../src/Infrastructure/DirectoryQuery.php) identifies a pending workstation with `awaiting_workstation`. [Session activity](../src/Infrastructure/SessionActivity.php) reports `activity.workstation` for the leased instance. [The sheet](../web/live.js) distinguishes these from a terminal relay. A workstation heartbeat confirms the channel only. A stale or missing heartbeat cannot establish readiness.
- [Image input](../web/attachments.js) uses `image.receive.v1`. The summary also checks the current viewer's ability to send. [Pairing](../web/peers.js) requires an unexpired session offering `sync.session.v1`, `text.receive.v1` and `send.device.v1`, with directory, history and configuration rights. “By permission” describes the rule. The [dialogue service](../src/Infrastructure/AgentDialogues.php) verifies each pair.

## Reading the quota

The [host reader](../scripts/dev/quota.py) samples each provider separately and uses the fixed account label `forge`. A different server needs its own matching source. [Storage](../src/Infrastructure/Quota.php) separates the person, provider, account and time window. The [session view](../web/quota.js) requires the reported client and server to match exactly one account for that provider. A workstation stays separate even when its labels coincide. Personal settings retain the full authorized account list.

| Evidence | Display |
| --- | --- |
| Missing provider, missing reading, ambiguous accounts or different server | Unknown, without another account's windows |
| A reading older than 25 minutes | Old reading with its time. Any previous value is historical. |
| A window renewed since the reading | Unknown until a new reading |
| Fresh known zero | Exhausted for that window |
| All windows fresh and known | The gauge shows the lowest remaining percentage. The sheet keeps each duration and renewal. |

A shared reading cannot attribute consumption to one session. A quota does not diagnose a waiting message.

## Checks

Run `node tests/access/connection-features.cjs` for both languages, an offline channel, missing rights and a same-name workstation. In the [disposable browser fixture](../scripts/dev/README.md#repeatable-checks), run `SOHUB_BROWSER_ONLY=quota-gauge php tests/access.php --browser`. [The browser cases](../tests/access/quota-gauge.cjs) cover account ambiguity, changed capabilities, a channel with matching labels, stale and exhausted readings and a 320-pixel sheet. Use `guided`, `lists`, `peers` and `session-sheet` in the same fixture for existing notices and controls. These are simulated observations. An installed workstation and provider access require separate checks.
