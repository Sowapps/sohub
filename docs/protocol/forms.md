<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Questions and answers in a text message

A session can ask up to 32 questions. The recipient answers once. The terminal reads the answer as ordinary text. This extends `messages.send.v1` without a new operation, a new major or a new `content.type`. The message keeps `content.type` set to `text`, `content.version` set to `1` and `content.text` required. Both new fields are optional. A client that ignores them still shows `text`.

See [declarative questions](forms-r27.md) for all field kinds, bounds, conditional steps, localized choices and presentation blocks. User-supplied code and HTML are excluded.

## Continue on another screen

The original browser reads and saves `/app/form-drafts/{id}` with a revision, step and values. Action and task drafts also identify the contact and version. A stale revision yields a conflict. The saved draft lasts at most 24 hours within the lifetime of the resource.

The source can post its current revision and `share: true` to open a 15-minute editing window, or `share: false` to close it. Another authorized device of the same account and organization lists `/app/form-continuations` and uses the returned ID at `/app/form-continuations/{id}`. Each read and write checks access again. This grants access to the form and draft only. It never gives access to the conversation, file bytes or submission. The source refreshes the draft, reviews it and sends the answer. Losing the acknowledgment of a save must not overwrite edits from another device.

## Named response button

The first field may declare a named action. See the [MCP request](../agent.md#custom-response-button). Its attributes are `id: "action"`, a visible subject in `label`, `kind: "single"`, `required: true`, one entry in `options` and an `action` object containing only `key` and `version`. It may also request `review`. The button label is a nonblank single line of up to 80 characters. Reserve GO for the plan control, ignoring case and surrounding spaces. A name describes an answer. It grants no permissions and carries no executable instruction.

Use the same key for replacements and increase the version. The key matches `^[a-z][a-z0-9_-]{0,31}$` and the integer version ranges from 1 to 9999. The session and recipient identify the scope. A different session can use the same key independently. Keep the actual release in the subject and the explanation in the message so a reader can identify the decision without rendering the control.

The button submits the single option and any other validated answers, linked by `in_reply_to` to that exact message. Up to 31 ordinary fields may follow. An older client can show the fallback text. An ordinary reply never completes the action. The service serializes replacement and acceptance. A new request for an equal or older revision, or a stale response, receives `action_set_aside` (409). A duplicate request with the original identifier and payload returns the original receipt. Expiration and one answer per parent follow the question rules. Older answers remain attached to their own request.

## Work plan and GO

A plan is a question with exactly one field. Its `id` is `decision`, its `kind` is `single`, it is required and its only new option is `GO`. The field also carries `plan`: `key`, `version`, `title`, optional `objective`, `duration`, `progress` and 1 to 12 `lots` (`name`, `result`, `duration`). Every value is a single line of text. A client without the card shows the message text, which repeats the plan.

New clients generate `["GO"]`. A historical plan may still list additional answers after GO. Keep historical replies readable, render only GO and reject any new non-GO plan answer. Ordinary choice questions still require at least two options. Upgrade the receiver and web view before the publisher. Older validators require two choices and can reject a single-option plan.

GO is the ordinary answer to that question, so it is accepted once, from the approving device, before `question_until`. The server also refuses it with `409 plan_set_aside` when the session has sent another plan with the same `key`. Ordinary messages sent meanwhile leave the approval open. The answer proves the person's choice for that version. It grants no permission, and the agent still checks its own scope. See `tests/access/plan.php`.

A completed stationary tap submits GO even if the mobile client omits the click after scrolling. The disabled button shows the pending state immediately. A missing send response leaves the decision locked. Verification reads the original request by ID, including on repeated checks. A missing receipt leaves the result uncertain. See the [touch cases](../../tests/access/guided.cjs) and [receipt recovery](../../tests/access/review-plan.cjs).

## Question: `content.form`

The session sends it as an explicit outbound message: `input.target` is the receiving browser's contact point and there is no `in_reply_to`.

```json
{"request_id": "…", "expires_at": "2026-12-23T10:00:00Z", "input": {
  "target": {"kind": "contact_point", "id": "…"},
  "content": {"type": "text", "version": 1,
    "text": "Please answer: name, color, optional tags",
    "form": [
      {"id": "name",  "label": "Your name", "kind": "text",   "required": true},
      {"id": "color", "label": "Color",     "kind": "single", "required": true, "options": ["red", "blue"]},
      {"id": "tags",  "label": "Tags",      "kind": "multiple", "required": false, "options": ["a", "b", "c"]}
    ]}}}
```

`form` is an array of 1 to 32 objects. Each field requires `id`, `label`, `kind` and `required`. Only the two special cases above allow `action` or `plan` and a single option. This table covers the original field types. For extensions see the [complete contract](forms-r27.md#field-contract).

| Key | Rule |
| --- | --- |
| `id` | `^[a-z][a-z0-9_]{0,31}$`, unique in the form |
| `label` | 1 to 200 characters, one nonblank line. Leading prompt characters ! / # ? @ are refused |
| `kind` | `text`, `single` or `multiple` |
| `required` | Boolean |
| `options` | Forbidden for `text`. Use 2 to 100 distinct strings of 1 to 100 characters on one line each for `single` and `multiple`, or supply `choices` |

`text` is the fallback for a client without form support. Its normal rules apply (nonblank, at most 16384 bytes).

Rules for the sender:

- Only a session credential may send a form, and only through the same checks as an explicit session outbound message: the session registered with `outbound`, to the single device that approved it, resolved again on every call and retry. Any other sender, target or `category` gets `403`/`404` as for any other outbound refusal.
- `form` cannot be combined with `answers`, `timing`, `images` or `in_reply_to`. Refused with `400`.
- `expires_at` of the request is when the question closes. It is returned as `question_until`.

## Answer: `content.answers`

The browser sends a reply linked to the question: `input.in_reply_to` is the question's message ID, and there is no `target`.

```json
{"request_id": "…", "expires_at": "2026-12-23T10:05:00Z", "input": {
  "in_reply_to": "…",
  "content": {"type": "text", "version": 1,
    "text": "Your name: \"Ada\"\nColor: \"blue\"\nTags: \"a\", \"c\"",
    "answers": [
      {"id": "name",  "values": ["Ada"]},
      {"id": "color", "values": ["blue"]},
      {"id": "tags",  "values": ["c", "a"]}
    ]}}}
```

`answers` is an array of 1 to 32 objects with exactly `id` and `values`. `values` holds 1 to 20 distinct strings subject to the [field limits](forms-r27.md#field-contract). The following cases receive `400`.

- an `id` is repeated, unknown to the question, or a required question has no answer. An optional question is either absent or has at least one value, never an empty list;
- `text` and `single` have not exactly one value, or `multiple` has none;
- a `single` or `multiple` value is missing from that question's available options or choices;
- it is combined with `form`, `timing` or `images`, or sent without `in_reply_to`;
- `text` is not the canonical text below.

### Canonical text (what the terminal reads)

`content.text` must equal the server rendering exactly. The server does not rewrite it, so what the person confirmed is what the terminal gets, and replay compares it normally.

- One line per visible and enabled question in the form's order, formatted as `<label>: <value>[, <value>…]`.
- Each value is a JSON string (double quotes, `\"` and `\\` escaped, no escaping of non-ASCII or `/`).
- For `multiple`, values follow the order of the question's `options` or `choices`, whatever order `values` used.
- An omitted optional question reads `<label>: (no answer)`.
- Lines are joined with a single `\n`, with no trailing newline.

Example above: `Your name: "Ada"`, `Color: "blue"`, `Tags: "a", "c"`.

The rendered answer must fit 8,192 UTF-8 bytes before JSON encoding of the enclosing message. A longer answer is refused with `400`.

## Reading a submitted file

The target session reads an accepted file with `GET /api/v1/form-files/{id}`. The [file tool](../agent.md#reading-a-submitted-file) accepts an exact UUID. The local bridge verifies the caller's current pairing and routing receipt. The standalone channel checks that the original mobile answer supplied this candidate ID. The server verifies session access on each request. Text alone cannot grant access.

The response includes the total byte count in `X-SoHub-Size` and the starting offset in `X-SoHub-Offset`. On a short body with both headers, the terminal and workstation readers can request the remaining suffix once. This second GET carries the received byte count as `X-SoHub-Offset` and the full `X-SoHub-Digest`. Both reads must agree on size, name, media type and digest. The server rechecks the caller, attachment expiry and original submission. Both live and recovered channel answers require the exact answer UUID in `X-SoHub-Answer` on every request and response. Only files from a verified task receipt use the separate task reference on this channel.

No partial file becomes available. A second interruption or a lost process discards the prefix. A new read with the same file ID starts at zero while the grant and file remain valid. Legacy complete responses without offset metadata still work. Upload retries retain the server's committed offset under the same file UUID.

The adapter accepts HTTP 200 with `application/octet-stream` and checks `X-SoHub-Name` (percent-encoded display name), `X-SoHub-Media` (JPEG, PNG, WebP, PDF or plain text) and `X-SoHub-Digest` (lowercase hexadecimal SHA-256 of the bytes). Redirects, malformed metadata, empty files, digest mismatches and bodies over 8 MiB fail. The returned object has `id`, `name`, `media`, `digest`, `size` in bytes, and either a random local `path` with `until` in Unix seconds or inline base64 `data` up to 65536 original bytes. See [reception](reception.md). The display name never selects a filesystem path.

Each relay or workstation holds at most 32 copies and 64 MiB total, with mode 0600. It removes an expired copy at the next service check after ten minutes, or when the process closes normally. A stalled or abruptly killed process can delay cleanup or leave a copy behind. Removal cannot revoke bytes already read. The offline exercise `python3 -IB tests/form-files-r27.py` uses a local TLS fixture and a substitute channel transport to check both readers, denials, metadata, size, expiry and normal cleanup.

## Who may answer, and when

The server locks the parent delivery before accepting a new answer. A repeat of an accepted request returns its original receipt (`200`), even after the question has closed.

| Condition | Result |
| --- | --- |
| Caller is not the browser contact point the question was delivered to, including another device of the same person | `404` |
| Caller is a session credential | `403` |
| Question not yet delivered to the browser (state `recorded`, `expired`, …), or the message is not a form, or has been erased | `404` |
| Session ended, expired or revoked, device revoked, membership disabled | `404` |
| Already answered, whatever the request ID | `409 already_answered` |
| Closed by the sending session | `409 interaction_closed` |
| Same request ID with another intent | `409 request_conflict` |
| `now >= question_until` | `410 expired` |
| Invalid answers or text | `400` |

One question has one answer. The database enforces it with a unique index, so two concurrent requests cannot both win.

The answer is a normal message: same conversation, `in_reply_to` set, same receipt, same delivery to the terminal through the host link (`content.text` is the canonical text and `content.answers` is also kept). Receipts and delivery states are unchanged.

## Reading an answer in an application

Save the question's **message ID** from the publication receipt with the exact form and session. Give each field a stable `id` and each translated choice a stable `value`. For example, the labels “Blue” and “Bleu” can share `blue`. Use a separate `textarea` with its own ID for a comment. A free-text follow-up has no structured answer.

An application receives the following object for one validated answer.

```json
{
  "id": "019a8063-25a4-74fc-878c-239f9163b929",
  "in_reply_to": "019a8063-25a4-74fc-878c-239f9163b928",
  "answers": [
    {"id": "colors", "values": ["blue", "red"]},
    {"id": "note", "values": ["First line\nSecond line"]}
  ]
}
```

| Reader | Where to read |
| --- | --- |
| Authenticated host dispatch | `result.message_id`, `result.reply_context.id` and `result.content.answers` respectively. A forced dispatch may add `content.timing = "steer"`. Only delivery timing changes. A sender still cannot set timing on an answer. |
| Paired terminal MCP | Confirm the [route](../agent.md#session-tools), then call `sohub_message` with the outer mobile UUID and paired contact, even for short inline answers. The same authorized reader can reread an answer after another turn takes its place. Reading it cannot reactivate a decision. Page 1 returns the object in `result.structuredContent`. Its JSON text result also carries those fields on `messages[0]`. Later pages continue the fallback text only. Read all pages in order, at most 4,096 UTF-8 bytes of text per page. |
| Local or standalone Claude MCP channel | The notification carries `params._meta["sohub/form_answer"]`. Check the two UUIDs against `params.meta.message` and `params.meta.quoted_message`. The workstation event supplies `id`, `quoted_message` and `answers`. The readable content and tag attributes remain separate from submitted values. |
| Standalone channel after reconnection | `sohub_message` with the original `message_id` reads [historical data](../workstation.md#recovering-a-mobile-message). The JSON result has `historical: true`, `id`, and the submitted `in_reply_to` and `answers` for a form. No notification or task claim occurs. |

Match `in_reply_to` against an outstanding question in this session. Check `id` against the outer mobile message and use it for any authorized reply. Record consumption once for that pair, including across page rereads and reconnects. Ignore a duplicate or an unexpected parent. Read the [answer array](#answer-contentanswers) by field ID and its string values. A multiple selection preserves submitted order, even when the readable text uses display order. Optional omitted fields stay absent.

Older clients can read the original text. If metadata is absent, leave automated processing pending. Never reconstruct answers from visible labels, quotations, excerpts or text. An answer grants no tool access, file permission or automatic approval. File fields carry IDs only and retain the [separate access checks](#reading-a-submitted-file). No additional history or attachment access is required.

Exercise forced delivery with `php tests/access.php --forms`, the maximum paged answer with `php tests/forms-r27.php`, the paired reader with `python3 -IB tests/test_mcp_client.py TerminalAnswer` and a text-independent consumer with lost acknowledgement handling in `python3 -IB tests/workstation-exchange.py`.

## Close without a phone answer

Only the sending session can call the MCP operation `agents.resolve.v1` (`sohub_1_agents_resolve_v1`). Use the exact message ID from the original publication. The session still needs permission to send to that recipient.

```json
{
  "request_id": "018eff9e-4bb1-728a-86fe-b9046269fe42",
  "expires_at": "2026-12-27T14:00:00Z",
  "input": {
    "message_id": "018eff93-cba1-75f8-8249-c1f77b06ed1e",
    "resolution": "handled"
  }
}
```

Use `handled` for a decision already made elsewhere, including at the keyboard. Use `closed` to withdraw a request. Neither status grants approval. Closing a form creates no answer, delivery or terminal input. The original form remains visible under its usual access rules. Closure may precede phone receipt. Retain the original controls, including the submit button, in their disabled state with an explicit reason. Do not ring for an already answered, withdrawn, superseded or expired request when a queued notification or an in-app preview finally loads. A previously displayed alert cannot be recalled reliably. Opening it must resolve the latest state, and the server still checks the decision under lock. A genuine ordinary message in the same batch keeps its own alert eligibility.

The result contains the original message `id` and `resolution`. An identical retry with the same request ID and deadline returns that receipt. A different intent with the same request ID conflicts. The answer and closure paths lock the same delivery. Only the first can succeed. Expired forms, answered forms and superseded revisions cannot be closed again. Unrelated requests and later revisions remain independent.

## History and get

`messages.list.v1` items and `messages.get.v1` results include optional fields on a form message when the caller can see its content.

| Field | Meaning |
| --- | --- |
| `question_until` | UTC date-time (`…Z`) when the question closes (the form request's `expires_at`) |
| `answered_by` | ID of the answer message, once there is one |
| `resolution` | `handled` or `closed` when the sender closed the form |

An answer is available only before `question_until` on a current revision without `answered_by` or `resolution`. History marks superseded revisions with `superseded`. The server rechecks the revision on submission. `content.form` and `content.answers` are returned in `content` as sent.

## Replay

`form` and `answers` are part of the request's intent. A repeat compares them independently of key order, as it does `text`, `timing` and `images`.

## Storage

Questions and answers live in `message.content`. Migration `026_forms.sql` adds the unique index `message_one_answer` on `in_reply_to` for answers. Migration `051_form_resolution.sql` adds a separate closure receipt keyed by message ID and signals the participants on commit. It leaves existing messages unchanged.

For an active outbound link, pipe a JSON object with `text` and `form` to
`php scripts/publish.php LEDGER CONTACT REQUEST_UUID EXPIRY --question`.
Use the same request ID and payload for an uncertain retry.
