<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Ports and adapters

The original E10 requirement applies to every feature. Dependencies point inward. The application defines the capability it needs, adapters implement that capability and entry points assemble them. A new provider does not get its own case in a use case or a new message format.

| Boundary | Port | Example adapters and evidence |
| --- | --- | --- |
| Operations and access | Application registry and protocol contracts | HTTP and MCP dispatch the same operations. Run `tests/run.php --http`. |
| [Form uploads](protocol/forms.md) | FormAttachment and ImageStorage | The application checks type, size, digest and answer references. FormFiles binds storage to the authorized submission. Exercise both readers in `tests/form-files-r27.py` and refusal before submission in `tests/access/form-resources.php`. |
| [Declared actions](protocol/actions.md) | ActionStore, Mailbox and optional TaskPublisher | Actions and TaskState own validation and transitions. AgentActions persists a pinned binding, receipts and notices. Substitute an optional publisher in `tests/task-publisher.php` and both channels in `tests/task-bridges.py`. A missing publisher or lost binding refuses even a read. |
| [Workstation intake](workstation.md) | WorkstationRequests and WorkstationPrints | The HTTP adapter stages public data only. Replace the PostgreSQL inbox with a test port and check refusal before storage in `tests/access/workstation-request.php`. The separate operator command owns enrollment. |
| Delivery and local eligibility | DeliveryTransport, GuardedPrompt, optional DeliveryReadiness and DeliveryEvidence | HTTPS, pinned tmux editor and optional [Claude channel](channel.md). Exercise lost evidence with `tests/channel.php`. |
| [Priority cancellation](protocol/cancel.md) | CancelRequests, CancelChannel and CancelTarget | The host consumes a single action before delivery. `tests/cancel.php` replaces the client with an independent action mapping. `tests/terminal-batch.php` verifies resumption in order. |
| Private dialogue hints | SessionPublisher, DeliveryReadiness and GuardedPrompt | [Notice tests](../tests/peer-notices.php) replace reader and editor independently. A public name or peer text never supplies terminal input. |
| Instance and publication | SessionBinding, PublisherSession and SessionPublisher | HostSession owns the lease. A local socket carries explicit replies. `tests/port-driver.php` replaces both session binding and transport without a terminal. |
| Browser | EnrollmentOffers, PushSubscriptions, PushRecovery, PushNotices, LiveSubscriptions and CaptureRequests | The web entry point injects enrollment, push, live subscription and capture services. The optional PushNotices check returns visibility flags without consuming a wake. Test stale views and revoked access in `tests/ports.php` and `tests/offers.php`. |
| [Personal devices](protocol/device-profile.md) | DeviceProfiles | DeviceReport accepts a closed declaration from an active owner. PersonalDevices resolves the source and records the existing subscription state. Replace the store and refuse a delegated writer in `tests/device-profile.php`. |
| [Folder agents](links.md#folder-agents) | FolderAgents and AgentDirectory | The application checks direct authority and the opaque selection. LocalAgents matches the source, consumes one request and verifies any existing link. Only the guard knows project entry points. Substitute the directory and refuse a revoked caller in `tests/access/folders.php`. Exercise the isolated launcher in `tests/folder-agents.py`. |
| [Live terminal](protocol/continuity.md#temporary-terminal-image) | Existing CaptureRequests and authenticated single-use PNG transfer | The browser schedules one read at a time. The manual and live viewers share the request adapter. Only the manual viewer saves a picture. See `tests/access/capture.php` and `tests/access/terminal-live.cjs` for ownership, refused reads, throttling and disposal. |
| Attachments | ImageStorage and optional HTTP ImageGateway | Filesystem and memory implementations share the same access checks. Run `tests/access.php --images`. |

The [distributed launch design](protocol/launches.md#ports-to-evaluate) separates host discovery, cross-host arbitration and the connection to a run. The current folder guard remains local.

The optional [native queue port](../src/Link/NativeQueue.php) represents separate next-turn acceptance during work. The terminal adapter checks the pinned editor before advertising or accepting this mode. A plain or channel adapter remains ineligible. [Dispatch checks](../tests/access/activity.php) reject a different mode even after a valid offer.

## Add a connector

1. Decide separately how to pin the instance, submit input, observe acceptance and publish replies. Support only capabilities for which the driver has evidence. See [activity](protocol/activity.md).
2. Supply a binding and an input adapter. Never infer identity from a title. Recheck the target before submission. A missing receipt after a possible write leaves an uncertain result. Never replay it through a second transport.
3. Compose adapters at the edge, such as [the foreground launcher](../scripts/link.php). Keep the [outgoing HTTPS connection](remote.md) independent of local input. A client making MCP calls has no implied inbound handler.
4. Prove successful substitution and refusal on lost identity or authority. Exercise the real client before claiming compatibility. A synthetic driver cannot establish vendor support.

## Recovery by design

Each reference crossing an adapter needs a read path independent of the current turn. Keep a single authoritative original and verify the binding and live access on each read. A queue cursor, an expiring dispatch window and a conversation identifier have different lifetimes. A new turn may stop automatic replies without destroying read access. An identity change must never inherit the previous recipient's rights.

Keep the original order, group head, per-item references, typed values and attachments. A reader must distinguish complete data from a hint or partial stream. A read grants no write, claim, execution or new approval. Apply the [delivery checks](governance/acceptance.md#recovering-an-original-delivery) to new paths and changes to existing paths.

## Review

Run `python3 -IB tests/architecture.py` and the core acceptance suite. The lexical checks catch direct references on the listed boundaries. Review indirect calls and assembly separately. A new boundary needs both a rule and a substitution case.

The current terminal selection and transcript adapters know two clients. Additional clients still need their own integration and evidence. Existing account and binary HTTP adapters use database access. They are outside the protected application and session core. Do not copy their persistence dependencies into a use case. [Remote approval](remote-approval.md) remains a separate design.
