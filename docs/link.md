# Connect a running session

On an interrupted mobile acknowledgment, retain the identities of one outstanding batch in memory. An omitted item on a subsequent inbox read is a reason to refresh its authorized views. Only history establishes content and read state. If a send is active, refresh when it finishes. See [receipt recovery](../tests/access/receipt-send.cjs).

Run the link on the Linux host that owns the tmux server. Use a trusted private socket and terminal, one direct foreground executable per pane and one link per pane. The default mode requires starting the agent with exec, with no fallback shell. A separate opt-in for one foreground Codex job is described below. Do not select a shared session unless everyone involved authorizes the incoming prompts and outgoing final answers. This grants access to the agent in its current project and permission mode.

1. In the web application, enroll a host from the device that should receive replies. Keep the one-time host credential in a private file outside the repository and web root.
2. Select an existing conversation with at least one completed turn. Use the exact absolute client executable, socket and existing native JSONL file. Run `tmux display-message -p '#{socket_path} #{pane_id} #{pane_pid}'` in the intended environment. Verify the pane and process locally. For Codex use the open rollout file under its sessions directory. For Claude Code select the project log named by the session UUID. Its process record must match the PID, start time and session. Do not copy the log to SoHub.
3. Set `SOHUB_ORIGIN` and `SOHUB_MCP_ORIGIN` to the trusted HTTPS application and MCP origins. Give the agent a short display name and UTC expiry within the host lifetime. Use a persistent private ledger directory (mode 0700) outside the web root.

```sh
php scripts/link.php codex "$binary" "$socket" "$pane" "$log" "$ledger" "$name" "$until" < "$host_secret_file"
```

The foreground process registers a fresh contact, waits for messages and returns final replies through a separate session credential. Stop it with a normal termination signal on a CLI with signal support. Check retirement in the hub after a crash. Never repoint a running contact. A standalone start needs a fresh registration. Managed connectors recover the same live binding after a driver crash. Resolve unknown outcomes locally before composing another message.

## Boundaries

