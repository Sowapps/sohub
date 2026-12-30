# Client and host compatibility

## Permission lifetime · 30 December 2026

The adjacent-tool exercise in [the MCP launcher fixture](../tests/mcp-launch.py) uses a local model and disposable MCP server. On Codex 0.180.0 digit 3 alone selected the permanent choice in the tested four-item MCP menu. A second menu could appear before a return to the editor. An unknown terminal receipt coincided with a call observed at that server. A new process prompted again when the transport had been supplied only on the command line. In the complete configuration case the two remembered tools proceeded and an unrelated tool still required a choice. These results cannot identify the keys sent on an earlier installation. See [permission evidence](protocol/permission-evidence.md).

The [scope exercise](../tests/permission-scope.py) counts operations reaching an isolated MCP server. On Codex CLI 0.180.0 and Claude Code 2.1.358 a refusal produced no call. A one-time answer allowed exactly one call and the next needed a decision. A remembered grant survived a fresh client in the same project. A different tool on the same server still prompted. Codex also offered a session choice which expired at restart. Claude offered a project rule for this tool. Its file editor can instead offer a wider editing mode for the session. Read the actual scope on each prompt.

In the Codex fixture, an incomplete server entry on disk allowed the CLI override to work during the session but prevented a lasting decision from being saved. A complete transport definition restored persistence. Investigate repeated prompts by checking the stored transport and the client’s diagnostics. The [mobile receipt](protocol/permission.md) only covers the current response. If another prompt immediately follows, the receipt can remain uncertain even when the previous call reached the tool. A missing receipt is never a reason to repeat a press.

## Permission dialogs and saved images · 29 December 2026

