# Agents and connections

[Current scope](README.md) · [Outstanding differences](../target/sessions.md)

## Choosing a running agent

An outbound [host link](../../link.md) exposes eligible contacts. Pairing binds the authorized contact, session instance and verified client conversation. A terminal label or pane name cannot identify the recipient. The [session binding](../../../src/Link/SessionBinding.php) and [local pairing](../../../src/Application/LocalPairing.php) keep neighboring conversations separate.

The [managed link](../../links.md) can recover an interrupted relay with evidence of the original target and a current grant. A technical reconnect differs from a fresh enrollment. After expiry, renewal requires fresh authority. Discovery of another thread cannot transfer private input or approval. History and filing depend on access and retention. Check [link continuity](../../../tests/links.py), [changed owners](../../../tests/reconnect.py) and [filing](../../../tests/access/filing.php).

From v1.3.0-r6 the relay can repeat an inconclusive local ownership check twice for Codex or Claude. Each attempt requires the original identity. A mismatch refuses the observation immediately. The [isolated terminal exercise](../../../tests/binding.php) injects a timeout, persistent loss and a changed owner during [a pending turn](../../../tests/tmux.php). Rechecking identity cannot initiate or repeat delivery.

## Choosing the client path

From v1.3.0-r6 a [live capture](../../protocol/continuity.md#temporary-terminal-image) can pass the requested period and remaining ticket lifetime to the relay. The [renderer](../../../tests/renderer.py) adapts its time allowance within that window and keeps at most one frame in progress. Older peers keep the two-second allowance. A period change takes effect on a new ticket. Admission, single-use access and expiry remain independent of cadence.

A [remote terminal](../../remote.md) still checks its local pane and native transcript. The [standalone workstation](../../workstation.md) can connect a Claude channel over outbound HTTPS without a terminal relay. Enrollment, lease, gateway credentials and application authorization have separate lifetimes. Available tools, steering, terminal controls and [quota evidence](../../connections.md) vary by connection. Unknown or stale readings cannot establish current capacity.

Check the [workstation client](../../../scripts/remote/workstation.py), [enrollment](../../../tests/workstation.py), [lost responses](../../../tests/workstation-exchange.py) and [capability display](../../../tests/access/connection-features.cjs). A client already running may still expose an older tool contract.

## Managed permission profiles

Administrators can prepare the [complete list of session tools](../../../scripts/dev/README.md#complete-session-tool-profile) separately for each client. The default launcher remains limited to the reviewed subset. The [native check](../../../tests/mcp-launch.py) uses a local model and an unrelated tool server.

## Private dialogues

The operator opens [access management](../../design/peers-r5.html#settings) from a session and selects a pair. The owner read on `/app/dialogues` accepts `paged: true` and an optional `before_id` belonging to that dialogue. Pages return `has_more` and messages in chronological order. Each row identifies the author, creation time and, if already observed, the recipient client's request time. Owner inspection never creates a receipt. The [mobile scenarios](../../../tests/access/peers.cjs) cover loss of access, narrow displays and older messages.

[Peer access](../../../src/Application/Peers.php) requires a current grant to the selected agent. Discovery, notice, opening a dialogue and an intentional correlated answer are separate. Private activity cannot become an automatic phone reply. A busy client can retrieve older items by page or message ID. A changed grant stops access even to a known identifier. See [agent guidance](../../agent.md), [dialogue tests](../../../tests/access/agents.php) and [notice handling](../../../tests/peer-notices.php).
