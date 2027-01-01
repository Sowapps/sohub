# SoHub protocol 1 · proposed contract

[Per-contact reception, settings and evidence](reception.md)

[Sowapps guides, recipient choices and client retrieval](device-guides.md)

[Agent activity](activity.md) · [Questions and answers](forms.md) · [Private updates](live.md) · [Intervention alerts](alerts.md)

**Revision 3 · design review of revision 2 • 22 December 2026 • Core principles accepted**

The accepted design uses UUIDs with conflict handling by SoHub, versioned operations to identify transmission types, JSON input and output contracts, and capabilities and actions declared by contact points. The wire protocol requires no digest. Application-specific workflows stay outside the core.

The [exchange examples and acceptance cases](exchanges.md) describe the proposed bindings. The UUID variant, schema dialect, field names, defaults, automatic input mechanisms and other open decisions still require review or evidence. See the [development instructions](../../README.md) for the subset under test.

The foundation exposes device listing as the first common operation. The first messaging increment adds a conversation with an existing agent. Later examples test extensibility only. Approval of this contract does not enable any later feature.

The [access contract](access.md) describes the implemented host and session lifecycle, device withdrawal, membership controls and read-only personal credentials.

The [conversation design review](conversations.md) distinguishes the existing text contract from proposals for later structured exchanges.

## One operation, several ways in

A client chooses a permitted operation and submits its input. The Web application, JSON API and MCP translate that intent into the same call. The core resolves the actor, checks rights, validates input and either returns a result or records work. A contact point driver implements local delivery. The host initiates its link. A phone never supplies terminal coordinates.

| Boundary | In | Out |
| --- | --- | --- |
| Access adapter | Authenticated request in its native format | Operation, typed input, caller context or protocol error |
| Identity and authorization | Validated credential, organization, source, requested operation and target | Effective actor, represented person when applicable, current constraints or refusal |
| Registry | Context, compatible contract versions, optional target | Visible operations and their input, result and error contracts |
| Delivery | Validated intent, resolved recipients, expiry | Durable message, separate delivery per recipient, current revision |
| Host link | Authenticated host instance, assigned deliveries | Fenced work for that instance and correlated evidence |
| Session driver | Local binding, delivery reference, authorized text | Deferred, submitted, definitely rejected or uncertain outcome |
| Notification | Authorized recipient and change reference | Wake-up outcome only. The client fetches the latest authorized state |

A direct query such as listing devices needs no mailbox. A message does. An action uses message addressing and adds a declared operation, input contract and execution outcome. File bytes, live terminal traffic and continuous measurements keep their own transports and lifetimes. They only share relevant addressing, rights, references and audit rules.

## Identities and targets

- A person has one account per installation. Each call acts in one organization. A caller selecting an organization must be authorized for it. Changing the active organization does not move outstanding work.
- The server binds actor, represented person if any, client, session, delegation, organization, channel and source contact point when present. Input cannot assert any of these as proof. A channel can influence rendering only.
- An authenticated person, a delegated AI client, a program using a personal token and a direct service or agent are distinguishable. A program retains its own attribution even when a person owns the token. A direct agent has its own identity.
- **Implemented access boundary.** Personal tokens cover one organization and audience. The corresponding delegated OAuth flow still needs approval. Require a direct human interaction for consents, restricted administration, pairing, token issuance, invitations, sharing and erasure. Text never grants authority. Application-specific workflows and local permissions stay with their owners.
- Effective access is the intersection of current membership, operation rights, grant, target policy and local restrictions. A super-administrator has no implicit read access to an organization. Hide denied operations from discovery and check again on every call, before dispatch, at execution and before releasing the result. A new capability never enlarges an old grant.
- A device can own several contact points. Revoking a device invalidates points bound directly or through that host, including open connections. An independent MCP client has a separate revocation path. Loss of access prevents further delivery and result access. An effect already underway follows its declared interruption policy.
- Exactly one destination is specified, a contact point or a group. A person's implicit group addresses that person. A device, display name, path or provider name is never a substitute for a destination.
- A stable agent definition can have successive runs. A session contact point identifies one live incarnation. Direct messages pin that incarnation, even when the display name is reused. A transport reconnect may resume the same binding only after proof of continuity. An ended incarnation cannot be replaced implicitly. A definition used in a future group resolves separately under that group's policy.
- A group message fans out once per logical recipient. Freeze the eligible set at acceptance and recheck rights at delivery. New members do not inherit an old pending message. One person has a shared read state across devices. A future action declares whether the whole group or one member may take it. Never reinterpret an unsupported single-recipient action as broadcast.

