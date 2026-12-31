# Hosts, folders and terminals

[Current scope](README.md) · [Outstanding differences](../target/hosts.md)

## Authorized folders

The [read-only viewer](../../protocol/launches.md#reading-a-shared-text-file) uses an explicit local text share for one context, contact and inspection target. Opening a relative link from an authorized message shows bounded plain text. The [reader](../../../src/Infrastructure/LocalTextReader.php) rejects hidden, linked or oversized files. [Browser checks](../../../tests/access/shared-text.cjs) cover return to the same message and interruption. [Remaining checks](../target/conversation.md#cv-005-relative-links-and-shared-folders) cover the installed folder and handset.

The [inspection worker](../../../src/Application/InspectionWorker.php) handles declared folders through a [reader port](../../../src/Application/FolderReader.php). A person can explore names and search beyond the visible page. Hidden listings require both host and context permission. Empty, refused and interrupted results differ. Outbound inspection can run on a host without a database driver. See [folder checks](../../../tests/access/inspection-search.php) and [outbound checks](../../../tests/access/inspection-outbound.php).

## One start

The [current request](../../protocol/launches.md#starting-one-declared-agent-in-r37) selects a declared offer and revision. It carries no initial message, effort override or selectable permissions. The receipt journey below does not establish [list visibility at creation](../target/hosts.md#ho-008-conversation-at-creation) or [advanced launch choices](../target/hosts.md#ho-009-simple-launch-and-initial-context).

A [launch offer](../../protocol/launches.md) selects one named host or the first available member of an approved group. Acceptance pins the host, agent label, folder and revision. The [worker](../../../src/Application/AgentLaunchWorker.php) claims the start and rechecks authority before invoking the [launcher](../../../src/Application/AgentLauncher.php). A successful wrapper return cannot prove the agent is online or paired. Expiry, revocation and an uncertain result cannot trigger another invocation. There is no arbitrary command, network-wide selection or group broadcast in this operation.

An opted-in launcher can [identify its new session](../../protocol/launches.md#session-evidence-from-r7). Only a fresh authorized detail read can return the contact after a corresponding live observation. Check [selection and receipt](../../../tests/access/agent-start.php), [session evidence](../../../tests/access/launch-session.php), [launcher substitution](../../../tests/agent-launcher.php) and [user flow](../../../tests/access/agent-start.cjs).

The [mobile receipt](../../design/launch-r7.html#receipt) keeps only the selected run identifier in session storage scoped to this view. A wake or reopen of the folder panel reads its details again. The owner selects the conversation explicitly. Recheck the writable directory entry and read the launch address again before navigation. Never follow a replacement or start an agent as a result of a read. [Browser cases](../../../tests/access/agent-start.cjs) simulate withdrawal during selection and late navigation. [The exchange fixture](../../../tests/access/launch-session.php) checks the first correlated reply through the session tools.

## Terminal scope

A paired owner can request a scoped view, inspect saved captures and use supported controls such as draft handling, cancellation and [permission choice](interactions.md). Capabilities depend on the active binding and adapter. A screenshot is neither an interactive shell nor approval. Compare [terminal controls](../../../src/Http/TerminalControls.php), [capture tests](../../../tests/access/capture.php), [draft cases](../../../tests/access/draft.php) and [cancellation](../../../tests/access/cancel.php).
