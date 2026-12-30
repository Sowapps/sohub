# Session continuity

## Choosing a separate next turn

For a relay using the hub queue, an ordinary text has no timing field and waits for idle. `content.timing = steer` requests guidance during work. `content.timing = native` requests a separate turn in the client's own queue. At idle this can start immediately. Preserve the choice across retries, attachments and quoted messages. Exclude forms and mixed batches. Delivery evidence distinguishes registration, transmission, queuing and processing.

A compatible adapter declares `native_queue: true` on its existing activity update. Only a fresh sample on the current binding lets an authorized sender with guidance access select `turn.native.v1`. The session preference is `native`. The account default remains `queue` or `steer`. A separate queue cannot be inferred from the client name. Losing it keeps a pending native input in order until the adapter returns, the owner explicitly forces delivery, or the input expires.

Poll with `native_queue` set to the bound contact UUID. Only that reader receives an explicit native offer. Echo its `native_queue: true` in dispatch. A changed revision or mismatched mode refuses the claim. The relay checks the actual dispatch content again before any submission. A later guidance message cannot silently convert a preceding explicit native choice. An explicit force on a pending series can change its timing. An already transmitted input never gets a second attempt.

An opted-in host declares observation support during registration. The registering browser controls sharing for that contact. Start with explicit publication until enabled. A host without observation support keeps the existing behavior. Explicit publication preserves linked replies and never reads the local log for sharing. On demand checks a bounded window of eligible visible messages on opening or refresh. Continuous additionally follows newly appended visible messages. All modes preserve the ordinary phone-to-session exchange.

Use separate versioned reads for browser settings and host policy. A revision-checked configuration write requests a fresh check. The host publishes only against its exact contact, instance and policy revision. Derive the recipient from the original registration. Each observation carries a stable event identifier, visible category and text. Accept identical retries once. Never route an observed local input to the terminal. Skip already relayed turns, internal reasoning, commands, tool records, synthetic instructions and secrets outside the supported message fields. Local text may itself be sensitive. Enable sharing only for a trusted conversation.

A check timestamp describes the source independently of browser refresh. Reconnect and explicit refresh may recover fewer eligible messages than requested. Mark gaps instead of promising full history. A snapshot never triggers background push. The normal inbox receipt remains a separate browser operation. Automatic refresh works without the deferred live transport.

## Operations

| Caller | Operation | Effect |
| --- | --- | --- |
| Host | `sessions.register.v1` with optional `sharing: true` | Declare `sync.session.v1` on a fresh instance. Default sharing policy is explicit. |
| Browser | `sessions.preferences.v1` | Read mode, detail, revision, last source check and incomplete flag for the selected contact. |
| Browser | `sessions.configure.v1` | Set mode, detail and optional `catch_up` at an expected revision. Reapplying the selection requests another source check. |
| Host | `sessions.observe.v1` | Read the authorized policy for the selected contact and instance. |
| Host | `sessions.publish.v1` | Submit a snapshot within the approved window or up to four continuous events. An empty batch can confirm a check. |

The browser and host operations have distinct grants. Published items use the existing text inbox and expose the optional `observed_as` field on authorized history and lookup. Local input remains an observation by the session, displayed on the local side. Never impersonate the account to create a phone submission. A source change signal cannot activate a disabled publisher.

### Recent-message window

The optional integer `catch_up` is scoped to the contact. Values range from 1 to 10, with a default of 5 for new selections. Existing enabled policies keep their prior limit of 1. Omitting the field preserves the current value except when an older client first enables sharing. That transition retains its original one-message limit. An older host can still publish a single event. An updated host receiving no limit from an older server uses one. Explicit sharing never reads a transcript for this purpose.