For a named group the sender sees the authorized audience size before confirming. Bind the preview to a membership revision and reject a stale preview if the audience would change. Deduplicate overlapping points for one person. A personal group always has one logical recipient. Partial outcomes disclose only authorized counts and recipients. When no eligible recipient exists, report that explicitly.

The original phone tab can close before the reply. A proposed default for ordinary conversations is to return replies to a person through that person's authorized points in the original organization. For a service or direct agent, use the specific originating binding. Revoke a reply route when its authorization disappears. Reopening a tab must never let a different member inherit the conversation. Explicit cross-organization sharing, if enabled in its own increment, requires a scoped grant in both directions. Never follow a caller-supplied return address.

## Version and capability rules

| Axis | Selection | Compatibility |
| --- | --- | --- |
| Product release | Installed software | Does not set the protocol number |
| SoHub contract | API path major, MCP tool major, explicit major on host link | No silent major downgrade. Reject unsupported calls before effects |
| Operation and content | Stable name and positive integer major | A breaking change gets a new major. Independently evolving operations coexist |
| Registration | Current descriptor revision and bound incarnation | Refresh after change. Do not execute a stale declaration with changed meaning |
| MCP | Transport revision chosen by the MCP dialogue | Both supported dialogues map to one SoHub operation |
| Application, link and module compatibility | Advertised supported range | Support current and preceding contract generations where specified. Reject an incompatible peer with an upgrade instruction |

Publish only the intersection of what is implemented, authorized, declared for the target and usable by the client. A descriptor names the operation and major, declaration revision, accepted inputs, results, errors, required capabilities and any explicit fallback. For actions add required right, category, group policy, whether delay is safe and interruption behavior. Pin the reviewed declaration revision when a change affects the decision to act. Labels and translations do not define identity.

Within a major, additions are optional and preserve the behavior of omitted fields. A new required field, broader effect, changed default, new meaning of a state or incompatible result requires a new major. A removed major needs an explicit migration decision and compatibility evidence. An unsupported request fails before work is queued. Unknown input keys are rejected, including misspelled restrictions. Clients ignore extra descriptive result fields. Unknown outcomes remain unresolved and cannot authorize a retry.

A capability represents a behavior, such as receiving plain text or rendering a declared form. An older client can show a supplied text equivalent only if the sender's contract allows the same decision in text. Never reduce a restricted operation, approval, mandatory choice or unsupported attachment to a different effect. Unknown required capabilities fail explicitly. Refresh discovery after a stale descriptor error. No generic invocation of unregistered code is possible.

## Transmission and data types

The pair `operation` and `version` selects the transmission contract. Its descriptor supplies the behavior and the input and result schemas. A second top-level `type` would permit contradictory instructions. The route or MCP tool already identifies the operation on ingress. Carry the original operation and version in every asynchronous delivery so recipients can recover the same meaning without the original transport.

| Intent | Contract selector | Data selector |
| --- | --- | --- |
| Send a message | `messages.send` | `content.type` and `content.version` select an allowed representation |
| Ask for an answer | `questions.ask` | Text or a declared form with an answer schema bound to the question |
| Answer a question, future proposal | `questions.answer` | Original question revision and declared answer type |
| [Invoke a session action](actions.md) | `actions.execute` | One live contact, action ID, version, current selection revision and validated parameter values |

