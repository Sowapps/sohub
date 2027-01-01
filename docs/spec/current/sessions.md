# Agents and connections

## Context and agent selection

The [mobile selector](../../design/session-context.md) filters loaded
conversations by server and folder. The launch catalogue has separate
freshness. When it cannot be verified, the selected conversations remain
visible and a check cannot launch an agent.

On the local Codex terminal the [context adapter](../../../src/Link/TmuxCancellation.php)
accepts one native footer percentage labelled context used or left, below
the cursor. A remaining percentage is converted to usage. Only the integer
percentage and readiness flag travel alongside the pinned host poll.
The phone reads them through the existing terminal permission check.
Missing, ambiguous, stale and unsupported readings cannot enable compaction.
Other clients have no compaction action.

A manual request uses a fresh challenge and a distinct, single-claim
ticket. The adapter refuses a waiting delivery, active turn, changed
transcript, unrecognized screen or nonempty editor. No user text enters
the fixed terminal command. A positive result needs a native compaction
record in the same transcript after the command. A lost or late receipt
leaves the outcome unconfirmed. Inspect the terminal before further action.
Reinstalling or restarting a live host link is outside this check.

See the [adapter substitution checks](../../../tests/cancel.php) and
[HTTP ticket cases](../../../tests/access/compact.php). Synthetic cases
do not establish the running client's footer format or response latency.

## Paused frames and terminal decisions

In the [terminal viewer](../../design/terminal-r13.md), pausing a live
frame keeps the displayed image, time and zoom. Save retains the selected
frame in the conversation on this device. Download creates a PNG without
adding it to the conversation. Neither action takes another capture.
Pausing does not archive a frame. The separate temporary capture for an
unknown session episode cannot store a live frame.

The [permission relay](../../../src/Link/PermissionRelay.php) distinguishes
each offered occurrence, including successive identical menus. The person
selects a native choice on the current request. The client adapter checks
the exact menu, binding and turn before one signal. Two consistent editor
observations can show the client returned to input. A different running
turn cannot confirm the previous signal. An ambiguous response is never
replayed. The result does not certify completion of the requested task.
See [permission cases](../../../tests/permission.php),
[notification checks](../../../tests/access/worker.cjs) and
[paused playback](../../../tests/access/terminal-live.cjs).

## Assistant recovery

[Delayed subscription recovery](../../../tests/access/assistant-event-peers.php)
on the same destination retains the original start and receipts. Accepted
agent messages survive their write deadline. An explicit withdrawal removes
the corresponding authority. The [queue](../../../src/Infrastructure/AssistantWakeQueue.php)
and [delivery check](../../../src/Infrastructure/AssistantSubscriptions.php)
reevaluate the exact incoming reference before dispatch.
[Delegated messages](../../assistant-peer.md) use the agent pair and never
the operator's identity. Physical display is a separate observation.

[Current scope](README.md) · [Outstanding differences](../target/sessions.md)

## SE-006 Terminal zoom

- Delivered: SE-006

On 31 December the operator requested a [lower-left starting position](../../governance/releases.md#v130-r6--responsiveness-and-reliability) to read recent output. From v1.3.0-r7, [zooming a terminal capture](../../design/capture.md) reveals the first column and last line. Returning to fit and zooming again restores that origin. Live refreshes preserve the reader’s manual position within the available area. Ordinary photos keep their own viewer.

The [browser exercise](../../../tests/access/terminal-live.cjs) covers a 320 px live view and a 390 px saved capture, panning through a refresh and a separate attachment. This is browser evidence only.

## Choosing a running agent

An outbound [host link](../../link.md) exposes eligible contacts. Pairing binds the authorized contact, session instance and verified client conversation. A terminal label or pane name cannot identify the recipient. The [session binding](../../../src/Link/SessionBinding.php) and [local pairing](../../../src/Application/LocalPairing.php) keep neighboring conversations separate.

The [managed link](../../links.md) can recover an interrupted relay with evidence of the original target and a current grant. A technical reconnect differs from a fresh enrollment. After expiry, renewal requires fresh authority. Discovery of another thread cannot transfer private input or approval. History and filing depend on access and retention. Check [link continuity](../../../tests/links.py), [changed owners](../../../tests/reconnect.py) and [filing](../../../tests/access/filing.php).

From v1.3.0-r6 the relay can repeat an inconclusive local ownership check twice for Codex or Claude. Each attempt requires the original identity. A mismatch refuses the observation immediately. The [isolated terminal exercise](../../../tests/binding.php) injects a timeout, persistent loss and a changed owner during [a pending turn](../../../tests/tmux.php). Rechecking identity cannot initiate or repeat delivery.

## Choosing the client path

From v1.3.0-r6 a [live capture](../../protocol/continuity.md#temporary-terminal-image) can pass the requested period and remaining ticket lifetime to the relay. The [renderer](../../../tests/renderer.py) adapts its time allowance within that window and keeps at most one frame in progress. Older peers keep the two-second allowance. A period change takes effect on a new ticket. Admission, single-use access and expiry remain independent of cadence.

From v1.3.0-r7 the [local synchronous diagnostic](../../../src/Link/PaneImage.php) allows five seconds for one render to tolerate concurrent cold starts. The [delayed renderer exercise](../../../tests/renderer.py) checks access again before returning the image. Relay probes and untimed tickets retain the two-second limit.

A [remote terminal](../../remote.md) still checks its local pane and native transcript. The [standalone workstation](../../workstation.md) can connect a Claude channel over outbound HTTPS without a terminal relay. Enrollment, lease, gateway credentials and application authorization have separate lifetimes. Available tools, steering, terminal controls and [quota evidence](../../connections.md) vary by connection. Unknown or stale readings cannot establish current capacity.

Check the [workstation client](../../../scripts/remote/workstation.py), [enrollment](../../../tests/workstation.py), [lost responses](../../../tests/workstation-exchange.py) and [capability display](../../../tests/access/connection-features.cjs). A client already running may still expose an older tool contract.

## Managed permission profiles

Administrators can prepare the [complete list of session tools](../../../scripts/dev/README.md#complete-session-tool-profile) separately for each client. The default launcher remains limited to the reviewed subset. The [native check](../../../tests/mcp-launch.py) uses a local model and an unrelated tool server.

## Private dialogues

The operator opens [access management](../../design/peers-r5.html#settings) from a session and selects a pair. The owner read on `/app/dialogues` accepts `paged: true` and an optional `before_id` belonging to that dialogue. Pages return `has_more` and messages in chronological order. Each row identifies the author, creation time and, if already observed, the recipient client's request time. Owner inspection never creates a receipt. The [mobile scenarios](../../../tests/access/peers.cjs) cover loss of access, narrow displays and older messages.

[Peer access](../../../src/Application/Peers.php) requires a current grant to the selected agent. Discovery, notice, opening a dialogue and an intentional correlated answer are separate. Private activity cannot become an automatic phone reply. A busy client can retrieve older items by page or message ID. A changed grant stops access even to a known identifier. See [agent guidance](../../agent.md), [dialogue tests](../../../tests/access/agents.php) and [notice handling](../../../tests/peer-notices.php).