Codex CLI 0.180.0 and Claude Code 2.1.358 displayed actual permission dialogs with loopback models. Their native prompt styles differ. The relay checks the live selected row and matching bottom choices together. Both clients dismissed a prompt on a single explicit mobile cancellation. A prompt-like line in a transcript is insufficient. Neither a permission notification nor an image authorizes a key. The truncated terminal input and MCP variants have synthetic layout coverage. No physical push delivery is inferred. See [the repeatable exercises](../scripts/dev/README.md#transfer-directory-for-a-paired-terminal).

Terminal `sohub_photo` returns one authorized attachment from a delivered message. `sohub_captures` queries the paired app for saved screens. Both return native image blocks. Claude also caches its tool result separately. See [managed tool access](#managed-tool-access) for current launch settings. A client approval and the local album setting are independent.

## Long mobile messages in paired terminals · 28 December 2026

The [session guide](agent.md#reading-a-long-mobile-message) now covers `sohub_message` on Codex and Claude Code terminal links with a local publisher. This replaces a private text path for new indirect messages on those links. An older client can retain its previous tool list. Check [launch permissions](#managed-tool-access) after restarting.

Codex truncated a 16,384-character result before it reached the local model. To keep the text intact the bridge caps each page at 4,096 UTF-8 bytes. The paired reader has to confirm each page in order before the relay can report a start.

Run `python3 -IB tests/terminal.py codex-incoming claude-incoming` with the [terminal prerequisites](../scripts/dev/README.md#repeatable-checks). The native fixture grants only the tested MCP calls in a disposable client and checks the text at the local model and the correlated reply. The companion exercise supplies a test caller identity for five ordered messages including one image caption, recovery, loss of pairing during delivery, revocation and cleanup. Live client permissions and tool discovery still need verification on the intended session.

## Dictation at 30 and 90 seconds · 28 December 2026

[Reproduce the measurements](dictation.md) with Chromium and Parakeet TDT 0.6B v3 int8 on two CPU cores. The French clip repeats every five seconds with almost no gap between repetitions. Compare to the same decoder on one complete clip. These are elapsed times from Stop to idle on a development host, including the last 350 ms of listening.

| Test input | Original at 30 s / 90 s | Updated at 30 s / 90 s | Observations |
| --- | --- | --- | --- |
| French bundle | 1.757 s / 2.120 s | 0.713–0.763 s / 0.714–0.814 s | Three runs with earlier breaths. Zero word differences from the separate 132 and 396 word references. Originally two differences at each length. |
| Synthetic English | 0.368 s / 0.368 s | 0.363 s / 0.363 s | No new recognition after Stop, before or after. The initial benchmark ended the audio stream at the tap. The updated one also feeds silent frames during the margin. |

For a French control, reusing identical samples alone took 1.917 s on the 90 s test with two word differences. Allowing a 200 ms breath after six seconds reduced the last decoding window. A 300 ms alternative also worked on this clip but missed the shorter tested breath. The final French pass still changed the draft. Keep it when the audio changes. User edits and immediate sending take precedence. Preview counts vary with timing and host load. These measurements do not show a general reduction in CPU cost, accuracy on natural conversation or latency on a real phone.

## Two-screen inbox · 28 December 2026

A browser fixture holding the global unread flag true failed to fetch the second unread thread within four seconds on the previous implementation. The [navigation regression](../tests/access/preload-navigation.cjs) replays an unchanged flag, a lost connection and changed content behind an identical preview. With ten new contacts and the first history held back, the fourth now arrives while the first is still pending. Only four histories were requested. The test uses Chromium and a simulated directory, not an Android background transfer.

## Reaction adapters · 28 December 2026

The local MCP bridge and the remote Claude channel share a [reaction schema](../scripts/remote/exchange.py). Discovery in a new bridge does not change the tools negotiated by an existing agent. Check the actual client before claiming availability. The [local discovery test](../tests/test_mcp_client.py) and [channel test](../tests/standalone-channel.py) cover routing independently. Automatic permissions did not expand. On browsers without Intl.Segmenter, separate keyboard emoji with spaces.

## End of a disposable terminal test · 28 December 2026

Claude Code wrote to its private test directory after tmux acknowledged shutdown. Four model receipts were present but cleanup failed. The [terminal fixture](../tests/terminal.py) now waits for the pane processes before removing that directory. A missing exit within five seconds fails the test. The browser and client checks run on private tmux sockets with a loopback model. Do not apply fixture cleanup to a real conversation.

## Shared mobile reads · 28 December 2026

A simulated phone reached 164 of 180 shared requests with 13 seconds left before the final switch from on-demand to continuous updates. The connector received a rate limit and the phone could remain on Checking. Measure request counts separately from processor load. Limit passive form discovery to the visible list, reuse recent timing preferences when opening details and respect Retry-After when checking the configured revision. Preserve immediate user refresh and prompt delivery. Test the switch in [both clients](../tests/bridge.cjs) and repeat [contact refresh](../tests/access/continuations.cjs) while a form remains available.

## Claude Code channels · 28 December 2026

The “sohub” channel label identifies the configured source. The [plugin](../scripts/remote/.claude-plugin/plugin.json) registers the MCP server under that name. Renaming that source affects the whole link and its registration. An individual message cannot choose its channel name. [Claude Code channel reference](https://code.claude.com/docs/en/channels-reference) describes channel metadata separately from visible content.

The [adapter](../scripts/remote/claude-channel.py) sends a mobile origin, message ID and optional quoted ID. It supplies no human name. A peer notification also carries an author contact ID. Neither a visible label nor a name typed into a message establishes authority. A future attribution display needs a verified sender supplied by the binding.

## Idle delivery · 27 December 2026

Codex CLI 0.180.0 and Claude Code 2.1.358 were exercised against a local model. With a six-second idle interval and twenty staggered arrivals per client, 7 Codex and 6 Claude attempts began in under two seconds without a wake signal. The observer input raised this to 20 for each. The 95th percentile in both signal runs was 518 ms. These are terminal adapter measurements. A separate [disposable database test](../tests/discovery-latency.py) checks the source of the signal. Neither observation includes the phone network, model response time or operator approval. See [the reproduction procedure](link.md).

## Claude Code 2.1.358 · 27 December 2026

In the interactive, isolated HTTP-model fixture, Claude started the MCP process and accepted a local notification write but its expanded status reported channels unavailable. No event reached the model. The same is possible after an ordinary MCP installation. Local writes only establish transport. The [workstation adapter](workstation.md) verifies a control event before polling. See [Anthropic channel availability and managed policy](https://code.claude.com/docs/en/channels) and the [notification contract](https://code.claude.com/docs/en/channels-reference). The real workstation needs its own test. Version 2.1.358 validated both local manifests in strict mode.

At resume, a Claude transcript can exceed the 32 MiB dialogue window. A task notification may start a new visible answer without a newly typed prompt. Check the skipped prefix once for prior private notices, including queued commands. If a record exceeds 16 MiB or cannot be decoded, retain uncertainty. Never convert transcript size alone into a permanent private-peer marker. Keep notification bodies, tools and internal reasoning private.

## Active delivery · 27 December 2026

With Codex CLI 0.180.0 and an isolated model, explicit guidance with images after keyboard input joined the same root. A Tab would have created a separate turn. The running model request can close its stream when interrupted. Check the actual user input event, unique references and audience in [the terminal exercise](../tests/terminal.py). Timing still depends on the client and any pending tool. A queue receipt alone never proves intervention. Claude Code uses its own queue. Check for the exact queued command in its transcript or the separate input when a turn ends first. The same receipt cannot stand for both outcomes.

## Managed tool access

The [optional complete profile](../scripts/dev/README.md#complete-session-tool-profile) grants the current session tools by exact name after administrator review. It does not change the default supervisor launch. In a disposable Codex CLI 0.180.0 and Claude Code 2.1.358 fixture on 30 December 2026, two consecutive processes with the same stored rules could read and update a simulated task. An explicit peer send denial remained effective. An identical task read on the other server asked for approval. Run `python3 -IB tests/mcp-launch.py all` for that comparison. This exercise cannot establish the permissions of an existing client or another installation.

On 30 December 2026 the operator approved access to mobile content during a blocked turn. New [supervisor launches](../scripts/dev/adp.py) add three exact read tools to the original nine. `sohub_message` and `sohub_photo` require the original delivered envelope and a verified route on the same live pairing. `sohub_captures` requires the paired phone's album permission and the bound session. This replaces the earlier launch list for both clients. File downloads, task tools and reactions retain ordinary client prompts. Never grant a server wildcard. Existing processes retain their startup options. The [contract check](../scripts/dev/mcp-policy.py) rejects redirected paths.

For the operator's requested access check before unattended work, the launcher starts a separate local bridge for up to three seconds, checks its identity and requires the complete reviewed inventory by exact name. It only initializes and lists tools. A failed check or unreadable settings suppress the extra permissions. Codex retains explicit prompts and filters. Claude excludes tools covered by local ask or deny rules from the launch allowance. [Offline tests](../tests/mcp-policy.py) check these options and refusals. Repeat the native launch exercise after changing the inventory. Earlier native observations on Codex CLI 0.180.0 and Claude Code 2.1.358 cover the previous nine-tool inventory.

Count the bridge inventory before any client filtering. A shorter list inside the client can be the intended result of those filters. A Claude denial on `mcp__sohub-session__sohub_plan` excludes that tool even when the remaining tools are allowed. The client default never cancels individual restrictions. These checks cover supervisor launches only. The operator controls the launch and publication scope. Passing tests or permission to call a tool alone never authorizes publishing a proposal.

The [preflight](../scripts/dev/README.md#unattended-diagnostics) compares the running client’s arguments with the expected bridge and scoped permissions. It checks system, user and project configuration files currently on disk. The diagnostic reports matching restrictions without changing the client or failing the local policy inspection. It flags them conservatively even if another layer might supersede it. A match cannot establish what the client loaded earlier, remote policy, pairing, or whether the next action will prompt.

The [isolated launch exercise](../tests/mcp-launch.py) uses a local model, real client processes and a simulated outbound adapter. A plan and a question succeeded on each client. The same plan on a different server requested approval. Codex kept explicit prompts and positive and negative tool filters. Claude kept a denied tool unavailable. The disposable clients use a fresh configuration, Codex without its daemon and Claude in manual mode with isolated MCP configuration. These observations exclude existing sessions, live phone receipt and organization policy.

Use the [session procedure](agent.md#session-tools) until a new authorized launch. The [administrator fragments](../scripts/dev/README.md#managed-client-permissions) remain available for other launchers. No global setting changes. The common host launcher continues to own the terminal.

## 26 December 2026 · Codex CLI 0.179.0, tmux 3.6

The [permission journey](../tests/bridge.cjs) uses Chromium mobile emulation, a loopback model, a real Codex permission in an isolated pane and a harmless file marker that must remain absent. Escape ended the root with `turn_aborted` and reason `interrupted`. Waiting for `task_complete` alone stranded the next message. Check the last matching start and pinned empty editor before accepting more input. A native interruption supplies no answer. A delayed abort from an earlier root must leave the later task protected. The [counterexamples](../tests/turn.php) include long turns and incomplete evidence. No inference about other layouts, installed Android, or the cause of the original report. Claude Code 2.1.358 retains its own terminal checks.

Last checked on 26 December 2026. Record the date, executable and launch mode, observed behavior, failure case, workaround, proof and limits for each change. Match the executable of the running process before transferring results to an installed upgrade. Keep real session references, screenshots and measurements private.

## What was exercised

On 26 December 2026, Codex CLI 0.179.0 and Claude Code 2.1.358 were run in isolated tmux sessions with local model fixtures. Codex accepted Escape on an unknown menu. Claude received a manual interruption during work. The native terminal check also covers five ordered messages including an image. The [automatic rule](protocol/cancel.md) accepts only a pinned Claude selection fixture. Escape is client-specific, and delivery of a key alone proves no change of state. A reset color sequence, a typing cursor, a work indicator or a permission prompt must fail the automatic check. A local fixture cannot establish compatibility with every layout.

On Android Browser Helper 2.8.0 with AndroidX Browser 1.10.0, a simulated quality error triggers the original callback exception on the JVM. A late splash callback could grant access before starting an activity. The recovery path now cancels the pending launcher first. Run the [Android checks](android.md) and record device evidence independently.

On 26 December the Claude Code terminal showed a numbered selection with “Type something”, “Submit”, “Enter to select” and “Esc to cancel” while no prompt could accept text. The linked process and a quota reading alone cannot identify that state. Require the current styled selection and controls to report a question. Never synthesize a selection. Check both the live cursor and a historical quotation in `tests/editor.php`. See [ordered input](protocol/batch.md) for the Codex and Claude loopback exercise and its interpretation.

| Component | Evidence and scope |
| --- | --- |
| Codex CLI 0.179.0, tmux 3.6 | Real terminal, isolated home and loopback model. Direct launch and the foreground child of a Bash pane both passed the [terminal exercise](../tests/terminal.py). Earlier direct resume passed with both screen styles. A shared daemon that alone holds the transcript cannot establish ownership for this adapter. |
| Claude Code 2.1.347, tmux 3.6 | Real terminal, isolated home, loopback model. Idle text, UTF-8 fragments, an image path, a linked answer and permission detection. Require the exact event chain through turn duration. A tool result is intermediate. Guidance during work was added on 2.1.358: the transcript records `queue-operation` on entry and a `queued_command` attachment when the turn takes it. |
| Mobile Chromium | [Browser checks](../tests/access/browser.cjs) use a synthetic device. A separate physical Android exchange before this increment supplied three readable JPEGs to the active conversation. The state at delivery was unknown. Rerun on physical Android for keyboard movement, image quality, background suspension and notifications. |
| Linux test host | Ubuntu 26.04.1 x86_64, PHP CLI 8.5.14, PostgreSQL 18.7, nginx 1.28.3 and Node 24.24.0 in the isolated exercise. Docker CLI 29.10.2 and Compose 5.8.1 observed separately. Verify container health independently of the local versions. |
| Additional clients | No Gemini or OpenCode terminal exercise. Require a proven identity, input boundary and final event before advertising capabilities. |

### Terminal evidence

- A Codex process can hold several rollout files when it delegates. Pin the original file, executable, foreground process, inode and thread. Accept extra files only with a complete first metadata record naming this root as direct parent, depth one and matching file identity. Never ingest child messages. A second root, missing record or changed owner stops the link. See [the ownership check](../src/Link/CodexLogs.php) and [diagnostic cases](../tests/forge.py).
- In the tested English layout, Tab enqueues a follow-up during a recognized user turn. Enter guides the current turn. Verify a clear editor, the full ordered native queue and the root again. The native preview can wrap image paths or abbreviate long input. A transmitted preview is weaker evidence than the exact user event. A queued message can start while the next Tab is being verified. Consume completed entries in order and compare the remaining list only on the confirmed successor. Reject foreign, reordered or ambiguous entries. See [turn fixtures](../tests/turn.php).
- A local task can precede a remote queue. Skip its answer. A competing local input on a remote root can change the audience. Suppress the ambiguous final reply. An explicit guide updates the reply target of that turn. A later guide cannot overtake earlier ordinary messages. A stopped link cannot reconstruct unconfirmed effects from a screenshot.
- Each queued input owns its private image paths through the correlated reply. Verify bytes on the host. A model fixture proves transport and cleanup only. File visibility to a particular model sandbox and actual interpretation need separate checks. Test wrapped paths and long inputs again when the layout changes.
- Terminal reading mode, synchronized input, an approval prompt, an unrecognized editor, a foreign queue, a draft or insufficient space can defer a message. The activity estimate is independent of permission to write. A screen can still change after a check. Never answer a local permission on behalf of a phone.

### Delivery interfaces

The [MCP transport specification](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports) describes message exchange. A connected tool server alone gives no evidence that a specific interactive client can launch a model turn on receipt. SoHub can publish explicitly through MCP. The tested path into an existing terminal uses the [host link](link.md).

The [Codex App Server](https://developers.openai.com/codex/app-server/) offers turn/start and turn/steer. The installed generated TurnSteerParams schema requires threadId, expectedTurnId and input, including a localImage option. Check with the [local schema procedure](../scripts/dev/codex.md). These observations establish a candidate for a managed session. Attaching to an unrelated terminal remains unverified. [Claude Code channels](https://code.claude.com/docs/en/channels) describe opt-in event delivery with client configuration and authentication. The local help check alone was inconclusive. Neither candidate is enabled by this increment.

### Reproduction and diagnostics

Run the [local exercises](link.md#full-local-exercise) after each client, tmux, language or layout change. Repeat the Codex terminal run with SOHUB_CODEX_BASH_CHILD=1 and the permission runs with SOHUB_TEST_DIALOG=1. Compare held local and remote turns, a burst, a wrapped image, an unrelated pane and a local intervention. Keep independently stoppable test processes separate. A signal exit is inconclusive.

A browser can prepare a JPEG while the user types. A 1600 × 1250 synthetic image decreased from 5,866,131 to 1,740,464 bytes in [the transfer test](../tests/access/outbox.cjs). This is one codec measurement. Re-encoding is lossy and may remove metadata. Measure real phone quality separately. Server creation follows the upload. The [aggregate receipt tool](../scripts/dev/README.md) separates server wait, handoff and response intervals. Missing samples cannot establish a cause. A single last-known activity observation cannot reconstruct an earlier pause.

### Shared request budget

On 24 December a combined sign-in, sharing, guided turn and multi-image burst reached the issuing web context's shared budget (180 requests in 60 seconds). The server refused an image GET and then the deferred delivery acknowledgement with HTTP 429. The old link treated the refusal as fatal. Preserve the existing budget. Honor a bounded Retry-After on explicit pre-admission refusal. Recheck context before another dispatch. Keep the same acknowledgement reference and contents when retrying that rejected evidence. A lost acknowledgement is a different case and cannot authorize another terminal submission. See [the transport test](../tests/machine.php) and [the mobile queue test](../tests/access/outbox.cjs).

### Mobile interruption and concurrent hosts · 24 December 2026

The local exercise used Chromium 161.0.8219.4 with Playwright 1.66.1, PHP 8.5.14, PostgreSQL 18.7 and the terminal clients listed above. The browser supports IndexedDB, Web Crypto and Web Locks in the tested secure context. Closing a tab frees its writer lock. Background execution and storage lifetime on a physical Android phone remain device-specific. A pending transfer survives only after the local transaction commits. See the [browser exercise](../tests/access/recovery.cjs) and [interruption contract](protocol/continuity.md#interrupted-sends).

The [shared-window exercise](../tests/access/activity.php) compresses a minute into a single database admission window. Two active bindings perform real discovery reads. The fixture charges their heartbeat and synchronization traffic and the browser fallback schedule against that window. This used 144 of 180 admissions before six further sends. It measures admissions only. Extra transitions, multipart transfers and other tabs consume additional capacity. A saturated window can still delay a reply and expire a displayed activity estimate. See [connector pacing](link.md#shared-window-pacing).

On 24 December the Codex terminal fixture reproduced a deferred long input in an 80 by 24 pane. After expansion to 120 by 38 the same delivery became eligible during the held turn. The host checks editor safety and ordered queue contents again. A new local contribution invalidates the previous answer audience without invalidating the independent queue. Never send that private answer to the phone. For temporary service interruptions the connector now allows about 90 seconds of cumulative backoff on discovery and identical unconfirmed replies. A transport failure during a terminal dispatch is still ambiguous.

### Renewed terminal history · 24 December 2026

The [renewal fixture](../tests/bridge.cjs) interrupted and re-registered the same pinned transcript for the two terminal clients above. Their process and pane checks still apply before registration. A browser can read the prior exchange after another sign-in and obtain a fresh reply at the new address. The observed fixture runs used seven distinct native inputs for Codex and three for Claude. These counts describe the scenarios, not throughput. A native thread identifier can persist across changes of SoHub address. A terminal title or identical project label does not establish that fact.

A mobile tab may miss the POST response or receive a delayed announcement from an older tab. The [mobile regression](../tests/access/thread.cjs) exercises both with scoped receipt reads, a real navigation reload and a server view check. Check the browser alongside the host registration timing. A valid SoHub login gives no evidence that a separate hosting gateway session is still active.

### Recent history and continuity · 24 December 2026

Codex CLI 0.179.0 and Claude Code 2.1.347 under tmux 3.6 both passed the [five-message exercise](../tests/bridge.cjs) on local model fixtures. A previous manual policy of one stays at one. History comes from verified visible events. A local model result does not establish external provider behavior. The process carrying the terminal adapter can outlive an application container and keep its loaded PHP classes. Check that process separately after updating a capture feature.

The [profile check](../scripts/dev/profile.py) recognizes a resumed root owned by the exact foreground Bash child, including direct ownership without an explicit daemon flag. A matching command line or project name alone is insufficient. Verify the open native transcript, executable and terminal identity. Refuse duplicate profiles even when a file has two names. Anonymous browser routes and a registered host prove different things. A second project still needs independent approval by its intended device.

## Concurrent terminals and phone wake-up · 24 December 2026

Codex can accept a burst faster than the server's one-second observation precision. Avoid rereading a completed-turn tail for an active turn. Recheck the terminal for each input independently. See [activity and delivery](link.md#activity-and-delivery-during-a-burst) and [terminal exercises](../tests/terminal.py). A queued input is distinct from a correlated response. A Claude foreground check still requires its own client evidence. These timing changes take effect when the host adapter next starts.

In Chromium, continuously restarting a debounce timer postponed all reads while change events arrived at shorter intervals. The [live exercise](../tests/access/messages.cjs) now sends eight fragmented events 65 ms apart and requires the first wake before the stream quiets. A phone can resume sooner than the next heartbeat. Use a new authorized response to confirm a still-recent observation. Never restore availability from the suspended tab alone. The tests simulate connectivity and mobile dimensions. Actual Android process eviction and notification wake-up require separate evidence.

## Queue timing and wake-up · 24 December 2026

A Codex follow-up may be visible in the native queue for the entire duration of a private task. Transmission to that queue proves neither a user event in the active turn nor a final response. The [terminal test](../tests/terminal.py) restores observation after the first queued input, drains ten in order, and excludes the private answer. An isolated question mark or exclamation mark can be represented as quoted text. A command with arguments remains ineligible.

A visibility event can race a response started while hidden. Tag both directory and history requests when they start. A late response can populate content but cannot establish activity, even with a recent server timestamp. The [wake-up fixture](../tests/access/reconnect.cjs) covers both reads and keyboard focus.

### Long-running Codex tasks and channel identification · 24 December

Codex CLI 0.179.0 can leave consecutive follow-ups waiting through an entire local task. A fixture holds that task until the web client observes three queue receipts, then checks the linked replies in order. The terminal exercise submits ten. The first cold observation searches backwards in 4 MiB blocks, at most 256 MiB, then verifies events forward. A running observer keeps a cursor. Incomplete lines, missing roots, foreign turns and interrupted work cannot authorize input. A maintenance restart still requires an exact supported receipt. Never infer the contents of a truncated queue.

On the development host the first eligible delivery identifies the mobile channel to Codex and Claude Code 2.1.347. See the [startup and routing guide](agent.md). A real client with a fixture model checks the envelope, ordinary final replies and MCP delivery. A separate routing exercise checks understanding. Neither proves another live agent read the instructions. Existing queued lines stay unchanged.

### Mobile decisions during work · 24 December

The tested Codex adapter separates ordinary follow-ups from explicit guidance. The action menu exposes the next-message choice when the session declares steering capability. Only explicit guidance displays a reminder above the composer. The adapter checks the terminal at delivery. An earlier queued input keeps its position even when the next input requests guidance. Never promote an existing queued message on a change of state. A client with no steering capability has no shortcut. A draft, a local question and a permission request have different explanations. The phone cannot answer a terminal permission prompt.

The browser [fixture](../tests/access/session-sheet.cjs) covers a stale observation, a client with no capability, guidance, cancellation and a permission prompt. The [bridge](../tests/bridge.cjs) checks the selected mode and correlation using isolated clients.

### Local provider exercise · 24 December

An isolated client using OAuthLib 3.3.1 with PKCE S256 and a registered HTTPS callback exercised refusal and two explicit organization choices in Chromium. Two ephemeral Codex CLI 0.179.0 app-server clients used the resulting bearer tokens against the HTTPS MCP endpoint. Each discovered only device listing and saw only its own computer. Withdrawing one grant stopped that client with HTTP 401. The other remained usable. Use a separate test CA and server leaf with the loopback names. Keep the temporary trust configuration local to the test process. This exercise supplied tokens to Codex separately. Native OAuth sign-in, ChatGPT and claude.ai still require independent evidence.

On the same client, a normal follow-up with an image entered the visible Codex queue during a running turn. A later guidance request could not pass it. Following messages including a quoted four-image submission remained at the hub in order. Separate upload completion, hub acceptance, native queue entry and turn start in reports. Changing order would invalidate the conversation contract.

## 24 December 2026 · Supervised turns

Observed with Codex CLI 0.179.0, Claude Code 2.1.347 and tmux 3.6. A Codex paste ending exactly at the right edge can place the cursor at the first editable column of an empty following row. Line breaks alone are insufficient evidence. Verify the complete literal, current width, row start and prompt state. The [terminal test](../tests/terminal.py) checks altered text and geometry too. This rule belongs to Codex only.

Both local client exercises use the installed CLI, a controlled model endpoint and [an interrupted driver](../tests/reconnect.py). A queued input in Codex is distinct from a native turn start. A model response alone cannot establish the audience. Keep the original cursor and correlate input and answer after reconnect. Do not generalize the Codex queue to Claude. The fixture establishes no hosted provider, sleep or Android behavior. An explicit MCP update can state the intended task. Activity alone cannot.

## 24 December 2026 · Interrupted editor input

Observed with Codex CLI 0.179.0, Claude Code 2.1.347 and tmux 3.6 in isolated terminals. The same marked text can occupy different visual rows. Claude wraps at a word boundary, uses a nonbreaking prompt space and can leave the entire preceding line after Control-U. A terminal capture alone cannot establish ownership. Both adapters need a fresh pre-submit checkpoint. [The terminal scenario](../tests/terminal.py) checks modified text, a last-moment edit and exact withdrawal followed by normal conversation. Recheck on client upgrades before relying on a changed prompt or key binding.

A visible Codex native queue item can wait for the running turn to end. A successful MCP post proves hub acceptance only. A lost start response can retry with the exact key, body and expiry after rechecking the caller. A changed caller must stop. Claude tests here use a real CLI and local model fixtures. Remote model behavior is a separate observation.

### Claude Code 2.1.347 · isolated directory trust

In the December 24 terminal exercise, the client sometimes named the shared temporary parent as a worktree root and requested trust for every listed worktree. The ordinary folder prompt cannot stand in for that decision. The [terminal fixture](../tests/terminal.py) creates a fresh Git repository without templates inside its disposable workspace, separate from the isolated home. It handles only the expected single-folder prompt for that exact directory. Leave an unexpected trust request unanswered. Test this boundary again after upgrading the CLI.

### 25 December 2026 · terminal and notification checks

The managed Codex and Claude Code clients expose a verified tmux pane without granting a phone terminal access. A local Python renderer (Pillow 12.1.1 on the development host) can transfer the pane grid as an image. Treat captures as sensitive, even while the agent is idle. The process must still match after rendering. The client can work during capture. The launcher can recover an unconfirmed MCP update once with the same request, deadline and payload if the local pairing still matches. Never infer that a prompt was accepted from an image or a lost response.

The browser can lose a notification status response during a network change. Re-read status once on a transient failure and again on foreground or connectivity recovery. Only a user gesture can request notification permission or subscribe. Local service-worker tests simulate the external delivery provider. They cannot establish physical Android delivery.

The v1.1 development exercise reproduced two explicit HTTP 429 responses during the phone journey, on publication and image request. The browser and derived links share a request budget. Slowing only idle polls earlier used 140 of 180 admissions in the same compressed two-host exercise. It previously used 144. This measures a synthetic minute, without guaranteeing spare capacity. Keep active deliveries draining, wait outside the driver for an explicit server delay and do not infer a lost receipt from a timeout.

### 25 December 2026 · Project handover

With tmux 3.6, `display-message -p -t '=adp-sohub-claude'` returned an empty pane lookup on the dedicated socket. The explicit session separator in `'=adp-sohub-claude:'` returned the pinned pane. Verify actual pane metadata, executable and thread before attaching. A process visible at the Claude Code 2.1.347 trust dialog is not a completed first turn. A read-only subscription assignment can succeed while the interactive client is waiting. The native Codex 0.179.0 resume invocation can include options between the resume verb and the final thread argument. Recheck the [supervisor procedure](../scripts/dev/README.md#supervisor-handover) and the [disposable client tests](../tests/handover.py) after upgrades.

### 25 December 2026 · Interactive lead profile

Claude Code 2.1.347 launched via its resolved numeric path presented a numeric foreground name. The local terminal adapter correctly refused to claim it. The CLI symlink moved to 2.1.358 during first use. Launching the named Claude command retained the expected foreground name. Verify the installed version, actual process, model and reasoning setting separately. The dedicated lead uses the operator's selected interactive settings. Review worker defaults do not select a supervisor. A UI setting change does not replace a running executable.

For a moved symlink, check the original versioned installation, session record owner, process ID and start time, project, thread and arguments. Check the first completed response in the pinned transcript before creating the development profile. Never repurpose an existing grant. See [launcher](../scripts/dev/README.md#supervisor-handover) and [fixture](../tests/claude-profile.py).

### 26 December 2026 · Native publication

Codex CLI 0.179.0 accepted per-launch MCP settings through `-c`. Keep the resume thread last for process identification. Claude Code 2.1.358 advertises `--mcp-config`. Its argument is followed by `--resume` so it cannot consume a trailing thread. The local server reads no bearer credential. A separately launched daemon without the enrolled client as its nearest native ancestor cannot borrow a pairing. This is a startup configuration, so attaching to an existing terminal cannot add tools. Discovery in a client and a successful live tool call are separate observations.

The real-client exercises use a local simulated model. They verify the terminal and the relay, including an empty private peer list without a grant. They do not prove that a provider selected an MCP tool or that the phone displayed its result.

## Android keyboard image intake · v1.2.0-r33

[Chromium's Android input adapter](https://github.com/chromium/chromium/blob/main/content/browser/android/ime_adapter_android.cc#L511-L529) distinguishes rich editing hosts when announcing image support to a keyboard. [The adapter](../web/keyboard.js) uses one such host on Android. The draft stays plain text. An image enters the same preparation, preview and ordered queue as a picked file. Other browsers keep the textarea. A keyboard may still offer no image. Keep the picker available.

The [Android transfer scenario](../tests/access/android-transfer.cjs) exercises clipboard data, inline insertion, composition, selected text and a dictated insertion with a simulated microphone. Synthetic Chrome events cannot prove what a particular keyboard offers. On a recent Android and the operator device record OS, browser and keyboard versions separately. Copy a screenshot, select a word inside a multiline draft and tap the keyboard thumbnail. Check one preview, unchanged selection and text, then dictate, send and confirm one matching image. Repeat without image capability. No picture should be sent or embedded in the text. Check caret placement after a line break and keyboard undo separately, since application-inserted breaks may lack a native undo entry.