These are examples, not a closed list. The proposed dialect is [JSON Schema 2020-12](https://json-schema.org/draft/2020-12/json-schema-validation) to describe data. SoHub owns the envelope and standard contracts. A point declares its own actions under its own authority. SoHub validates declarations and binds them to the target. A caller supplies values. It cannot replace a registered schema. Resolve a form answer against the original question and revision. Validate results as well as inputs. Unknown required versions and invalid values cannot trigger effects.

[Distributed launch design](launches.md) explores one future operation for a device, one member of a group or one eligible member of the network. The [scenario checks](launch-cases.md) distinguish this from existing session actions.

## Identifier ownership

Proposed wire format for SoHub object IDs is [UUIDv7](https://www.rfc-editor.org/rfc/rfc9562.html#section-5.7). The installation, organization, person, device, contact point, agent definition, session instance, conversation, message, recipient delivery and delivery attempt have distinct IDs. SoHub allocates its object IDs and enforces uniqueness at insertion. A collision on a new generated ID requires a fresh allocation. Never overwrite an existing object or silently change a caller's request key.

A logical write has a caller-supplied request ID across retries. A delivery attempt gets its own ID. Reads need no durable request key. Transport correlation stays separate. Equal text in two distinct intents is legitimate. No mandatory digest travels with a call. A private comparison digest is an implementation option. It never replaces the request key, permission check or comparison rules below.

## Call format

Use UTF-8 JSON objects, unique member names, case-sensitive identifiers, UTC timestamps with a trailing Z and positive integer revisions. IDs are opaque, immutable and scoped to the installation. Clients must not parse identity or ordering out of IDs. Optional fields are omitted unless the operation explicitly accepts null. Reject duplicate keys, invalid types, unknown required versions, malformed times and inputs above declared bounds before effects.

The following is the canonical **logical** call. Adapters derive fields already present in their native request. Each native value has one source. Conflicting declarations are invalid.

| Field | Rule |
| --- | --- |
| `protocol` | SoHub major, initially 1 |
| `operation`, `version` | Registry name and operation major |
| `input` | Object matching that operation's contract |
| `request_id` | Caller-generated, unique for each intended mutation. Reuse unchanged on a safe retry. Required for writes |
| `expires_at` | Bound the acceptance and retry window by server policy. Required for `messages.send.v1`. Server time controls expiry |
| `expected_revision` | Required for a conditional change, such as answering an open question. Compared atomically with the target revision |

Identity and routing metadata established by the server travel alongside the call internally. A user-supplied target is a lookup key, never proof of access. The sender does not supply the sender of record. Never use a JSON-RPC ID, TCP connection, terminal name or browser tab ID for deduplication.

**Success** returns an object with `result`, plus `request_id` for a write. Stored objects carry `id` and `revision`. A message receipt includes the message ID, its current state and the [request deadline](#message-lifetime). The message state records acceptance. Observe progress on individual deliveries, including for a single recipient. Never project one recipient's success onto a whole group. A later operation may return a durable task reference. A successful call can mean the hub has stored a request while its eventual execution is still pending.

**Failure** returns `error` with a stable `code`, an explanatory `message` and a Boolean `retryable`. Include a valid write reference if available. The HTTP adapter maps the following conditions. The MCP adapter preserves transport, authentication and JSON-RPC errors separately from tool execution failures.

| HTTP | Codes | Client behavior |
| --- | --- | --- |
| 400 / 413 | invalid_input, unsupported_version, too_large | Fix input or select an advertised version |
| 401 / 403 | unauthenticated, forbidden | Reauthenticate or stop. No privilege fallback |
| 404 | not_found | Same response for an absent target and one hidden from this caller |
| 409 | request_conflict, stale_revision, already_answered, plan_set_aside, unsupported_capability | Inspect current state. Never change recipients or meaning automatically |
| 410 | expired, target_ended | Stop this intent |
| 429 / 503 | rate_limited, unavailable | Honor retry delay within expiry, only if safe |

An unavailable response without evidence of rejection, a broken connection or an unreadable outcome leaves acceptance uncertain. Recover using the original reference. An uncertain external effect is a persisted outcome with automatic replay forbidden. Avoid sensitive data in errors and audit metadata.

## Message lifetime

For `messages.send.v1` the envelope's `expires_at` bounds acceptance of a new request to at most 24 hours. An accepted ordinary message has **no delivery deadline by default**. This applies to messages and linked replies from the phone, web, sessions and personal assistants, including sends from older clients. Access, withdrawal, attachment limits, binding checks and each host submission window still apply.

The sender may supply `input.message_expires_at` as a future UTC instant in `YYYY-MM-DDTHH:MM:SSZ` form, independently of the request deadline. Omit the field to leave delivery open. A null or malformed value returns 400. An elapsed deadline on a new send returns 410. Adding, removing or changing this field on a retry conflicts with the original intent. A queue hold cannot extend it. Expiry prevents a new handoff and preserves evidence of any earlier attempt.

Send receipts, `messages.get.v1` and `messages.list.v1` retain the required finite `expires_at` for the request. They include `message_expires_at` only for an explicit sender choice. Use the delivery state to check progress. The finite `expires_at` on a host poll bounds that dispatch offer. Migration 084 preserves all previous delivery states and deadlines. An older record can therefore be expired without an explicit sender choice.

Forms, structured answers (including GO and GON), action buttons, operation reports and task notices retain their bounded policies. They reject a separate message deadline. Plain text never confers approval. See [message lifetime tests](../../tests/message-lifetime.php), [operation scenarios](../../tests/access/operations.php) and [task notices](../../tests/access/actions.php).

## Acceptance and delivery

1. Authenticate and resolve the authorized context. Scope the request key to installation, organization, effective actor, represented person, client and originating binding where applicable. A repeated key with different intent, operation, version, destination, input, condition or expiry conflicts. Compare typed values, independent of JSON member order.
2. For an identical accepted request, return its existing reference and currently authorized state without repeating the work. Check this before testing a now-stale precondition. Do not leak a previous result to a revoked caller. Enforce uniqueness under concurrent acceptance. Retain the deduplication record through the permitted retry window. After that window reject expired writes even if their payload has been purged. Each non-delivery write must specify its own bounded replay policy before release.
3. For a new request validate authorization, capacity, declaration, revision and expiry. Commit the intent, deliveries, audit reference and pending work atomically. The database is authoritative. A lost queue can be rebuilt from pending work. A real-time signal only prompts an authorized reread.
4. Serialize attempts per delivery. The host and the agent's mailbox compete for one delivery, never two copies. A mailbox listing is a read. Only the current authorized consumer may take the payload for processing. Recheck binding, policy and deadline before handoff. A superseded worker cannot obtain a fresh dispatch. If the previous worker could already have acted, reconcile instead of reassigning.
5. The local executor records an attempt before any external write and deduplicates by delivery ID across reconnects. A proven pre-write deferral may return to pending. A crash after the write may leave no receipt. Mark this outcome unknown until evidence arrives. Never claim exactly-once execution across a terminal boundary.
6. Apply observations by delivery ID, incarnation and revision. Ignore duplicates and older revisions. On a gap, fetch the authorized current state. Local observations are accepted only from the registered party for that delivery. A status update cannot manufacture a human decision.
7. For a reply, derive the recipient from the authorized original exchange. Do not accept an unrelated destination. A reply is a new message linked by `in_reply_to` and the same conversation. A question has one winner by default. Atomically record the answer and close the question. A competing different answer sees a conflict. Reconcile a verified local answer after an outage without writing it a second time.

**Lost responses and recovery.** An ordinary accepted send can be looked up by its original scoped request ID when its message ID was lost. This read remains subject to access and retention limits. A missing result after expiry or restoration proves nothing about earlier effects. A repeated dispatch request can return the existing attempt reference and status only. It must not issue a new write authorization. After a restore, block dispatch until old grants, pending attempts and the separate withdrawal record are reconciled. Treat unresolved pre-restore work as unknown.

### What can be asserted

| Evidence | Meaning |
| --- | --- |
| recorded | Stored by SoHub. May be waiting for connectivity, policy or a safe prompt |
| transmitted | Handoff to a binding is attested. A terminal submission is at most this state |
| received | The intended client acknowledged this delivery or returned a correlated reply |
| read | The recipient explicitly reported reading it, when supported |
| taken, completed | An operation was claimed or ended, only when that operation defines these facts |
| rejected, expired, failed | Definitive refusal, deadline before handoff, or verified failure. State which occurred |
| unknown | An effect may have occurred. Further automatic submission is blocked |

These are evidence levels and outcomes, not a mandatory sequence. Record only observed facts per recipient. An answer can prove receipt without a separate read event. A question has its own state (open, answered, cancelled, expired) and revision independent of delivery. A message can arrive after the question closes without reopening it. Expiry cannot erase an uncertain earlier submission. A later authoritative receipt can resolve uncertainty without a new attempt.

## Local delivery to an agent

The host opens the authenticated link via an approved access method. Its private registration maps the contact point to host instance, link generation, agent instance, client, tmux server lifetime, session and exact client pane. The remote API accepts none of the local coordinates. The host limits operations to its own declarations. A reconnect invalidates obsolete writers. A new server or a reused pane requires a fresh verified binding.

**tmux is the first local interface.** Separate bounded pane reading from writing. The client adapter must distinguish its own prompt, an unrelated command, a permission dialog, a pending draft, active work and an unknown screen. Terminal output is untrusted display data. Never derive a question, consent or successful execution from it. A message for a prompt is plain text, never an arbitrary key sequence or command. Do not submit a control sequence or client command disguised as text. Keep the message pending if safe literal entry cannot be assured.

| Local evidence | Proposed decision |
| --- | --- |
| Waiting for a declared question | Defer in the idle-only trial. A future adapter would require a separately approved exact answer path |
| Observed idle at a known prompt, empty input, no task or question | Allow checked submission on an explicitly enabled binding |
| Busy, draft, other view, permission dialog, unverified state or conflicting writer | Keep the delivery pending. Never type |
| Temporarily disconnected | Keep until expiry and reauthorize on return |
| Replaced or revoked | Invalidate old binding. Never redirect a private delivery to the replacement |
| Possibly submitted, no conclusive evidence | Show unknown. Block a second attempt through either route |

The operator accepted a residual race with local typing on 23 December 2026. Recheck a pinned foreground client, known layout, empty editor and inactivity immediately before literal paste. Recheck the exact visible draft and binding before Enter. An unrecognized layout or unsupported text defers delivery. A possible effect with missing evidence is unknown. Never erase, copy back or submit an unrelated draft. A terminal cannot guarantee atomicity with a human keyboard. This decision supersedes the earlier requirement for such a guarantee.

The host provides a non-secret message reference along with the text. The agent checks that reference through its authenticated SoHub tools. The reference identifies the exchange and grants no rights. The authoritative sender, channel, allowed reply route and delivery state come from the hub. A typed prefix, quoted ID or plausible screen transcript never authenticates the origin. A correlation lookup for an already transmitted message is read-only and cannot trigger a second submission. Native agent output becomes a phone reply only through a correlated send. An ordinary terminal transcript stays local.

The hub never acquires an interactive shell on the host. A future live terminal requires separate permissions, writer arbitration and its own transport. A service that can send a message cannot use that permission to operate a terminal.

## Review boundary

This draft fixes the proposed common language and the first exchange profiles. Identity pages, installation recovery, concrete client readiness signals, transport time budgets under load and limits for each deployment require their own checks. No schema for future features is required to accept this draft. Implement each new operation only with its input, output, authorization, error cases, bounds, compatibility fixtures and delivery evidence documented.

[Session continuity and local exchanges](continuity.md)

[Reactions on a direct message](reactions.md) describe independent annotations by the two participants.