Select the newest eligible events after filtering, in transcript order, with stable IDs. Do not cross a phone exchange already relayed through the service. A refresh in continuous mode keeps following new items. A changed policy invalidates unconfirmed batches. A snapshot is one bounded request. If its encoded size would exceed the JSON budget, retain the newest fitting suffix and report the gap. A smaller limit never trims authorized stored history. A larger window may insert older observations before a previously received event. History, its cursor and its preview follow source order within the snapshot. Acceptance time and expiry remain server timestamps. An already received observation survives an authorized renewal with the same verified thread.

### Explicit initiation

An adapter may request `outbound: true` together with sharing support at registration. A successful response includes the sole `recipient_id` and the contact advertises `send.device.v1`. Its session may then invoke `messages.send.v1` through MCP with that contact as target even without a parent. The server verifies the live binding, registering owner and device grants. Existing registrations remain reply-only. Explicit posts are ordinary messages and never enable transcript observation.

## Retained replies after a phone reconnects

The alert and delivery deadlines still bound notification and execution. While retained session text remains authorized, the inbox can return the original envelope to its intended browser after this window. A receipt must refer to the current revision. Queue cleanup, stale revisions, duplicate receipts and a revoked session do not create another alert or terminal submission. An incoming history item can include `recovered: true` when the browser acknowledged the reply after its deadline. This marks receipt by a client. It makes no claim that a person has read the message.

## Session history across interruptions

A human browser can opt into retained conversations using `sessions=retained` on `contacts.list.v1` and on `messages.list.v1` scoped to one contact. Include the option on every page. The directory then orders new registrations first. The default catalogue retains its earlier behavior. Session metadata includes the UTC deadline `session_until` and, when closed, `archived_at`. An archived contact advertises no actions. Ordinary delivery, point lookup, submission and image access still use current authorization.

Only the original device and actor in the same organization can reopen an authorized history. Recheck the device, binding, grants, memberships and host. Natural expiry or an ordinary end can leave a readable history. Separate withdrawal, device removal or disabled access must close it. Never disclose a pending recipient body. After fresh authentication on that device, a natural web login timeout can preserve its own managed conversations. An independently revoked view cannot serve as a source for restoring them.

A new instance, including one with the same name, has its own point and empty draft. Neither pending input, uncertain delivery, prior message references nor attachment uploads may be redirected. A client that loses the selected instance must stop sending and return to Messages for the next authorization.

Host enrollment can include `resume_contact` with `device_id`. It must name a closed session with that device, the same authorized source, actor, organization and host name. The ordinary enrollment, operation and deadline checks still apply. The offer pins the prior instance locally. Only an authorized browser on the same device can confirm the pending proposal. Discovery returns an `offers` list of names, proposal identifiers, deadlines and renewal flags sorted by deadline and ID. The first entry also remains available as `offer` for older browsers. Each proposal has a distinct private endpoint. A claim reserves that one proposal while issuing its credential. Reject a second claim, a stale ID and an abandoned endpoint. Prior source information stays on the server. An authenticated view checks one receipt at a time and may track several requests. Only the most recent explicit renewal gesture may open a chat. It never returns a host credential.

## Conversation directory

With `sessions=retained`, the browser may get a `preview` and an `unread` count with each contact. The default catalogue, including assistant and personal-token results, contains neither. The server checks history rights and scopes both fields to the original source point and the exact peer in the current organization. Contact search still matches names and activity labels only.

- `preview` identifies the newest envelope by `id`, `created_at` (UTC acceptance time) and `direction`. Omit it for an empty exchange. The optional `text` contains up to 120 Unicode characters of plain source. Incoming text stays hidden until handoff, exactly as in history. A delivered observation of a local prompt appears on the outgoing side.
  The optional `literal: true` marks a generated plan title or decision label. Preserve its characters exactly. Render authored text as Markdown. At the directory length limit wait for a complete message before rendering a conversation preview.
