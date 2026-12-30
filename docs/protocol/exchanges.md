# Exchange profiles and acceptance cases

**Draft 3 • Companion to the [proposed contract](README.md)**

Examples abbreviate UUIDs as readable aliases and use a test clock at 2030-01-01T10:00:00Z. Names, numerical defaults and mappings here are proposals. They define test inputs without activating future functionality. Each example is an independent call or observation with its role stated above it.

## Bindings

The application invokes the same registry as the API and MCP. For the proposed HTTP API use JSON over HTTPS. The path contains the protocol major. The final path component combines the operation name and operation major, for example `/api/v1/devices.list.v1`. A GET takes the declared query parameters. A POST takes the logical call minus its three path fields. Omit a request body on GET. A successful read or replay returns 200. A newly recorded asynchronous send returns 202 with a receipt. A failed operation uses the contract's HTTP error mapping.

A single MCP endpoint accepts Streamable HTTP. Map `tools/call` names explicitly to the registry. The proposed tool name `sohub_1_devices_list_v1` identifies protocol 1 and operation major 1. Its arguments are the GET parameters for a query or the POST object for a write. Tool schema and access rights are versioned independently of the MCP dialogue. Tool results include the same object in structured content with a text representation for clients that need it. An application failure sets `isError` on a tool result. Invalid JSON-RPC, unsupported methods and transport errors follow the selected MCP revision. No session identity is inferred from a JSON-RPC request ID.

