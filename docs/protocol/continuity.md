# Session continuity

An opted-in host declares observation support during registration. The registering browser controls sharing for that contact. Start with explicit publication until enabled. A host without observation support keeps the existing behavior. Explicit publication preserves linked replies and never reads the local log for sharing. On demand checks the latest eligible visible message on opening or refresh. Continuous additionally follows newly appended visible messages. All modes preserve the ordinary phone-to-session exchange.

Use separate versioned reads for browser settings and host policy. A revision-checked configuration write requests a fresh check. The host publishes only against its exact contact, instance and policy revision. Derive the recipient from the original registration. Each observation carries a stable event identifier, visible category and text. Accept identical retries once. Never route an observed local input to the terminal. Skip already relayed turns, internal reasoning, commands, tool records, synthetic instructions and secrets outside the supported message fields. Local text may itself be sensitive. Enable sharing only for a trusted conversation.

A check timestamp describes the source independently of browser refresh. Reconnect and explicit refresh may recover only the latest message. Mark gaps instead of promising full history. A snapshot never triggers background push. The normal inbox receipt remains a separate browser operation. Automatic refresh works without the deferred live transport.

## Operations

| Caller | Operation | Effect |
| --- | --- | --- |
| Host | `sessions.register.v1` with optional `sharing: true` | Declare `sync.session.v1` on a fresh instance. Default sharing policy is explicit. |
| Browser | `sessions.preferences.v1` | Read mode, detail, revision, last source check and incomplete flag for the selected contact. |
| Browser | `sessions.configure.v1` | Set mode and detail at an expected revision. Reapplying the selection requests another source check. |
| Host | `sessions.observe.v1` | Read the authorized policy for the selected contact and instance. |
| Host | `sessions.publish.v1` | Submit a snapshot of at most one event or up to four continuous events. An empty batch can confirm a check. |

The browser and host operations have distinct grants. Published items use the existing text inbox and expose the optional `observed_as` field on authorized history and lookup. Local input remains an observation by the session, displayed on the local side. Never impersonate the account to create a phone submission. A source change signal cannot activate a disabled publisher.

### Explicit initiation

An adapter may request `outbound: true` together with sharing support at registration. A successful response includes the sole `recipient_id` and the contact advertises `send.device.v1`. Its session may then invoke `messages.send.v1` through MCP with that contact as target even without a parent. The server verifies the live binding, registering owner and device grants. Existing registrations remain reply-only. Explicit posts are ordinary messages and never enable transcript observation.

## Retained replies after a phone reconnects

The alert and delivery deadlines still bound notification and execution. While retained session text remains authorized, the inbox can return the original envelope to its intended browser after this window. A receipt must refer to the current revision. Queue cleanup, stale revisions, duplicate receipts and a revoked session do not create another alert or terminal submission. An incoming history item can include `recovered: true` when the browser acknowledged the reply after its deadline. This marks receipt by a client. It makes no claim that a person has read the message.

## Session history across interruptions

A human browser can opt into retained conversations using `sessions=retained` on `contacts.list.v1` and on `messages.list.v1` scoped to one contact. Include the option on every page. The directory then orders new registrations first. The default catalogue retains its earlier behavior. Session metadata includes the UTC deadline `session_until` and, when closed, `archived_at`. An archived contact advertises no actions. Ordinary delivery, point lookup, submission and image access still use current authorization.

Only the original device and actor in the same organization can reopen an authorized history. Recheck the device, binding, grants, memberships and host. Natural expiry or an ordinary end can leave a readable history. Separate withdrawal, device removal or disabled access must close it. Never disclose a pending recipient body. After fresh authentication on that device, a natural web login timeout can preserve its own managed conversations. An independently revoked view cannot serve as a source for restoring them.

A new instance, including one with the same name, has its own point and empty draft. Neither pending input, uncertain delivery, prior message references nor attachment uploads may be redirected. A client that loses the selected instance must stop sending and return to Messages for the next authorization.

Host enrollment can include `resume_contact` with `device_id`. It must name a closed session with that device, the same authorized source, actor, organization and host name. The ordinary enrollment, operation and deadline checks still apply. The offer pins the prior instance locally. Only an authorized browser on the same device can confirm the pending proposal. Discovery returns a name, proposal identifier, deadline and renewal flag. It never returns a host credential.

## Short-lived host observations

On a newly enrolled host, enable SOHUB_SESSION_ACTIVITY=1 to publish a sample on change and every five seconds. SOHUB_SESSION_SERVER and SOHUB_SESSION_PROJECT are optional display labels. They never select a terminal or authorize access. No inference from local directory names is required. The host-only sessions.activity.v1 operation checks the active instance, contact, sample time and short deadline. One row per contact accepts identical repeats and rejects conflicting or older samples. The original owner can read activity in retained contacts and scoped history. Never use a displayed status as input authorization.

Use a 15-second validity window, unknown after a missed heartbeat and offline on ordinary closure. Readiness is an estimate based on a verified foreground process, transcript and empty editor. Terminal reading mode pauses input. Claude activity requires a recognizable prompt or live indicator. Codex requires a matching root turn. A native thinking indicator is optional. Local permissions are detected only for recognizable modal layouts. No prompt text, tool arguments, reasoning, credentials, drafts or paths belong in the observation. Activity updates never acknowledge messages.

For client upgrades run the terminal suite for both clients, then repeat with SOHUB_TEST_DIALOG=1. The latter uses a loopback model to present a genuine command question on Codex and a file creation prompt on Claude in temporary directories. It never approves them. Check the separate settings menu, typed draft and active work cases as counterexamples.