- `unread` counts outstanding ordinary inbox messages for the device. Silent snapshots, progress and observed local prompts have no badge. A late session reply can count after its alert expires. A closed segment retains already received unopened messages while access lasts. Personal filing keeps this count in the [archive](../design/archives-at.md). Recheck authorization when retrieving a message. Directory refresh never claims work, marks a message as read or discloses an unopened body.
- `first_unread_id` is an optional browser-only target for the earliest received unopened message on that row. The count can include pending deliveries that have no such target yet. Selecting the row still opens the latest message. Selecting the count or its menu action requests that exact message by ID in authorized history, including earlier addresses in continuous view.

The pair index in migration 030 supports the newest entry in each direction. The partial delivery index restricts badge calculation to outstanding records and potential late recoveries. Exercise the [retained view](../../tests/access/window.php), [late receipt](../../tests/access/late.php) and [sharing](../../tests/access/sharing.php) cases on a disposable database.

## Short-lived host observations

On a newly enrolled host, enable SOHUB_SESSION_ACTIVITY=1 to publish a sample on change and every five seconds, or seven seconds for shared or busy windows. SOHUB_SESSION_SERVER and SOHUB_SESSION_PROJECT are optional display labels. They never select a terminal or authorize access. No inference from local directory names is required. The host-only sessions.activity.v1 operation checks the active instance, contact, sample time and short deadline. One row per contact accepts identical repeats and rejects conflicting or older samples. The original owner can read activity in retained contacts and scoped history. Never use a displayed status as input authorization.

Use a 15-second validity window, unknown after a missed heartbeat and offline on ordinary closure. Readiness is an estimate based on a verified foreground process, transcript and empty editor. Terminal reading mode pauses input. Claude activity requires a recognizable prompt or live indicator. Codex requires a matching root turn. A native thinking indicator is optional. Local permissions are detected only for recognizable modal layouts. No prompt text, tool arguments, reasoning, credentials, drafts or paths belong in the observation. Activity updates never acknowledge messages.

For client upgrades run the terminal suite for both clients, then repeat with SOHUB_TEST_DIALOG=1. The latter uses a loopback model to present a genuine command question on Codex and a file creation prompt on Claude in temporary directories. It never approves them. Check the separate settings menu, typed draft and active work cases as counterexamples.

## Ordered mobile sends

A tap snapshots a new request ID, expiry, contact or reply, attachments and optional guidance in the authenticated page. The next editor is independent. The page prepares large JPEGs during composition and serializes submission per contact. A transfer failure retains the file and request for ordered automatic retry within their original deadline. A missing send response triggers a read by original request ID, never a speculative second write. Both the receipt and the history supply server creation time. Outgoing web history can additionally carry the sending device's original web request ID to reconcile an interrupted response. Clear pending data on loss of access. Unsubmitted offline drafts never replay. Pending sends never cross identities.

At the host boundary, discovery and the dispatch transaction both check earlier unresolved deliveries from the same source to the same contact instance. This includes deferred entries, quoted replies and in-flight attempts. A confirmed transmission releases the next item without waiting for a model answer. Expiry ends that item's submission window. The ordering domain is one originating input stream. Independent device clocks do not establish global order.

A confirmed web history item can include transmitted_at from the host evidence and received_at from a recorded receipt. Missing events have no inferred time. Display created_at as server registration in the user's locale. A native queue preview can prove transmission. Only a correlated transcript and final event permit a reply. Explicit guidance can change the recipient of the current answer. An ordinary follow-up takes a separate turn.

Display known authorized settings for the current page and contact while reading the latest preferences. Save only after another read and a revision-checked write. A changed revision with identical values can represent a requested refresh. A different concurrent selection requires review. Clear cached policy on removal of access.

## Interrupted sends

Only a tap on Send creates a pending submission. Unsubmitted drafts and offline text stay separate. A recoverable browser uses Web Locks for a single writer per view and contact. It stores a sealed intent and the prepared bytes in IndexedDB before starting the upload. Insertion order follows the taps in each conversation. Identifiers, expiry and ordering metadata remain visible to the browser. The text, quote, mode and image bytes are encrypted with AES-GCM using independent random nonces and authenticated metadata including the part index.

