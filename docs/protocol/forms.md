<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Questions and answers in a text message

A session can ask its original browser up to 8 questions. The browser answers once. The terminal reads the answer as ordinary text. This extends `messages.send.v1` without a new operation, a new major or a new `content.type`: `content.type` stays `text`, `content.version` stays `1`, and `content.text` stays required. Both new fields are optional. A client that ignores them still shows `text`.

No user supplied code or markup is accepted. Everything below is data.

## Named response button

The first field may declare a named action. See the [MCP request](../agent.md#custom-response-button). Its exact attributes are `id: "action"`, a visible subject in `label`, `kind: "single"`, `required: true`, one entry in `options` and an `action` object containing only `key` and `version`. The button label is a nonblank single line of up to 80 characters. Reserve GO for the plan control, ignoring case and surrounding spaces. A name describes an answer. It grants no permissions and carries no executable instruction.

Use the same key for replacements and increase the version. The key matches `^[a-z][a-z0-9_-]{0,31}$` and the integer version ranges from 1 to 9999. The session and recipient identify the scope. A different session can use the same key independently. Keep the actual release in the subject and the explanation in the message so a reader can identify the decision without rendering the control.

One press submits the single option and any other validated answers, linked by `in_reply_to` to that exact message. Up to seven ordinary fields may follow. An older client can show the fallback text. An ordinary reply never completes the action. The service serializes replacement and acceptance. A new request for an equal or older revision, or a stale response, receives `action_set_aside` (409). A duplicate request with the original identifier and payload returns the original receipt. Expiration and one answer per parent follow the question rules. Older answers remain attached to their own request.

## Work plan and GO

A plan is a question with exactly one field. Its `id` is `decision`, its `kind` is `single`, it is required and its only new option is `GO`. The field also carries `plan`: `key`, `version`, `title`, optional `objective`, `duration`, `progress` and 1 to 12 `lots` (`name`, `result`, `duration`). Every value is a single line of text. A client without the card shows the message text, which repeats the plan.

New clients generate `["GO"]`. A historical plan may still list additional answers after GO. Keep historical replies readable, render only GO and reject any new non-GO plan answer. Ordinary choice questions still require at least two options. Upgrade the receiver and web view before the publisher. Older validators require two choices and can reject a single-option plan.

GO is the ordinary answer to that question, so it is accepted once, from the approving device, before `question_until`. The server also refuses it with `409 plan_set_aside` when the session has sent another plan with the same `key`. Ordinary messages sent meanwhile leave the approval open. The answer proves the person's choice for that version. It grants no permission, and the agent still checks its own scope. See `tests/access/plan.php`.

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

`form` is an array of 1 to 8 objects. Each field requires `id`, `label`, `kind` and `required`. Only the two special cases above allow `action` or `plan` and a single option. Ordinary fields follow this table. Other attributes are refused.

| Key | Rule |
| --- | --- |
| `id` | `^[a-z][a-z0-9_]{0,31}$`, unique in the form |
| `label` | 1 to 200 characters, one nonblank line. Leading prompt characters ! / # ? @ are refused |
| `kind` | `text`, `single` or `multiple` |
| `required` | Boolean |
| `options` | Forbidden for `text`. Required for `single` and `multiple`: 2 to 20 distinct strings of 1 to 100 characters, one line |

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

`answers` is an array of 1 to 8 objects with exactly `id` and `values`. `values` holds 1 to 20 distinct strings of 1 to 1000 characters, one line each. It is refused with `400` when:

- an `id` is repeated, unknown to the question, or a required question has no answer. An optional question is either absent or has at least one value, never an empty list;
- `text` and `single` have not exactly one value, or `multiple` has none;
- a `single` or `multiple` value is not one of that question's `options`;
- it is combined with `form`, `timing` or `images`, or sent without `in_reply_to`;
- `text` is not the canonical text below.

### Canonical text (what the terminal reads)

`content.text` must equal the server rendering exactly. The server does not rewrite it, so what the person confirmed is what the terminal gets, and replay compares it normally.

- One line per question, in the form's order: `<label>: <value>[, <value>…]`.
- Each value is a JSON string (double quotes, `\"` and `\\` escaped, no escaping of non-ASCII or `/`).
- For `multiple`, values follow the order of the question's `options`, whatever order `values` used.
- An omitted optional question reads `<label>: (no answer)`.
- Lines are joined with a single `\n`, with no trailing newline.

Example above: `Your name: "Ada"`, `Color: "blue"`, `Tags: "a", "c"`.

The JSON-encoded terminal answer must fit 850 bytes including double quotes, with apostrophes escaped as Unicode. This leaves space for message and parent identifiers. A very long answer is refused with `400`.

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

Use `handled` for a decision already made elsewhere, including at the keyboard. Use `closed` to withdraw a request. Neither status grants approval. Closing a form creates no answer, delivery or terminal input. The original form remains visible under its usual access rules. Closure may precede phone receipt.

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