- [MCP 2025-11-25 lifecycle](https://modelcontextprotocol.io/specification/2025-11-25/basic/lifecycle) and [transport](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports). Start with initialize, negotiate the revision and capabilities, then accept the initialized notification. Validate the negotiated version on subsequent HTTP requests. Use short JSON responses. Return 405 to a GET requesting an independent event stream.
- [MCP 2026-07-28 versioning](https://modelcontextprotocol.io/specification/2026-07-28/basic/versioning) and [HTTP binding](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http). Validate the per-request version and client capabilities in [metadata](https://modelcontextprotocol.io/specification/2026-07-28/basic/index). Validate optional client information when present. Never use self-reported information for access control. Check the matching version and method headers and the name header when required. Serve `server/discover` and allow a valid first method without prior discovery. Reject header conflicts and unsupported revisions using the specified transport errors. Never retry under older semantics on a malformed modern request.
- In both dialogues validate origin and audience, apply the selected revision's cancellation rules and respond to accepted notifications with empty 202 responses. A connection loss does not prove that a durable mutation was rolled back. No held request waits for the operator. Test each revision with an independent client, including a TypeScript client, before claiming interoperability.

Discovery returns authorized tools only. A tool list may change on revocation. A cached tool name never bypasses authorization. Personal program tokens are scoped to their intended interface. Delegated clients, personal programs and direct sessions use distinguishable credentials. The credential is outside the operation payload.

## Foundation • list devices

`devices.list` takes the authenticated active organization and the optional fields `query` (display-name search), `limit` (1–100, default 25) and `cursor` (opaque continuation). Sort visible devices by stable ID. A cursor is scoped to caller, organization, filter and operation version. Recheck visibility on each page. An invalid or expired cursor requires a fresh listing. A client replaces its view on a fresh listing. Omit `next_cursor` on the final page.

Logical call corresponding to `GET /api/v1/devices.list.v1?limit=1` or MCP tool `sohub_1_devices_list_v1` with the same limit as an integer.

```json
{"protocol":1,"operation":"devices.list","version":1,"input":{"limit":1}}
```

Authorized response. The owner category controls visibility. A device entry is never itself a message address.

```json
{"result":{"items":[{"id":"dev_5","revision":2,"name":"Mobile","owner_kind":"person"}],"next_cursor":"page_K2"}}
```

**Counterexample.** The same request made in another organization cannot reuse this cursor. A token restricted to the listed device cannot see a newly added device. Revoking the grant while the client is open removes the tool from its authorized list and denies a cached call.

## Messaging • first vertical path

The table combines the first text path with future examples. See the [current subset and compatibility boundaries](conversations.md). A registration is required for the pilot. Its wire operation is proposed. Questions, groups and mailbox claims are later proposals. A machine authenticates over its outward link. A client registration cannot grant itself access. Each session gets its own expiring credential. A host may register and report only for its own authorized sessions. Only a recipient can attest to receipt. Never advertise an internal host operation to a phone or ordinary MCP caller.

| Operation, all major 1 | Inputs | Success and constraints |
| --- | --- | --- |
| `contacts.list` | Same page parameters as devices | Visible contact IDs, display names, revision, capabilities and availability with observation time. No host paths or pane IDs |
| `messages.send` | Write reference, expiry, destination and content, or a reply reference and content | Stored message reference. A reply is routed by the server |
| `questions.ask` | Same addressing as a send, question text and optionally a supported form | Message and open question reference. The question uses its message ID |
| `questions.answer` | Write reference, expiry, original question ID, expected question revision and typed answer | One accepted answer or a conflict |
| `messages.list` | Page parameters, optionally a visible conversation ID and peer contact point ID | Authorized history or mailbox summaries with state. Listing pending work does not claim it |
| `messages.fetch` | Delivery ID and write reference with expiry | The target agent requests pending content with the expected delivery revision. Serialize with host dispatch. A fetch can reserve a handoff, never mark read |
| `messages.get` | Exactly one of `message_id` or the originating caller's `original_request_id` | Current authorized view of the message, question if present and delivery evidence |
| `deliveries.ack` | Delivery ID, evidence, expected delivery revision, write reference and expiry | Updated delivery revision. Validate observer, handoff and source before recording |
| `sessions.register` | Authenticated host, local opaque instance, declared supported capabilities, write reference and expiry | New instance-bound point or the same registration on identical retry. Host authorizations bound its scope |
| `deliveries.poll` | Bound host, page parameters | Pending references only. No payload or permission to write. A separate [priority cancellation](cancel.md) header can preempt dispatch. |
| `deliveries.dispatch` | Delivery ID, bound instance, expected delivery revision, write reference and expiry | One authorized attempt with the bound content. Recheck current policy, deadline and session before local submission |

Reads use GET, all mutations use POST. Use the same pagination bounds for lists. History sorts by server acceptance order with ID as tie-breaker. Polling is short, bounded and repeatable. It lists outstanding deliveries again even when a previous poll was interrupted. Each write expires no later than its parent authorization window, when one exists. A host disconnect suspends dispatch until verified reconnection. Explicit session end, credential expiry or withdrawal terminates the binding. A new run registers anew.

**Proposed initial bounds for review.** Accept one plain-text body of 1–16,384 UTF-8 bytes per message. Reject blank content, control characters other than line breaks and tabs, or values too large for the operation. Multiline text is content, never individual terminal key events. A host lacking a safe literal input path must defer. Each write in this profile requires a deadline no more than 24 hours after acceptance. The caller must retain the exact deadline on retries. Reserve a maximum of five seconds for each synchronous hub response, including admission, independent of delivery latency. A shorter caller deadline wins. These limits need load and device tests. Longer work returns a reference.

The deadline for an observation bounds the reporting request itself. A late observation may refer to a past submission but cannot extend its deadline. Active credentials and current reporting rights remain mandatory. A parent deadline applies to a new attempt to act. It does not shorten the independent lifetime of a new message replying to an already received ordinary message. An answer to a question must arrive before that question closes.

For this profile, use the tool mapping above for the three lists, message lookup, send and future ask, answer, fetch and authorized receipt reporting. Reserve registration, polling and dispatch for the host link. A pending mailbox summary exposes only authorized routing metadata. A recipient cannot fetch the body through history or message lookup before handoff. A fetch requires the expected delivery revision, matching the dispatch precondition. A successful fetch returns the assigned attempt and content to the authenticated recipient. Host evidence is limited to `deferred` (proven no input), `transmitted`, `failed` and `unknown`. Only a separate authorized recipient observation or a linked reply could establish receipt. Reading requires explicit recipient evidence. Only the current executor can confirm deferral. It releases that attempt and advances the delivery revision. Older attempt references cannot revive it.

Use exactly one of `target` and `in_reply_to` on a send. The direct text profile accepts only `contact_point` targets. A future question requires a target. Group support requires a negotiated extension. Named groups require `target.membership_revision` from the authorized preview. Personal groups identify a single person. A question receipt includes an additional `question` object with its state and revision.

### 1. Select the session

An authorized `contacts.list` response might contain this entry. Capabilities are named by behavior and major. Presence describes an observation, not a reservation. The local binding is private.

```json
{"result":{"items":[{"id":"cp_7","revision":4,"name":"Build assistant","capabilities":["text.receive.v1","text.reply.v1"],"availability":"idle","observed_at":"2030-01-01T09:59:59Z"}]}}
```

### 2. Send from the phone

Body of `POST /api/v1/messages.send.v1`. The hub resolves the signed-in person and source point under the active organization.

```json
{
  "request_id":"intent_81",
  "expires_at":"2030-01-01T10:15:00Z",
  "input":{
    "target":{"kind":"contact_point","id":"cp_7"},
    "content":{"type":"text","version":1,"text":"How far did the checks get?"}
  }
}
```

Receipt before any terminal activity.

```json
{
  "request_id":"intent_81",
  "result":{
    "id":"msg_91","revision":1,"conversation_id":"conv_6",
    "state":"recorded","expires_at":"2030-01-01T10:15:00Z",
    "deliveries":[{"id":"del_8","revision":1,"state":"recorded"}]
  }
}
```

A duplicate from the same authorized source with identical input returns the same IDs. Reusing the key with a different target fails, even if the new target has the same display name.

```json
{"request_id":"intent_81","error":{"code":"request_conflict","message":"This request already has a different intent.","retryable":false}}
```

### 3. Deliver once or defer

The host polls and resolves the assigned reference to a still-valid local registration. For a safe attempt it calls `deliveries.dispatch`. An agent accessing its mailbox through `messages.fetch` uses the same exclusive transition. Neither path may take content already handed to the other. The consumer must deduplicate identical responses by attempt and delivery before acting.

```json
{"request_id":"try_18","expires_at":"2030-01-01T10:01:00Z","expected_revision":1,"input":{"delivery_id":"del_8","instance":"run_42"}}
```

Example response to the host. The server derives the minimum authorized origin data and renders it for the receiver. The attempt deadline limits when the first submission can begin. It never authorizes replay after a timeout.

```json
{
  "request_id":"try_18",
  "result":{
    "id":"del_8","revision":2,"attempt_id":"attempt_1","instance":"run_42",
    "message_id":"msg_91","contact_point_id":"cp_7","channel":"phone",
    "operation":"messages.send","version":1,
    "submit_before":"2030-01-01T10:01:00Z",
    "content":{"type":"text","version":1,"text":"How far did the checks get?"}
  }
}
```

The host rechecks exclusive control and current permission at submission. Without a verified pre-write abort, timeout is uncertainty. An observation can still be recorded later under current observer authority, without granting a new submission. Submission evidence from the host might look like this.

```json
{"request_id":"obs_18","expires_at":"2030-01-01T10:02:00Z","expected_revision":2,"input":{"delivery_id":"del_8","attempt_id":"attempt_1","evidence":"transmitted"}}
```

While an attempt is unresolved, a second dispatch, a competing fetch or a changed instance must not return actionable content. A late observation under an earlier revision requires a state reread and reconciliation. The original origin is recorded independently. Text that claims a different sender or authority never replaces it.

### 4. Reply from the registered agent

Arguments of MCP tool `sohub_1_messages_send_v1`. Reply references are scoped to an authorized exchange, including the identity of the actual recipient. The server checks the destination again. A new reply is a new intent. The client cannot choose a second target or forge the conversation ID.

```json
{
  "request_id":"reply_12","expires_at":"2030-01-01T10:20:00Z",
  "input":{"in_reply_to":"msg_91","content":{"type":"text","version":1,"text":"The checks finished. Two failed."}}
}
```

```json
{"request_id":"reply_12","result":{"id":"msg_92","revision":1,"conversation_id":"conv_6","in_reply_to":"msg_91","state":"recorded","expires_at":"2030-01-01T10:20:00Z","deliveries":[{"id":"del_9","revision":1,"state":"recorded"}]}}
```

An authorized reply proves receipt of the original. A signal tells the phone to refresh. The app may retrieve the current result even after missing every signal. The notification itself never marks a message read.

### 5. A future client asks a question

The proposed `questions.ask` operation creates a new open question. The sender selects an authorized point or group. A single-answer question uses a separate question revision so notification and delivery updates do not invalidate an otherwise valid answer. A form, when supported, is a server-validated data schema with stable field and option IDs. It cannot provide executable code, credentials or approval controls.

```json
{"request_id":"ask_4","expires_at":"2030-01-01T10:30:00Z","input":{"target":{"kind":"group","id":"personal_3"},"content":{"type":"text","version":1,"text":"Which language should I use?"}}}
```

The receipt keeps delivery revision and question revision separate.

```json
{"request_id":"ask_4","result":{"id":"msg_93","revision":1,"conversation_id":"conv_7","state":"recorded","expires_at":"2030-01-01T10:30:00Z","question":{"state":"open","revision":1},"deliveries":[{"id":"del_10","revision":1,"state":"recorded"}]}}
```

Given question `msg_93` at question revision 1, the phone answers using the proposed `questions.answer` operation. Ordinary replies remain text messages and cannot close a question.

```json
{"request_id":"answer_6","expected_revision":1,"expires_at":"2030-01-01T10:25:00Z","input":{"in_reply_to":"msg_93","content":{"type":"text","version":1,"text":"French"}}}
```

The hub commits question closure and the unique winning answer together. Only that answer can be routed to the original requester. Any future local answer mechanism must verify the matching wait, instance and original question revision. This path is excluded from the initial idle-only trial. The hub checks the recorded winning answer, rather than expecting the question to remain open. A different answer from a second browser fails with `already_answered`. The same retry remains safe. A local answer already given during an outage blocks a second write and requires reconciliation.

## Private agent history

Each `agents.list.v1` read checks the current session and grant for the original pair. A replacement contact, withdrawn grant or expired access prevents further retrieval. The notice window and send retry deadline do not limit history. Recovery never sends or retries a message.

With `dialogue_id`, choose at most one selector. The paired and standalone [agent tools](../agent.md#exchanging-messages-with-another-agent) supply `paged: true` automatically for a dialogue read without an explicit selector.

| Selector | Result in `messages` |
|---|---|
| `message_id` | Exactly one complete entry from that dialogue |
| `paged: true` | Newest page, oldest first |
| `before_id` | Page strictly preceding the given entry in the same dialogue, oldest first |

An unknown or foreign message ID fails for either lookup. Both page forms return `has_more` for older entries beyond the first ID. Follow that ID with `before_id` until false. Each page contains up to 100 whole entries within the encoded size budget. Ordering uses the stored timestamp at full precision followed by the message ID. Newer arrivals remain available on a fresh first page.

For these three selectors each entry includes `text_bytes`, its UTF-8 byte count. The local adapter checks the dialogue, participants, message IDs and byte counts before returning the text. A successful exact lookup provides local evidence of retrieval. A notice carries no content. With `receipts: true`, the server records the first request only for incoming entries selected for the response. A sender requesting receipts sees `requested_at` on their own entries even if the response to the peer was lost. This timestamp proves neither client receipt nor model action.

Only the IDs establish identity. The adapters preserve joined emoji and replace unsafe control characters in display names without altering message bytes. The paired reader checks its foreground process, routing receipt and socket identity before the request and again before releasing the result. A changed binding discards the result even if the server already recorded a request.

Upgrade the server before the clients. Existing unpaged protocol calls without selectors retain the bounded response without `has_more` or `text_bytes`. New clients reject incomplete responses. Check `peers` and `offers` for history boundaries, renewal and refusal.

## Compatibility and failure cases

These are design checks and expected outcomes. They become executable acceptance tests when implementation is authorized.

| Change or fault | Required observation |
| --- | --- |
| New optional label arrives at an older client | Known fields render unchanged |
| New required capability, input or action effect | Reject before acceptance under the old contract. An optional text representation is allowed only when equivalent |
| A form is viewed on an unsupported terminal | Use the declared text equivalent, or explicitly refuse a mandatory structured answer |
| An MCP caller changes protocol revision | Identical effective actor, rights and domain result for equivalent input. A malformed revision never gets silently downgraded |
| User switches organization while a response is pending | A pending delivery cannot appear in the new organization or orphan an active grant into it |
| Two sessions share a name, one ends | Old private delivery cannot move to the replacement, even after pane number reuse |
| Phone retries after losing the receipt | One message and one delivery. A concurrent duplicate cannot commit a second intent |
| Mailbox fetch races host submission | One attempt wins. The losing path gets no content for execution |
| Agent has a draft, a modal prompt or concurrent human input | Defer without touching the prompt. A terminal capture alone never proves input readiness |
| An agent sends text that looks like an authorization | Ordinary untrusted text. It never changes rights or grants local permission |
| Withdrawal occurs between polling and submission | Recheck and deny before the effect. Do not treat already transmitted work as recalled |
| Storage or network fails immediately after submission | Report unknown and reconcile. Never blindly issue a second Enter |
| Two people answer a group question | One atomic winner and one conflict. Report the authorized final state |
| A queued message predates a software update | Preserve its accepted contract and target. If unsupported, stop with an explicit incompatibility and never reinterpret it |
| Restore a backup predating a revocation | Proposed recovery rule requires replay of withdrawals before reopening, invalid credentials and no automatic redispatch of uncertain work |

### Stress the model without expanding the release

| Future use | Existing invariant | Extension to define in its own release |
| --- | --- | --- |
| A long action in a folder | Same actor, permission, target, declaration revision and request reference | Typed action input and task reference, bounded output and cancellation |
| One member of a group acts | A logical request survives delivery attempts | [A single atomic claim and explicit handover policy](launches.md#one-executor-and-one-history) |
| A large attachment or query | Access and organization checked again on retrieval | Typed resource reference and paginated result. File bytes stay outside the message |
| A scheduled reminder | Explicit actor and traceable origin | A trigger with its own occurrence identity and bounded authorization |
| A third-party MCP service | Only visible, approved actions can run | A separate outbound adapter with its own credentials |
| A home sensor | Named producer, revision and bounded load | Measurements have their own storage and sampling. No automatic chat flood |
| A second hosted customer | Organization context on every hop | Tenant lifecycle and quotas. No shared identity, cursor or retry namespace between customers |

The proof of compatibility is a replay of earlier accepted exchanges against a new implementation, with the same observable meaning and access boundaries. New functionality can still require a new operation, profile or major. Nothing here promises compatibility with arbitrary future changes.

## Reply context in a conversation

The editor keeps the selected parent ID with the current draft. A reply uses `input.in_reply_to` in place of `input.target`. Canceling the selection preserves text and attachments. A rejected or ambiguous send retains the choice until the outcome is resolved. History resolves the quote using the visible parent and falls back to a neutral label when it is unavailable.

On the first authorized dispatch of a reply the optional `reply_context` object gives the parent `id`. Its optional `excerpt` comes from the original message. It requires the same organization, conversation, reversed endpoints, visible delivery and current sender permissions. Whitespace is normalized and the limit is 72 Unicode characters plus an optional ellipsis. Neither image bytes nor a browser-provided quotation can enter this field. The adapter labels quoted text and keeps it inside the same terminal input. It can omit the excerpt to fit the line budget. Legacy readers may ignore the additional field. Later retries never return the actionable body again.

### Live successor of archived history

An authorized web or phone history result for an archived contact can include the optional UUID `successor_id`. It identifies the sole continuous live endpoint visible to that viewer for the same device and thread. Omit it on ambiguity, absence or lost access. Recheck the directory, permission and history scope before selecting it. Never transfer an intent, draft or target by matching a display name. Older readers can ignore the hint.

### Terminal withdrawal evidence

A late `failed` report from the same authorized executor may settle an unresolved attempt after proven pre-submit withdrawal. It requires the exact attempt and current revision, including the revision assigned to an earlier `unknown` report. The recipient cannot read the body from this outcome. The attempt stays closed, the next ordered message becomes eligible and repeating the original receipt is idempotent. A stale report cannot roll back transmission. Deferral still requires proof of zero input before the deadline.

An elapsed submission window already appears as unknown in the delivery status view. Maintenance must leave the unresolved attempt revision intact for a late acknowledgement. The work queue excludes it. If preparation consumed the entire window before any input, the host reports terminal failure instead of an invalid late deferral.