The authenticated web endpoint /app/outbox-key requires the matching view, device source and current send, lookup and history rights. The server derives a separate key from the login secret using HKDF-SHA-256 with the organization, person, source and view. The non-cacheable response is imported into memory. Neither the login secret nor a decryption key belongs in IndexedDB. This protects local data at rest. A compromised running browser or same-origin script can access the open conversation.

On reopening, load fresh authorized history and check the first unresolved request by its original ID. A known receipt retires the saved copy. An absent receipt allows automatic resumption of the ordered batch after validating the original authorized conversation. Transient errors back off around 1, 2, 5, 10, 30 and then 60 seconds with 10% jitter. Server deadlines take precedence over a reconnect or manual retry. Reopening the app to the directory alone does not submit a stored queue until the original thread is reopened. Preserve each ID and deadline, including the image IDs and prepared bytes. A duplicate request racing a commit is resolved by server idempotency. An uncertain lookup permits another check. Removing a local copy cannot undo a server write. An unreadable record is a visible barrier until removed.

Clean up on confirmation, removal, denial and expiry. Closed browsers cannot run a timer, so the next authorized opening also sweeps obsolete views and expired records. Browser eviction, a lost session, incomplete local writes or a storage error can prevent recovery. A volatile item requires the page to remain open. No worker sends a message in the background. A closed or replaced contact never inherits another contact's submissions.

## Background updates and unsent drafts

The browser keeps unsent text, image bytes and a reply reference together, separate from the outbox. Only the current writer may seal a draft for its authenticated view and contact. A fresh history check precedes restoration. A new edit supersedes an unfinished save. Sending clears the draft and keeps the separate delivery identity. Previously authorized text never follows a name to a different instance. Closing the browser before storage completes, clearing storage, losing the original login or losing permission can prevent recovery. A compatible browser stores the sealed draft in IndexedDB and can read a previous text-only draft on the same login. Pending local reads also hold the editor. An unreadable record is preserved until replacement or withdrawal. A failed image read can be retried on the next edit.

The application and account cookies expire with the original login. The authentication challenge remains temporary. The deployment gateway has independent access rules. The authenticated view check returns the current application version. A foreground messaging page can reload when the version changes and no editor, dialog, transfer or unsaved content needs protection. Navigation state contains references only. Reopening requires a current directory match, and Back returns to the list.

## Continuous history across renewed contacts

Use `sessions=continuous` on both contact listing and contact-scoped history, including each cursor request. `sessions=retained` remains the separate per-contact view. The optional `thread_key` in `sessions.register.v1` is a host assertion of continuity, formatted as 64 lower-case hexadecimal digits. The pinned terminal adapter uses SHA-256 over UTF-8 `sohub.thread.v1/<client>/<native-uuid>` with both fields in lower case. The client must own the verified transcript at registration. Never return this key, a path or a native identifier to the phone. The key is stable and potentially correlatable, so treat it as private metadata. Older hosts that supply no key retain separate history.

Each request checks organization, actor, phone source, host device, live grants and the normal archival conditions. Multiple simultaneous live registrations of the same key stay separate. Otherwise show the active registration, or the latest closed one. Preview the most recent eligible message across that set, keeping the original delivery visibility rules. Count pending inbox items only for the active address. Preserve unopened, already received entries in authorized earlier segments. Retain the original peer, message, conversation, timestamps, form and delivery records. Never copy an earlier send, import a new native event, switch a queued operation or move a draft as a result of grouping. Reading a previous message cannot reopen a closed target or extend media rights.

The optional `history_scope` is a change indicator for the selected membership of a nonempty history page. Discard expanded pages when it changes. Never use it to authorize access. An earlier address supports reading only. New submissions, answers and quotes still use the current session checks. The continuity option is independent of the similarly named sharing mode.

