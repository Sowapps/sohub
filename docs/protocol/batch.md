# Ordered mobile handoff

The first ready delivery starts a dispatch immediately. A group can contain up to five consecutive messages already waiting for the same recipient. The link never sleeps to collect another message.

## Agreement at dispatch

A poll item can advertise `batch_limit: 5`. A host with an eligible grouped prompt can then request `input.batch_limit: 5` on that dispatch. Omitting either field retains individual delivery. A group is optional even after negotiation. The first dispatch result remains the anchor. Its optional `following` list contains one to four additional dispatch records in order, each with its own message, delivery, attempt and revision.

An offer with `batch_replies: true` also supports quotations. The host echoes that flag in the dispatch input alongside the limit. Without both sides opting in, a quoted message breaks the sequence. Each quoted member, including the first, carries its own `reply_context.id`. The hub may include a short excerpt after checking the referenced message, conversation, delivery and sender access. The phone cannot supply the excerpt.

The server checks source, ownership, context, session instance, ordering, timing and eligibility before reserving attempts together. A form, structured answer, standalone word “GO” in any case or a change of timing breaks the sequence. Only one web or phone channel and one submission deadline apply. The group carries at most 16,384 UTF-8 bytes of message text and four images in total. The host checks these limits, distinct identifiers and the matching routing fields again. An unexpected group is never submitted.

Apply migration 071 before switching the server. It records the quotation capability on the original attempt, with a default of false for existing rows. A replay with a changed flag conflicts. An exact replay returns status only. Refresh the relay to opt in. For recovery use a release that recognizes 071. Earlier migration checks refuse the newer schema.

## One effect, separate records

The host locks every delivery journal before writing to the client. Each record contains the original identifiers, revision, ordered membership and outcome. No text, image, terminal address or credential enters that journal. Each image is fetched under its own attempt and stays with its message. The native input carries a single anchor and the ordered, individually identified texts.

Inline JSON and the private file fallback preserve each member's optional `reply_context`. For paged reads the terminal cue maps each quoting message ID to its parent ID. This retains the original page format and works across page splits. Quoted IDs and excerpts are data. Only the outer message ID identifies the reply target.

Only the original anchor carries the group acknowledgement, native milestones and correlated answer. Server-side membership links them to the individual deliveries. A receipt for a queued input does not establish that the agent has started it.

A confirmed absence of input allows individual retry. A crash, incomplete journal or uncertain write cannot authorize another terminal submission. An exact native receipt may settle an uncertain outcome. A proven withdrawal must apply to the entire original handoff. Scoped replies, local keyboard activity and private peer notices keep their existing isolation.

## Reopening a delivered input

The host can request `GET /api/v1/deliveries.original.v1` with `contact_point_id`, `instance` and the outer `message_id`. The hub derives read access from both poll and dispatch permissions. It verifies the current host, session, outbound pairing and sender permissions. The exact attempt must have confirmed transmission. An unfinished handoff, withdrawn member, expired pairing or foreign instance fails the read. The original delivery deadline only limits submission.

The response contains `result.contact_point_id`, `instance`, `recipient_id` (the paired mobile contact) and `messages` in original order. Each item carries `message_id`, `attempt_id`, `channel`, `content` and optional `reply_context`. Only the first ID opens a group. For an original image the host presents its member's attempt and message IDs in `X-SoHub-Attempt` and `X-SoHub-Original` on both ticket and download requests.

Update the hub before the relay. The terminal reader fetches the original on every page, even after the active turn changes. It exposes up to five pages of 4,096 UTF-8 bytes of text. A split item repeats its ID, image references and optional quotation. Typed answers appear on the first fragment only. Local readers negotiate quotations with `references: true` and first-page answers with `structured: true`. Older readers retain their original fields. A fresh reader starts at page 1.

Reading leaves delivery and reply ownership untouched. Activity can report `referenced_message` after the native client received the cue, and `retrieved_message` after the paired reader confirmed every page. Neither receipt alone starts work, submits an answer or authorizes an action. During a reporting outage the relay retains up to 128 distinct IDs per receipt kind in its private checkpoint. Older page cursors also expire after 128 distinct reads. Restart at page 1 to recover any lost cursor.

## One reply

The body stays independent of media and decisions. A composite describes its existing projections in order using `parts`, currently `["interaction"]` or `["images","interaction"]`. The latter refers to the sender's original attachment in the same transmitted input. The ordered list is extensible through later negotiation. Only one form is active today. A true `caption` identifies an explicit Markdown report, otherwise the text carries a fallback for readers without cards. Neither a quoted image ID nor a second interaction grants access. The canonical plan label includes the displayed key and version.

An agent answers a group using the first message as `in_reply_to`. On an authorized reply the history exposes `reply_sources` in input order. Individual acknowledgement records remain independent, while a single terminal effect is confirmed through its anchor. Group membership requires transmitted attempts. A deferral does not link later retries.

## Checks

- `php tests/access.php --batch` checks dispatch, image ownership, reply references, delivery milestones, a composite plan and exactly one decision.

- `php tests/terminal-batch.php` checks negotiation and fallback, mixed or duplicate members, limits, contention on the last delivery, lost evidence and withdrawal.
- `python3 -IB tests/terminal.py codex-incoming claude-incoming` interrupts a read and reopens it after driver replacement during a later turn. It also checks quotation splits, photos, typed answers, receipts and refusal after revocation.
- `python3 -IB tests/terminal.py codex claude` exercises both native clients against the local synthetic model. Five messages including the third one's image produce one ordered input and one correlated reply. Replaying a request or losing reply confirmation cannot produce a second input.
- The browser bridge keeps a quoted reply between two otherwise compatible messages. It verifies all three messages in order and one correlated reply per actual dispatch, whether the relay discovers them in one poll or several.