The adapter checks the exact process, transcript, editor and deadline. It waits during drafts, unknown screens and activity without a verified input path. See [guidance during work](#guidance-during-work). Entering tmux copy mode or enabling synchronized input pauses submission without retiring the original contact. The link rechecks the process and pane modes in tmux for both paste and Enter. Exiting these modes allows a new readiness check. A local keystroke can still race with a check. If a paste cannot be verified it leaves the editor intact. The durable ledger contains references and outcomes only. No raw terminal data, tool output or older log records are forwarded. The final model reply may itself contain sensitive information.

The visible prompt has a non-secret message reference. Multiline or tabbed text is encoded as a JSON string to avoid control keys. The checked adapter accepts isolated question and exclamation marks as quoted chat text. In automatic mode, other command-like prefixes, format controls and prompts over 1024 UTF-8 bytes including the reference use [a private MCP read](agent.md#reading-a-long-mobile-message) on paired terminal publishers. Terminals without the publisher retain the private file fallback. Original messages are requested only for the paired session. The private checkpoint keeps the pending cue and page progress so that recovery never requires submitting a second prompt.

### Reception by content

Upgrade the server before switching the terminal relay. The relay requests the effective policy on each discovery poll. A missing policy or a different contact or instance suspends new terminal input. A group uses one snapshot. An unsupported choice defers the input before any paste. A mixed group that cannot fit together can be offered again as individual messages. A later policy change allows reconsideration of a held message.

After confirming the paired contact with `sohub_route`, call `sohub_reception` with that `contact`, a `kind` and a size in `bytes` from 0 to 8388608. It returns the applicable field, inclusive limit, requested mode, capabilities and resulting mode. Simulation reads no content and creates no file. Quoting, reply context, directory access and queue room are checked at delivery.

| Kind | Terminal behavior |
| --- | --- |
| `text`, `code` | Only a complete fenced code block selects code. Missing code fields inherit text settings. Forced inline requires a safe literal within the terminal limit. File mode writes the exact UTF-8 text. Reference mode requires the paired reader. |
| `image` | Automatic mode retains the local path on delivery. Inline and reference modes use `sohub_photo` with the outer UUID and the image ID. A direct tool result carries the image, while forced file mode returns the verified private path. |
| `form_file` | An answer contains a file ID. Open it explicitly with `sohub_file`. Automatic mode returns a private file for up to ten minutes. Inline mode returns base64 data with its digest for up to 65536 bytes. Larger forced inline requests are refused. |

All terminal files use the same local [transfer directory](#terminal-transfer-directory). An explicit tool read checks the original grant and applies the last verified policy. When `sohub_message` returns a `file` fragment, open the path promptly and concatenate the fragments for that ID in page order. A late temporary fragment may expire in 30 seconds. A native reference proves availability. Only the paired bridge acknowledging every page of actual text can establish retrieval of that text. Creating a file, passing a path and retrieving a caption prove no attachment read or model understanding.

Run `php tests/terminal-reception.php` for policy selection and refusal, `python3 -IB tests/form-files-r27.py -k test_terminal` for controlled downloads and `python3 -IB tests/terminal.py codex-incoming claude-incoming` for interrupted reads and native consumers.

The local adapter keeps the outer reference on the pointer and defers delivery when staging fails. See the [direct terminal contract](remote.md#incoming-text-on-the-direct-tmux-link). Claude Code receives long terminal lines in visible fragments with one final Enter. The entire accumulated draft must still match at each step. An interruption after any fragment requires review. Unsupported layouts and hidden or abbreviated pastes cannot establish exact input. Within three seconds require an exact user event or a verified Codex queue entry for an active turn. A missing event yields uncertainty. A later correlated answer establishes receipt in the hub. An interrupted bridge can lose an in-flight reply. Check the original session before any new attempt.

### Terminal transfer directory

The relay selects the directory on the receiving machine. For a ledger named `ledger`, place a single path in `ledger.CONTACT_UUID.transfer` beside it. Use the exact paired contact ID. The profile must belong to the relay user and forbid writes by others. The setting is a private regular file (0600, no links). Relative paths start at the profile. Select an existing writable directory owned by the relay user with mode 0700. Without a setting the relay uses the host's sticky `/tmp`. A malformed setting or an unavailable destination blocks the transfer.

The relay chooses random private names and ignores the sender's filename for storage. Cleanup checks the exact directory, file identity, size and digest. A changed file or a machine crash can leave private copies. Inspect these locally. Changing the setting does not move earlier files.

To exercise the supported client locally with synthetic credentials, private temporary homes, isolated tmux servers and a loopback model, run `python3 -IB tests/terminal.py codex claude` from the repository root. This optional exercise requires the installed clients. Use just one client name to run a single exercise. It never targets your working pane.

### Verified clients and limitations

The terminal exercise used tmux 3.6, Codex 0.179.0 in direct mode (`--no-daemon --no-alt-screen`) and Claude Code 2.1.347. Direct Codex resume also passed with the default alternate screen. Claude Code was checked without the bare profile switch. The opt-in Bash foreground child has also passed. Other shell layouts and transcripts held only by a shared daemon remain unqualified. See [versions, failures and repeatable checks](clients.md). A process lock prevents concurrent local writers. After a temporary failure the CLI retries discovery or an unconfirmed reply up to 21 times (26 in the [remote launcher](remote.md)), with increasing delays from 300 ms to five seconds (15 remotely). Each retry rechecks the original session and transcript. A reply retains its exact request UUID, parent and payload. The CLI never automatically repeats a lost dispatch, terminal submission or acknowledgement. Permission failures and malformed responses stop the link.

### Full local exercise

Run `python3 -IB tests/bridge.py codex claude` as a non-root user from a development checkout with vendor installed. Use either client name alone to test one. The exercise uses the existing PHP 8.5 CLI and Apache module, Apache with the Debian module layout, PostgreSQL 18 tools, OpenSSL, tmux, Node and Playwright Chromium. Set `SOHUB_TEST_PREFIX` to an alternate installation root if Apache is outside /usr, and `PW` to the Playwright module if needed. No Docker or external model credential is required.

The test uses temporary PostgreSQL and HTTPS instances, pinned certificates, isolated client homes, a local synthetic model and separate desktop and mobile browser contexts. It checks pairing, an offline draft, explicit submission, automatic history refresh, three distinct model receipts and linked replies including a long multiline message, a connection loss and repeated text, app manifest and icons, Chromium installability and synchronized logout. Mobile emulation cannot certify home screen launch or external push delivery on a physical phone.

The browser exercise uses the Playwright Pixel 7 profile. It simulates a shorter viewport for the keyboard and opens the same scoped address as a notification click. The access browser exercise also checks scroll position with deterministic older and newer pages. A real Android check must still open the installed PWA, type a long draft with the system keyboard, receive an external notification while closed and confirm the reply in the intended conversation.

## Development host

Only on the Forge, after verifying the local SoHub services with `bash scripts/dev/forge.sh status` and `health`, supply the following environment to the link. Keep the host credential on standard input.

```sh
export SOHUB_ORIGIN=https://sohub.forge.sowapps.com
export SOHUB_MCP_ORIGIN=https://sohub-mcp.forge.sowapps.com
export SOHUB_FORGE_LOOPBACK=1
```

This opt-in uses HTTP on 127.0.0.1 port 8101 with the matching Host and forwarded scheme. The internal hop is unencrypted. Only the Forge API and MCP origins and corresponding routes are accepted. Never use this mode outside the trusted development host. All other installations use verified HTTPS. The browser always goes through Forge sign-in.

### Prepared development session

The development controller supports a Codex process started as a direct foreground job of the pane's Bash leader. This is an explicit host choice (`SOHUB_CODEX_BASH_CHILD=1`). The controller checks the project and pinned conversation before launch. The adapter verifies the shell and foreground process groups, executable, terminal and open native log. Idle delivery requires a completed turn and a resting editor, including on terminals that draw a colored band. Busy delivery requires the separate checks below. It rechecks the tmux command before both paste and Enter. The line uses a quoted JSON payload with a no-op prefix for Bash. A change during input can still leave text on the terminal. Stop and inspect any uncertainty locally. Never share a pane with untrusted writers.

Use `local/forge/link.conf` owned by the operator with mode 0600. Provide eight lines in order. The first four are the absolute executable, private socket, pane ID and existing conversation log. Follow with the account UUID, organization UUID, session label and expiry as Unix seconds within the next 24 hours. Never commit this file. The thread must also match `local/supervisor/thread`.

1. Run `python3 -IB scripts/dev/diagnose.py` on the host. A missing dedicated link is expected before starting it.
2. Run `python3 -IB scripts/dev/forge-link.py start`. Start outside copy mode with synchronized input off. If the owner pauses after startup, approval can still arrive. The driver waits for the same pane to resume before registering. A changed process, transcript or expired authorization requires a fresh check. This opens a private tmux server for the link and a temporary recipient in the development container. Neither the Docker socket nor the terminal is mounted into the app.
3. On the intended device, sign in, register or pair, and review the session name and expiry in Messages. Select Connect this session. A one-time credential goes through the local socket to the waiting process. Only this browser receives the session contact.
4. Use `python3 -IB scripts/dev/forge-link.py status` or `stop`. Confirm retirement and remove an unused server from Administration. An expired or stopped link needs a new approval.

Exercise this path with `SOHUB_TEST_OFFER=1 python3 -IB tests/bridge.py codex` and the foreground exit case with `SOHUB_CODEX_BASH_CHILD=1 python3 -IB tests/terminal.py codex`. These use isolated fixtures.

The prepared browser exercise uses a temporary regular Chromium profile in addition to the lightweight browser. It enables notifications for the test origin and simulates the external subscription, push event and user activation for a click. No external push service receives test traffic. It closes all SoHub pages while a blank tab keeps the browser session active. It checks the real worker, wake request, exact session title, generic event description, reopening address, conversation and browser receipt. It also checks that revoking the login prevents another wake.

The provider receives an empty wake signal. The browser retrieves the current session name with its authenticated wake request. The name may appear on the lock screen. Message text stays out of the notification. A visible, controlled page receives a content-free hint to check its inbox. The ordinary deferred receipt and authorized five-row read prepare the conversation. The preview alone cannot mark a message opened.

A notification requires a valid browser session. Closing the last browser window can discard session cookies. Losing the login or development gateway access can prevent a wake even with an active subscription. Run `bash scripts/dev/forge.sh receipts` for aggregate development evidence. A received reply is a browser acknowledgement. Confirm the device, notification and visible conversation separately.

## Optional conversation sharing

After upgrading the server, set `SOHUB_SESSION_SHARING=1` on a new trusted host link if the owner should be able to share local dialogue. New prepared development links enable the capability. Existing sessions and host credentials keep their original grants. A connection that predates the feature needs a new enrollment. Never retire a working session with pending deliveries just to enable this feature.

Select the conversation name to see the full contact ID. For eligible contacts the original device can choose explicit publication, on-demand refresh or continuous observation. Save the choice before expecting local dialogue. Explicit mode is the initial policy. Only share a trusted session. Conversation text can contain sensitive information. The adapter ignores internal reasoning, tools and the user's draft. Conversation mode includes both sides, final mode includes final answers and progress mode adds supported visible progress text. An ordinary correlated reply is independent of these preferences.

On a link supporting a recent window, choose 1–10 eligible messages. New choices propose five. Existing active sharing keeps one until changed. An older host can still send only its last eligible event. A refresh can return fewer than requested when the phone turn boundary, filters, transcript bounds or byte limit apply. Expanding the window preserves existing history and does not send retrospective push alerts.

Use `SOHUB_TEST_SHARING=1 python3 -IB tests/bridge.py codex claude` to exercise capture, a switch to manual refresh, a local draft and an ordinary phone message in disposable conversations. The adapter inspects at most the last 8 MiB on attachment, skips unsupported records and reports incomplete observations. It does not import a full transcript. It cannot steer a running turn.

### Explicit message from a session

On a trusted host, set `SOHUB_SESSION_SHARING=1` and `SOHUB_SESSION_OUTBOUND=1` before connecting a new link. The development launcher sets both. The approving device alone receives explicit posts. Automatic publication remains off until the device changes its sharing policy. An older process retains its existing access. A new registration requires approval and creates a new contact. The narrow maintenance operation below retains an existing registration.

The agent runs the following command on the host. Use the private owner-only ledger, the exact contact UUID visible in conversation details, a fresh request UUID and an absolute UTC deadline within 24 hours. Supply the UTF-8 message on standard input.

```sh
php scripts/publish.php "$ledger" "$contact" "$request" "$expires" < message.txt
```

The Unix socket belongs to the running adapter and is named for the contact. Any process able to access it can post to the paired device. Keep it private, use a short path, and never expose it to network clients. The session credential stays with the adapter. The returned UUID confirms server acceptance only. After an uncertain attempt retry identical bytes with the same request and deadline. Avoid posting a second copy of text already being shared continuously.

## Image delivery

Set `SOHUB_SESSION_IMAGES=1` on a new link only when the agent can open a local image by path. The hub must have a private `SOHUB_IMAGE_DIR` shared with the worker and mounted read-only by the file gateway. The development composition supplies this layout. A contact advertises `image.receive.v1` only with both ends enabled. Registration is independent of transcript sharing.

The sender posts up to four PNG, JPEG or WebP images, up to 8 MiB and 20 megapixels each, to `/app/images/{uuid}` using the active web view. Each octet-stream chunk of at most 1 MiB carries the target, full SHA-256 digest, byte size and byte offset in `X-SoHub-Target`, `X-SoHub-Digest`, `X-SoHub-Size` and `X-SoHub-Offset`. Resume at the returned offset. The initial request reserves space against a 256 MiB organization limit. Unbound uploads expire after 24 hours. The page tries JPEG quality 0.92 at the original dimensions for JPEGs of at least 1 MiB and uses the result only when at least 20% smaller. It keeps smaller JPEGs, PNG, WebP and unsupported conversions unchanged. Original image bytes can contain metadata. The ordered identifiers in the optional `content.images` array are part of the immutable send intent. Binding the images and creating the message are atomic.

The original sender may request a short ticket on that path. The assigned host uses `/api/v1/images/{uuid}` with the current `X-SoHub-Attempt`. The client repeats the authenticated GET with the ticket within two minutes. Access and the current attempt are checked again. Only the internal nginx location serves bytes. A signed URL alone grants no access. The adapter verifies the hash and passes random private paths to the terminal along with the text. Temporary copies are removed after the confirmed reply or normal link termination. A machine crash can leave private copies in its temporary directory. General file transfer remains outside this feature.

For a disposable round trip with nginx and the simulated model, set `SOHUB_TEST_NGINX` to an nginx executable and `SOHUB_TEST_SHARING=1` when running `tests/bridge.py codex` or `tests/bridge.py claude`.

## Guidance during work

With `SOHUB_SESSION_STEERING=1` the terminal advertises `turn.steer.v1`. The registering user can select guidance in the additional actions menu for one message. This adds `content.timing = "steer"` to the immutable intent. A compatible poll exposes `guide_at` without exposing text. Keep host and hub clocks synchronized.

[Send timing](protocol/continuity.md#choosing-a-separate-next-turn) uses the existing composer button. A Codex terminal in hub queue mode offers a separate next turn through the native queue. The Claude terminal offers guidance and waiting for idle. Its single working input path can join the current turn. A request to guide cannot guarantee the client will interrupt its current tool call. Always use actual delivery evidence.

The Forge terminal relay keeps ordinary follow-ups at the hub during work. Elsewhere opt in with `SOHUB_SESSION_HUB_QUEUE=1` after upgrading the server. This mode requires steering. The driver sends `hub_queue` with the exact contact UUID on discovery and leaves drafts and scroll positions untouched. The hub can offer earlier held messages first when the user requests an intervention. Only the normal dispatch can supply input. The adapter verifies timing and identity again even when the hub groups compatible messages. A group has one native reference and one reply.

Set `SOHUB_SESSION_HUB_QUEUE=0` for the previous behavior. Codex with steering enabled takes ordinary follow-ups via Tab on a verified busy editor. Each native entry keeps its own turn. Without steering the adapter waits for idle. A queued transmission does not imply the model has already read it.

On a single binding using the hub queue, a held offer triggers local readiness checks between idle polls. A free editor after a busy turn or a cleared draft can bring discovery forward. The relay discards the old offer and checks a fresh poll before requesting any body. Only a new server timestamp can disambiguate guidance offered during the first second of a turn. Server throttling still applies. The idle interval includes optional captures and private notice checks.

On Forge a verified live controller also starts one optional [observer](../scripts/delivery-wake.php) through the existing container launcher. After registration or reconnect it requests one fresh poll to cover the startup gap. It listens for committed PostgreSQL changes matching the exact organization and contact. A one-byte signal on a private pipe can bring forward discovery of a new message. It carries no identifier, message or authority to submit. Changes to outgoing messages and receipts can also wake discovery. The relay coalesces bursts and permits at most one signal-driven poll per second. Ordinary polling, active drain and server backoff remain in force. A withdrawn offer, changed eligibility or an unavailable editor is checked again on the normal delivery path.

Each active controller holds one extra container command and database connection, visible under the constant application name `sohub-delivery-wake`. While idle the observer blocks on notifications, checks its parent pipe at least once per second and probes the database every 30 seconds. Silence causes no additional HTTP polls. A lost observer is retried after 15 seconds. Missing signals, an older deployment or controller and remote links use normal discovery at the server's idle interval. Updating an older controller requires a controller handover. Reloading PHP alone keeps its existing supervisor.

Codex 0.180.0 has a [shortcut to edit the last queued input](https://github.com/openai/codex/blob/rust-v0.180.0/codex-rs/tui/src/chatwidget/interaction.rs#L351-L365). This removes the entry. No safe in-place promotion was available in this client. The relay preserves the native order through a driver upgrade. It never uses that shortcut, presses Escape, overtakes a queued input or sends its text again.

When hub queuing is enabled, `steer_message` on the poll result identifies a previously submitted input even when the page is empty. The same field on an offer identifies a held intervention. The optional [SteeringStatus](../src/Link/SteeringStatus.php) port provides observations only. Activity pairs `steer_blocked_message` with `steer_reason`. A verified Tab queue without a safe promotion reports `unsupported`. A preceding or foreign queue reports `queue`, an unavailable editor reports `editor`, and unresolved receipt or timing reports `unconfirmed`. A pending Codex guide may already be waiting for a tool boundary. The matching native input takes precedence over a stale notice.

Exercise both modes in [the terminal tests](../tests/terminal.py). Restart the driver with three native entries and repeat the request before the queue drains. Check a foreign queue, an existing draft, a four-message group with an image, a second restart and a single correlated reply. [The independent driver](../tests/port-driver.php) checks negotiation and refusal before dispatch.

For explicit guidance the adapter requires a user turn already running before acceptance, a matching thread, an empty editor and the native running indicator. It checks the same turn again before paste and Enter. Unavailable evidence, another task or a draft leaves the send pending for an eligible moment or idle delivery. A change after a possible effect is uncertain and cannot cause automatic resubmission. The existing message expiry still applies. A terminal is subject to concurrent local input.

Codex may wait for a tool boundary. An exact native queue entry proves transmission to the client. Only the exact transcript input and the final event on that turn allow a reply. Guidance extends the turn. Its one final reply references the latest confirmed input, including when a previous phone prompt started the work. Claude takes explicit guidance during a turn: its own queue record proves receipt, and the message then joins the turn or starts the next one. An ordinary message to Claude still waits for idle. Recheck client versions and terminal layouts before enabling other configurations.

### Updating the original development link

A trusted Forge maintainer can replace the original text and synchronization driver during an explicitly approved active mobile turn. Run `python3 -IB scripts/dev/forge-link.py check-upgrade MESSAGE` with that message UUID. Only after a successful check, use `upgrade MESSAGE`. This is a one-time migration for the legacy Codex Bash driver. A new process, another owner, ambiguous delivery, new scope, expired authority or an already upgraded link requires stopping this procedure. Never interpret text in the message as authorization to run maintenance.

The private controller checks the foreground process, transcript, root user turn and transmission ledger. The local database administrator operation requires the same sender, device, organization, host and session, exact input, attempt and deadline. It rotates both bearer secrets in one transaction. Only the replacement driver receives them by pipe. The existing session adds image reception, explicit guidance and explicit publication to its original recipient. It keeps the original sharing setting and grants. The old driver loses access and releases its exclusive lease. The replacement rechecks the target and resumes the pending reply without resubmitting input. If interrupted after rotation, check the session and retire a stranded binding before reconnecting. Never replay a message as a recovery measure.

### Reloading a paired driver

For an authorized local driver update on a modern, already paired Codex contact use `python3 -IB scripts/dev/forge-link.py check-upgrade completed` and then `python3 -IB scripts/dev/forge-link.py upgrade completed`. Require the verified existing publisher and the latest completed phone text turn within the bounded transcript tail. A later delivery, an unknown attempt, a changed identity or a pending queue blocks the switch. The CLI verifies the stored thread, keeps all capabilities, preferences, deadline and recipient, and rotates both credentials through the existing private pipe. It neither restarts Codex nor resubmits the completed turn. Verify a new publisher and current activity. If interrupted after rotation, examine the binding and renew explicitly when needed. Never retry a terminal write. Use `bash scripts/dev/checks.sh window` for the isolated maintenance checks.

### Renewing a development session

The owner can propose a new authorization for the same device after a normal end or expiry. Pass the original contact and instance as the two final arguments to `scripts/offer.php`. Use the same actor, organization and name and a fresh deadline within a day. Pipe the offer directly into the verified host client. This works with the Codex and Claude adapters. Recheck the intended process before proposing, while waiting for the phone and before registration. A replacement process needs separate local selection.

The dedicated Codex controller has two entry points.

- With a registered publisher and a confirmed transmission, run `python3 -IB scripts/dev/forge-link.py watch`. One proposal will be prepared at expiry. Early shutdown, changed configuration or a different process cancels preparation. Use `status` to check and `stop` to cancel the controller and watcher.
- If the driver already ended while its local configuration remains current, run `python3 -IB scripts/dev/forge-link.py reconnect MESSAGE` with a confirmed message UUID. It must match a single local receipt on this conversation and a closed server binding. Only use this after checking the stopped driver and its delivery status. It never writes the previous message.

In Messages on the original device, sign in again if required and inspect the proposal. Opening the directory or returning online discovers offers. Confirm to create a fresh session with its own deadline. The original conversation remains read-only while authorized. A new authorization never retries an earlier submission. The proposal expires within a day and needs a new explicit decision each time.

If keyboard input joins an acknowledged Codex turn, its final answer stays private. Only the legacy Codex mode submits ordinary follow-ups using Tab. Explicit guidance uses Enter on that same verified root, including after keyboard input. The reader retains the private audience across later guidance and driver replacement. A stale request, an unread record, a draft, a foreign queue, a local prompt or an earlier queued message can block intervention. Never press Escape to force delivery. Never remove and resubmit a native queue item.

Run `python3 -IB tests/terminal.py codex` with the local model. Check the phone input, keyboard contribution and image intervention share one native root. Require exactly one submission and no final reply from that mixed turn. Check the ordinary queue separately, including replacement during a burst.

### Shared-window pacing

The optional SoHub-Idle-Seconds HTTP response header on a successful deliveries.poll.v1 is an idle scheduling hint. Older peers can ignore it. The JSON contract and admission limit remain unchanged. The connector accepts only 1, 2, 4 or 6 seconds and defaults to 1. One through three bound hosts sharing a budget normally use 1, 2 and 4 seconds respectively. A lone idle host uses 2 seconds after half the window is consumed. Four or more hosts or at least 70% consumption use 6 seconds. Successful transmissions and further pages keep the fast drain path. Local reply collection and activity checks continue between polls. The sharing policy refresh interval is three times the hint, capped at twelve seconds.

An HTTP 429 with one valid Retry-After from 1 to 60 seconds is a pre-admission refusal. For an acknowledgement, wait and submit only identical evidence under the original 90-second deadline. Stop on ambiguous failure or an insufficient remaining window. Never repeat terminal input to manufacture evidence.

The development approval page checks the original enrollment receipt against the current owner and a live binding. Keep a pending connection visible when another same-name session is active. A replacement offer requires a new gesture. After a deployment interrupts an unanswered proposal, the [pipe supervisor](links.md#renewing-an-additional-profile) can present a fresh one. An approval never transfers. See the [development scripts](../scripts/dev/README.md).

## Activity and delivery during a burst

The local driver polls for due messages before publishing advisory activity. Between polls it checks for replies at most half a second apart when no other operation blocks. A successful transmission or another page restores the short 50 ms interval. A due poll can still wait for an in-flight call, a refusal from the delivery service or a terminal check.

The [activity reporter](../src/Link/ActivityReporter.php) samples at most once per wall-clock second. An unchanged state is reported every five seconds on a single idle host or seven at a slower poll cadence. A changed dialog gets a new incident identifier. Retry a failed activity update with a fresh sample after two seconds, or after the server's requested delay. Synchronization observes its own retry interval. Neither auxiliary retry sleeps the delivery loop. The admission limit still applies to every operation. No sample grants permission to type.

A suspended browser invalidates its local activity objects. On return an authenticated read can display the same observation while it is still within the 15-second freshness window. A closed link stays offline. A stream of change signals starts one refresh after 150 ms and subsequent live refreshes at most once a second. The periodic read remains available after a disconnect. Check [bursts](../tests/turn.php), [sleep and resume](../tests/access/reconnect.cjs) and [live fallback](../tests/access/messages.cjs).

An unreadable editor and an expired observation both appear as unknown. A failed heartbeat can leave an earlier sample to expire. Reconnecting or renewing the request budget cannot establish idle. Only a recent authorized idle observation can do so. The [load check](../tests/access/live-load.php) reproduces these cases with synthetic observations. It cannot identify the cause of an earlier incident without contemporaneous evidence.

### Channel introduction and maintenance

Give each agent the [channel guide](agent.md) at startup. The development connectors also attach a short, fixed cue to the first suitable mobile envelope after launch. This works for an existing project without editing its own instructions. A long message keeps its full payload and leaves the cue for another turn. No separate user input is synthesized. The sender's permissions and sharing preferences are unchanged.

Use the [development commands](../scripts/dev/README.md#agent-routing) to check routing. The proof is local to one process and contact. Keep a mobile reply inside its matching turn. Never use an independent post to reconstruct or duplicate a lost answer.

### Automatic recovery · v1.0.0-r13

A registered Codex or Claude driver gives its local supervisor a single recovery record through an inherited private pipe. It contains the existing credentials, exact contact, instance, recipient, conversation key, publisher socket identity and unchanged deadline. It is never written to the log or a file. The supervisor waits for a failed process to exit and checks the original client again before passing this record to a replacement on standard input. The replacement verifies the conversation and queries the existing sharing policy on the server before reporting registration. No enrollment operation or new phone gesture is involved.

If the child was killed, only its own matching stale socket may be removed. Retry delays start at one second and stop increasing at thirty seconds. Expiry, an explicit stop, a changed target, incomplete recovery data and rejected permissions prevent recovery. Loss of the supervisor itself also loses the in-memory record. A message accepted by a terminal just before a crash can lack a receipt or correlated reply. Do not send it again automatically. The server still enforces conversation order.

### Interrupted mobile turns

A managed Linux supervisor gives one anonymous memory file to successive drivers of the same link. The offer never receives this descriptor. Two alternating frames hold pending input literals, private image references, the exact acknowledgement or answer intent, and offsets. These data live only with the supervisor. They must never be logged. Before reading a pending answer, require the same server binding, transcript file, thread, device and recipient. Run the normal event parser from the original offset. Local intervention and mismatched turns still prevent publication. The durable ledger contains identifiers and submission outcomes only.

A lost confirmation can retry only its original intent. Native receipt can promote an uncertain attempt using its server revision. Never infer that from activity. The lifetime of the supervisor, lost access and a missing native event remain real boundaries. A local queue entry can delay explicit guidance. Reordering it risks changing the wrong turn.

### Automatic continuation of a live pairing

Both managed development controllers try to extend their existing host and session contexts when at most 16 hours and more than 75 seconds remain. Each success adds eight hours to the previous deadline, with a maximum remaining life of 24 hours. Further extensions require a fresh server decision. These are development settings. They do not extend a web login, create an account or authorize a different client. A normal continuation needs no prompt on the phone. The original owner or a fresh authorized view of the same device must still qualify. Previously documented enrollment offers apply to enrollment and separate replacement workflows.

The controller verifies the process, thread, ledger socket and local settings. A private pipe carries the two credentials to the local server command. The server checks both credentials, the issuing owner, membership, grants, recipient, contact and instance under a transaction. The original deadline identifies an idempotent retry. After success the controller atomically records the new deadline and updates the driver and its recovery record. Database failure, missing rights, logout, a stopped agent or unverified identity never establish authority. A lost response can be reconciled only while the previous deadline remains valid. An already expired grant is never revived.

A verified controller handover can keep the live anonymous turn buffer open across replacement. The fresh driver verifies the same owner tuple and log inode before it reads. Fresh offers and named files cannot import it. Losing all holders loses the checkpoint.

### Interrupted pastes

Before a paste the adapter checkpoints the intended prefix and clears that permission before any submission key. For up to 90 seconds after staging, an unreceived, solitary pending input can be withdrawn only in a verified idle editor. The original prefix, marker, literal, process, transcript, cursor, screen and width must match. Consume the recovery permission before the first destructive key. Claude can cut a single visible line per key, so recheck the predicted prefix after each cut. The terminal has no atomic compare-and-clear operation. An edit between the last check and the key remains a race.

Only an observed empty result permits the original executor to report terminal failure for that attempt. This releases the next ordered message without replay. On a divergent edit, uncertain submission, old evidence or interruption during cleanup, retain the text. Check the original editor and local delivery record in private. A human can save or discard their draft there. Never clear a matching-looking prompt by name or submit a stale paste to fix an indicator.

### Delivery observations during work

The Codex exercise in [the paired client test](../tests/bridge.cjs) holds an active local task while sending a three-image message followed by two texts. The printed pairs measure milliseconds from the browser automation starting each Send click to hub creation and recording of native queue evidence. They include click overhead. The test uses one clock, a local model and an isolated hub. Native queue acceptance does not start the next model turn. Do not extrapolate these timings to a mobile network or another client.

Run `python3 -IBu tests/terminal.py codex-latency claude-latency` for the hub queue. The test holds a local turn and models a six-second idle interval after discovery. It measures release of the local model to confirmed transmission for text and three images, then manual draft removal to transmission of explicit guidance during work. The real terminal talks to a loopback model. An in-memory hub checks one fresh poll, one dispatch and one acknowledgement. Each sample must finish in under five seconds. The test checks the correlated replies and image cleanup separately. It excludes first discovery, network delays and model response time after transmission.

Run `python3 -IBu tests/terminal.py codex-discovery claude-discovery` for first discovery. Each client receives 20 messages without signals and 20 with signals, spread over a six-second idle interval after an empty poll. The measurement runs from arrival in the in-memory fixture to the first dispatch request. At least 19 of 20 signalled samples per client must take less than two seconds. Each also needs one acknowledgement and a correlated reply. Use `codex-wake` and `claude-wake` to repeat only the signalled series. The terminal fixture excludes network delays, optional publications and the notification transport. Separately run `python3 -IB tests/discovery-latency.py` with local PHP and PostgreSQL tools to check the private pipe, observer recovery, relay restart, isolation, rollback and retirement in a disposable database. Neither test measures the phone network or container launcher.

A still authorized paired agent can answer a previously transmitted request even if the initiating web view has expired. An independent progress message requires a current viewer. A fresh authorized view of the same device may qualify again. A disabled subscription or expired web view cannot authorize a notification. See [renewal checks](../tests/access/refresh.php) and [worker checks](../tests/access/worker.cjs).

## Temporary terminal images · v1.1.0-r1

A relay probe, a manual or automatic frame and a frame without a [live timing hint](protocol/continuity.md#temporary-terminal-image) each have two seconds. Each relay pass still allows up to four milliseconds. When the renderer fails the relay stops advertising and checks again after 2, 5, 15 and then 60 seconds. A successful check restores eligibility only. The next ticket must supply a fresh frame. No failed ticket is replayed. A live viewer retries temporary failures while visible. Pause, dismissal and denial stop retries. See [renderer recovery](../tests/renderer.py).

From v1.3.0-r7 a [local synchronous diagnostic](../src/Link/PaneImage.php) allows one render of up to five seconds, including process startup. This check runs outside the relay and verifies access again before returning the frame.

For live frames the first allowance is half the requested interval, bounded between 750 ms and 8 seconds. Ten-second playback starts at five seconds. Each binding retains one estimate for its current interval. A successful render gives one quarter weight to twice its elapsed time. The target stays between half and twice the initial allowance within the same bounds. A full timeout doubles the estimate up to that ceiling. Changing the period resets the estimate. A late ticket shortens the allowance without counting that shorter timeout against renderer throughput. Reserve three seconds for the viewer's earlier cutoff and four for upload. Skip rendering when that leaves no time. Each frame reuses at most 512 glyph masks locally, without reusing a prior grid or image.

Run `python3 -IB tests/capture-cost.py` for two simultaneous synthetic terminals, ten renders per size, elapsed p50 and p95, mean child CPU time and Linux physical I/O counters. These measurements include startup and PNG encoding. Warm file caches can yield zero physical reads. The largest dense fixture can exceed the unchanged 1 MiB transport limit. The benchmark marks those PNGs and never uploads them. Run `python3 -IB tests/snapshot.py` to compare text colour, placement and coverage with direct drawing.

On the disposable test database with migration 078, run `SOHUB_CAPTURE_COST=1 php tests/access.php --window` to measure a live POST, immediate claim, two concurrent renderers, upload and consumption. The total excludes waiting between polls, tmux sampling, network travel and browser decoding. Run `SOHUB_CAPTURE_COST=1 php tests/access.php --activity` for six ordered sends through simulated acknowledgement with the renderer active. Both report prepared statement counts and elapsed execute time on the fixture connection. These numbers include client and database work and exclude transaction setup.

Set `SOHUB_SESSION_CAPTURE=1` alongside `SOHUB_SESSION_SHARING=1` only on a trusted host where the registering device may inspect the visible contents of the pinned agent pane. The two managed development launchers opt in. Standalone links default to off. This is separate from sharing messages and uploading a photo. Turning off automatic dialogue publication does not turn off capture. To withdraw support, remove the host opt-in and restart the verified link. A powered-down or unsupported host stops advertising within 20 seconds.

The optional renderer runs locally with Python 3, Pillow and regular and bold DejaVu Sans Mono. Check with `python3 -IB scripts/snapshot.py --check` under the link runtime. Missing support must leave ordinary chat usable. Only the current grid (up to 400 columns and 150 rows) is rendered. A pane can be detached or in a background window. The image can contain sensitive text, including local drafts, prompts and credentials. It excludes other panes, scrollback and the surrounding desktop. Cursor, glyphs and colors may differ. Both viewers are read-only.

Open conversation details on the registering device. **Live terminal** requests a new image every ten seconds while open. Tap Pause to freeze the picture. Hold Pause or Play, or tap the interval, to select 1, 2, 5, 10, 20, 30 or 60 seconds. The browser remembers this choice. The actual pace depends on the relay and available request budget. Zoom stays in place on refresh. Closing or hiding the viewer releases its picture.

The browser and connectors share 180 requests per 60 seconds. The viewer slows to a minimum interval of three seconds at 25% usage and six seconds at 50%. Two active connectors impose a minimum of four seconds from the start. Three or more impose six seconds. The stricter interval applies. New live pictures stop after request 126 in the shared count. Reads of issued tickets stop after request 162. Refused admissions cost no further slot. Ordinary traffic shares the remaining capacity, including messages, acknowledgements, activity reports and host uploads. Other traffic can still exhaust the budget.

### When terminal input is paused

Closing the desktop viewer, browsing terminal history and ending an agent are three different events. A detached viewer alone does not stop the agent. Inspect the live grid without moving a local reader. Each operation still requires its own live authorization and the exact original foreground process.

| Operation | Attached agent with input paused |
| --- | --- |
| Read shared chat or request a live image | Available with the corresponding grant. Images show current output, never the reader's history. |
| Preview a local draft | Only from the same verified idle editor with two identical observations. |
| Send, clear text, cancel or answer a client prompt | No keys during copy mode or synchronized input. A queued chat waits for a verified input path. |
| Return to live from session details | Requires `terminal.resume.v1`, copy mode and no active selection, search or synchronized input. Leaves the reader's position without interrupting the agent. |
| Automatic return | Only with no attached session viewer and a stationary copy position for 60 seconds, or 10 seconds while immediate delivery is pending. Recheck the editor before delivery. |

The local tmux prompt driver writes `Terminal history` transitions to standard error with a Unix timestamp. Keep that stream private. `attached` means tmux sees a session viewer or an active viewer of the linked window. `detached` means neither is present at the sample. In both cases the foreground agent may still be running. `history detached` starts or continues observation. Movement or a gap over 30 seconds restarts the wait. Selection, search, synchronization and other protected modes prevent automatic return. `unavailable` means the probe could not establish viewer state.

An automatic attempt reports `resumed`, `refused` or `unconfirmed`. A return confirms only the live screen. The next delivery check still protects any local draft. The driver reports at most 12 transitions in a rolling minute, sampling again after the limit. It records no text, position, identifier or path in these lines. Short transitions between probes can be missed. The trace cannot establish why a viewer disconnected.

Run `php tests/tmux.php` for a viewer joining during the last automatic check and `python3 -IBu tests/terminal.py claude-left` for scrolling, detachment, preserved selection, draft and recovery in an isolated fullscreen client with a loopback model.

A plain read-only connection with no input capability never acquires one by requesting a picture. An ended, revoked or replaced binding cannot supply a new image. A recorded activity label is advisory. [Terminal controls](protocol/cancel.md) describe one-use requests.

Before receiving a ticket the viewer honors one retry delay of up to 60 seconds. An issued ticket still expires in 30 seconds. Check [admission and recovery](../tests/access/capture.php) and [cancellation during the wait](../tests/access/terminal-live.cjs). Run `bash scripts/dev/checks.sh activity` for a compressed minute with two links, browser fallback and the admission cost of live frames. It measures six local API sends through simulated acknowledgements, including replay after a lost receipt. The exercise excludes network travel, rendering and model latency.

**See the terminal** takes a separate manual picture and keeps it in the conversation on this device until deleted. Use that action to download a copy. A downloaded copy is independent. The server allows only a single read and excludes temporary image rows from application backups. See the [transfer contract](protocol/continuity.md#temporary-terminal-image).

When the publisher receives a pre-admission rate limit, the local command can wait once for the server delay (up to 60 seconds) and submit the same pending bytes, ID and deadline to the same socket. It leaves the host event loop free. The agent launcher also verifies the original caller and pairing again before retrying. An expired request, changed destination, permanent refusal or repeated rate limit stops the submission.

## Return a saved screen to its own agent

The person can turn off access in session details beside Terminal. The local permission defaults to enabled for that contact on this device. Turning it off prevents subsequent transfers. A delivered image can already be in the client's tool history. Direct viewing, permanent downloads and deleting local images remain independent.

The [session tools](agent.md#reading-saved-terminal-screens) request metadata or a single PNG. A visible app checks for requests during ordinary reads. A new read validates the original viewer, contact and instance, current terminal rights, local permission and image lifetime. No earlier contact or live frame is included. Only the response in transit can pass through an unlogged server row for up to 20 seconds. Reading consumes it. Clean-up removes expired rows. Application backup excludes those rows. This narrow return path supersedes the earlier local-only description for requested screens.

## Inspect a terminal draft

The shared tmux adapter advertises `terminal.draft.v1` on a live editor link. In session details, request a preview. The editor must be idle and show one unambiguous input line with the cursor at the end. Wrapped or uncertain input needs local handling. Copying appends to the phone composer. Clearing is a separate, explicit action.

A preview is read once by the requesting viewer. It clears from the transfer buffer on read or expires after 20 seconds. The host keeps only a short-lived comparison. A clear request consumes that comparison and checks the same link, owner, text, cursor and dimensions again. It cannot submit a command. Concurrent keyboard input in the instant between the final check and the cut cannot be excluded by tmux. Avoid simultaneous editing. An uncertain outcome requires a new inspection.

Temporary draft and live image transfers use expiring server storage excluded from application backups. They can touch disk and are never added to message history. Copying text into the composer gives it the same retention as any local draft.