For browser renewal, check the exact offer receipt on the original authenticated view. An approved receipt becomes linked when its own host registers. Automatic opening requires one unambiguous active contact, a recent renewal tap and a fresh authorized directory result. A dropped response or a navigation reload allows another receipt read. Only a new user gesture can approve again.

### Agent conversations in session details

The owner's grant list at `/app/dialogues` keeps the original `first` and `second` contacts. A `first_head` or `second_head` can surface the grant from a replacement conversation. A replacement needs its own grant to participate. The agent APIs and the grant checks are unchanged.

For each participant the list includes a name, an end flag and a temporary availability deadline, for example `first_name`, `first_ended` and `first_available_until`. Resolve the original name and client inside the current owner's authorized history. If access to that contact is missing, all three fields are null. Ignore cached names in this case. Keep the grant revocable.

Show **Ended** only for confirmed closure or expiry. **Available** requires a current observation of the original instance and expires after 15 seconds or at the session deadline, whichever comes first. Otherwise show **Unavailable**. An unavailable observation does not erase an authorized name or end a dialogue. Display status never authorizes a send.

## Device receipt across conversations

Use exactly one selector with `messages.inbox.v1`. The original `contact_point_id` filters one source. The explicit `scope=all` selects eligible envelopes for the current authenticated source and instance across its authorized peers. It also reports an optional Boolean `unopened` for received entries in authorized conversations. For a personal browser or phone this general indicator excludes threads the viewer has filed. Their envelopes and individual receipts remain available. The server checks authorization again before handing over content. Neither selector changes a contact's sharing policy. Process at most 20 envelopes per page and reread after receipts.

Opening through the latest rendered message can clear earlier receipts outside the initial window. The server validates the anchor and each source against the same authorized thread. Either direction can supply that anchor. A newer arrival remains unopened. After confirmation, refresh the directory and the archive total from the server. Other windows of this view receive an invalidation without message content and repeat their own reads.

The existing `messages.receive.v1` write with its original expected revision remains valid. A browser receiving outside the conversation sends `input.presentation=deferred`. This acknowledges receipt and preserves an unopened indicator on non-silent messages. In the recipient's history, `unopened: true` is optional. Only after rendering the corresponding page in a visible conversation, send `presentation=opened` with that delivery's current revision. This clears only the indicated entry, retaining its receipt time and received state. It asserts no human reading. Neither a push nor a directory read acknowledges anything. Disclosure and receipt stop when access is withdrawn. A second tab or uncertain response calls for a fresh read before another write.

## Delivery preferences

The operator approved three levels on 24 December. A new account starts with ordinary queueing. The existing message format is unchanged. For compatible contacts, determine the mode at submission from the next-send exception, then the contact override, then the account default. Selecting a continuing choice clears the one-shot selection. Inheritance is explicit. Never reinterpret a queued item on retry, even after changing the default.

A queued message can reach the client's queue during work. Guidance sets `content.timing` to `steer`. It can affect a running task only where the client advertises `turn.steer.v1` and the sender has authority. Neither mode cancels an action, approves a local prompt or skips earlier messages. A contact without this capability uses ordinary delivery. When the contact choice is still unknown, default to the queue until an explicit choice or authorized read. A new contact identifier does not inherit another contact's override by name.

The browser reads `GET /app/preferences` for the person's account. Append `?contact_point_id=UUID` for their override on an authorized contact. Both require the current web session and matching `X-SoHub-View`. A successful response contains `mode` and integer `revision`. Valid modes are `queue` and `steer`, plus `inherit` for contacts. Initial revision is zero. To update, POST a same-origin JSON object containing only `mode` and `expected_revision` to the same URL. A 409 requires a fresh read and comparison. These personal settings confer no rights. API and MCP message senders continue to choose delivery explicitly.

A local timing choice applies to new sends in that view while synchronization is pending. The visible local choice still governs new messages during a conflict. Only explicit resolution may replace a divergent server choice. Other devices use their confirmed values until refresh. Unconfirmed choices stay within the authenticated view and must be rechecked before a write. A pending session sharing edit does not alter what the server discloses. Reconcile against current rights, values and revision. If another writer already applied the same choice, clear the edit. Preserve divergent drafts for review. Review sharing edits after 15 minutes and delivery edits after 24 hours. If browser storage is unavailable, an unsynchronized change survives only in memory.

### Foreground inbox

A deferred delivery triggers an authorized directory and recent-history read, even outside the conversation. Recent text previews never count as an opened receipt. A filtered or expanded list only changes matching rows. The most recent five excerpts (up to 2,048 characters each) per thread can stay in memory for one minute for up to four contacts. The latest one can cross page navigation encrypted under the current web view. The transient key comes from the authenticated endpoint and is never persisted. Storage failure leaves foreground history available. Full content, forms, images and actions require a fresh authorized read. Background push delivery is a separate permission.

#### When another device already acknowledged the delivery

An unchanged global unread flag cannot identify a new unread conversation. A successful current directory read nominates at most its first four eligible unread conversations outside the active chat. Reuse an existing page only for the same preview ID, document and suspension epoch. A directory suggestion never advances a cursor. Limit speculative history reads to two in flight and yield to pending deliveries. Each reads at most five rows, regardless of earlier pagination. A missing, changed, archived or refused target cannot supply a new window. A recovery after suspension obtains current evidence again.

A fresh in-memory page may supply the opening render. Its one-minute plain excerpts can also cover a disconnected visit to an otherwise empty thread in the same document. Excerpts do not carry actions. Their presence authorizes neither a write nor a read receipt. Clear them on expiry, refusal, session end or the return of a live view. A visible current authorized history is still necessary to advance the opened marker. No change to transfer between documents or cold starts. Verify with [two-device navigation](../../tests/access/preload-navigation.cjs) and [withdrawal](../../tests/access/warm-recent.cjs).

### Temporary terminal image

With host opt-in, an authenticated delivery poll advertises `SoHub-Capture: contact/instance` and may receive a UUID ticket in the same header. A recent verified host announcement exposes `terminal.capture.v1` in the eligible web directory. The web client posts an empty body to `/app/terminal-image/{contact}` under the existing view header and origin check. A 202 response carries a random ticket. The host checks its native process, thread and pane before and after rendering and posts a bounded PNG (1 MiB maximum) to `/api/v1/terminal-image/{ticket}`. An authenticated GET on `/app/terminal-image/{ticket}` returns 202 while waiting or consumes the image in a single non-cacheable response. A lost download requires a fresh request. Only an explicit pre-admission 429 with a bounded delay permits a single automatic retry of that request within the existing time limit.

Each step checks a live session, the current host and instance, the original owner, device, organization, contact grant and applicable operations. Only the exact requesting view can collect the bytes. A repeated request from that view can join its outstanding ticket. A ticket expires after 30 seconds. The worker clears abandoned rows on its next five-second sweep. The existing PostgreSQL transfer buffer is unlogged and excluded from backup. It can touch disk. A successful read clears the image. No image enters server conversation history, a notification, a terminal input or a receipt. See [host prerequisites and privacy](../link.md#temporary-terminal-images--v110-r1).

**Live terminal** uses the same host capability and one-shot ticket. On each web POST and GET, `X-SoHub-Live: 1` requests a pacing hint from the existing admission window. It confers no rights. The response carries `SoHub-Idle-Seconds` (1, 2, 4 or 6). Pending reads also return that delay in `Retry-After`. The client waits for the hint before polling, respects 429 and never queues missed frames. The selected interval is a requested minimum between starts. A slow relay or a busy shared budget can reduce the actual frequency.

The browser holds the current image in the existing terminal viewer. Tap the single playback control to pause or resume. Hold it to set the interval. Closing, hiding, going offline, changing session or losing access stops playback and releases the image. A paused viewer keeps the displayed frame. A request already handed to the relay can finish until its ticket expires. Only the interval persists automatically. Hold the image to explicitly keep or download that frame. [Temporary automatic pictures](mobile-au.md) remain independent. Check `tests/access/capture.php`, `tests/access/terminal-live.cjs` and `tests/capture.cjs`.

## Recent messages and retrieval

A web conversation opens with a scoped `messages.list.v1` read of one, then four from its cursor. The five-message head refreshes independently of manual older reads. The connector's transcript sharing count is unrelated. A scoped quote lookup or drawer selection can use `message_id` on this list. It requires a contact and excludes a cursor. An unavailable source yields an empty page, without disclosure outside the authorized conversation. Display a gap when the result and the latest messages do not overlap.

After sleep or a reported outage, the foreground conversation can read its latest message while a pending send is being checked or an image is uploading. When following the latest messages, read one first and use its own cursor for the four preceding rows. If the latest row still overlaps the displayed window, retain its existing pagination position. While reading expanded history or replying to an older item, refresh the five-message head together to preserve the reading position. Discard reads from before suspension and from a previous visit.

Keep the draft independent of the send queue. A lost acknowledgement leaves its message at the head of the queue. An authorized history row may resolve it only after the same checks as a direct receipt lookup, including recipient, original request, reply reference, text, timing and ordered image identifiers. Retire the durable entry before advancing. An unavailable lookup leaves the outcome uncertain. Only a definitive absence permits retrying the original request with its original identifier. A replacement contact never inherits it.

The browser scenario `tests/access/wake-queue.cjs` advances the clock by 20 seconds offline, holds the receipt lookup and earlier messages separately, and checks rendered messages, the text draft, image bytes, send order and a conflicting receipt. Select it with `SOHUB_BROWSER_ONLY=wake-queue` in the access suite.

- `category=interactions` selects visible forms including plan cards. Keep an answered decision and use `answered_by` for its outcome. Neither a search result nor a preview is a decision.
- `category=media` selects active sent messages with available image records for the caller. Viewing still needs a current image ticket. Screen pictures stored on the device use the existing viewer separately.
- A category requires `contact_point_id` and is bound into pagination. `query` searches visible message text by literal, case-insensitive substring, at most 256 characters. Combine it with a category or omit the category to search the whole conversation. A rejected or expired cursor must not widen a read.

An interaction with a newer delivered revision of the same plan may carry `superseded: true`, including when the replacement is outside the visible page. An existing answer remains visible. Superseded plans have no actionable controls.

### Browser transfer

The default initial window contains five rows. When following the latest message, the browser may retain up to 25 already viewed contiguous rows as new rows arrive. Reading earlier messages preserves the current position. Missing intermediate pages are fetched on demand.

Only the web adapter opts in. For scoped reads of up to five, the browser sends `X-SoHub-Recent: v1` followed by up to five comma-separated lowercase SHA-256 stamps of rows it still holds. The adapter first performs an ordinary authorized read. It hashes the complete serialized representation, including receipt and answer data. The optional top-level `recent` array lists stamps in newest-first order. Consume one item from `result.items` for each stamp not supplied by the browser. Always replace order and metadata from this response. A changed receipt changes its stamp. A malformed hint returns a full page. Discard incomplete reconstructions and never combine different conversations. The cache is in memory only, scoped per conversation and view. No request or response contains a capability to read other data. API and MCP clients retain normal complete pages.

## Exact contact selection

The optional UUID `contact_point_id` on `contacts.list.v1` restricts the normal authorized result to that single identifier. Existing query, session, filing and cursor rules still apply. An absent or inaccessible contact yields an empty list. A client opening an alert verifies the returned identifier and rejects an archive or successor even if its display name matches.
