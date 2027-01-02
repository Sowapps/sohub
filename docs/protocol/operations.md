# Long operations

## Lot identity

Since v1.3.0-r1 a report on a plan or independent operation can include `content.operation.lot`. When present, it has exactly two required fields. The sender chooses a lowercase UUID `id` once for the lot and repeats it with its display `name` on each update, including waits and resumption. The name is a nonblank single line of up to 120 characters. Use a fresh UUID even when the next lot has the same name. The name describes the lot, the label describes the current step, and the title belongs to the whole operation.

Legacy senders use the two required fields alone. The server checks author and opening. A terminal `operation.state` ends the whole operation. A lot UUID grants no rights.

### Independent lot reports

When the live `sohub_post` schema supports them, supply all four additional fields in `operation.lot`. Keep the same lowercase UUID and exact name at the one-based `position` in the approved plan. The `total` is the plan size, up to 12. Choose `phase` from Analyse, Conception, Développement, Recette, Review, Livraison, Ouverture or Blocage. Use `state` for this lot alone. A terminal lot cannot reopen.

Running work can move to `waiting` or `blocked` and resume. Use the latter
for an obstacle and explain the recovery in the report. Only running lots
animate. Explicit completion earns a green check. Use `failed` for failure
and `cancelled` for confirmed abandonment. Both are terminal.

Updated terminal bridges require a separate success summary after measured
lot reports. The server checks every measured position before accepting
success. Older clients can still combine an explicit last completion and
global success if that closes every lot in the same transaction. Failure
and cancellation can stop work early. For a short operation a percentage
on a successful closing report must be 100.

For example, after completing the first of three lots, start its successor with `operation.state` running, `lot.position` 2, `lot.total` 3, `lot.phase` Recette, `lot.state` running, `operation.label` “Lot 2/3 · Recette” and `operation.percent` 33. If combining these reports, supply the open predecessor’s UUID in `lot.completed_lot_id`. Omit that field for simultaneous work. Finish one lot independently with `lot.state` completed and keep the operation running until its actual end.

Report the plan, lot number and name, nature, measured total, verified result, next step and estimated plan finish in the message. Give the remedy, responsible party and recovery check for a blocker. Keep deployment details and release figures out of the percentage. Count explicitly completed lots only, multiply by 100, divide by the plan size and round down. A later start cannot confirm an earlier success. Readers with partial history must leave unconfirmed outcomes open. See [the lot example](../design/lots-r13.html#lots).

Each snapshot stands alone. A missing `lot` leaves the report ungrouped and clears any lot from the current summary. Older senders can continue to omit it. Older readers can ignore it and use the text. Upgrade the server before sending the new field. A server with the earlier closed input schema rejects it. This change uses the existing message body and needs no database migration.

### Grouping for history readers

The [r6 conversation](../../web/lots.js) groups tagged reports. The viewer can select grouping by lot or by plan in session details, or follow the server setting. The default is by lot unless PHP receives `SOHUB_PROGRESS_DETAIL=plan`. These choices apply to presentation alone. Readers can derive the view from authorized history using these rules.

- Within the same contact pair and conversation, group by opening UUID and `lot.id`. The opening is `in_reply_to` on an update and the message's own `id` on an independent opening. Never group across archived sessions or infer identity from text, order, time or a name.
- In plan mode use the same grouping without the lot UUID. Only tagged reports participate. A later lot does not prove that earlier work succeeded. Keep the last authored state for past lots and reserve active animation for the exact current report.
- Keep each untagged report separate by message ID. Deduplicate repeated pages by message ID. For a group, keep the position of its earliest loaded report and use its newest loaded snapshot in server order, including the display name. Recompute as more pages arrive. A group never consumes an unrelated message between reports.
- Keep all source IDs addressable for links and replies. A live control requires the exact current contact, opening and `ongoing.report_id` among those messages. A lot UUID cannot address a progress request or select a pending decision. [Revalidate the decision](activity.md) before acting.

Exercise [the history checks](../../tests/access/operations.php) and [browser cases](../../tests/access/lots.cjs) with a wait, two same-name lots on different pages, an older sender and a different viewer. The [terminal](../../tests/test_mcp_client.py) and [remote channel](../../tests/standalone-channel.py) cases include partial objects that must be refused. Confirm `lot` in the actual client's `sohub_post.operation` schema. An existing process can retain an earlier schema after a server upgrade. Until it supports the field, continue sending ordinary untagged reports.

## Message identity and history · v1.2.0-r34

Keep each delivered report in its original message slot, including waiting, cancellation and completion. A later report never overwrites an earlier message. The status in the session header describes the client. A paused operation can belong to an available client. A free-text percentage cannot supersede a structured report.

For a current report the server returns `ongoing.report_id` alongside `reported_at`. Only the server assigns this UUID. It identifies the message that supplied the snapshot, even when two reports share a timestamp. `ongoing.id` still identifies the opening for progress requests. Without a matching visible row, the live control belongs in session details. A sample is never a stored message. An empty, closed or revoked operation leaves no live control on historical reports.

Exercise `tests/access/ongoing.cjs` with two reports, an intervening reply, a later operation and a return to the conversation. The old single moving status fails the two-report assertion. `tests/access/operations.php` checks the report identity separately from the opening.

Since v1.2.0-r33 a visible report in `ongoing` includes the server creation time `reported_at` in UTC. The author cannot set it. A GO alone has no report time. After five minutes without a new report the phone shows the report age and only a fresh observation, without extrapolating a percentage. A permission prompt takes precedence over a running report. A later observed return is distinct from approval.

The progress action preserves the message and parent identifiers through the configured inbound transport. See [channel proof](../../tests/standalone-channel.py) and [mobile checks](../../tests/access/ongoing.cjs).

The visible conversation also projects a fresh working, thinking or blocked observation into the same indicator. This covers analysis before a plan exists. A sample alone opens session details and grants no right to request progress. A declared operation keeps its identity, title and measured progress. During plan work a fresh local permission request takes precedence over a generic stage. A reported wait with its own reason keeps that reason. A detected indicator disappears on idle, sample expiry or suspension. It never writes to the conversation or completes a declared operation.

The live indicator follows the matching report in the conversation. Supply a short current label. For a wait, describe the actual cause and the next required action in the report text, with the cause in the label. Use a generic status only if no detail is available. Report waiting for input, a lost connection or a pending stop accurately. A request to stop needs confirmation. Publish a terminal report once to remove the live indication.

Use ordinary `messages.send.v1` messages. Every report has readable text for clients that do not display a work summary. The optional `content.operation` field carries a snapshot. It requires the same sender, recipient and delivery checks as any other message. Reporting work grants no execution, approval or cancellation rights.

## Starting work

For short work on an ordinary delivered mobile input, the session explicitly
accepts it with `short: "start"`, `state: "running"` and a fixed title in
`content.operation`. Use the input ID as `in_reply_to` on this and every
subsequent report. Repeat the title and use `short: "update"` through final
closure. Do not send a lot. This works on a reply-only session. A second
start, an update without a start and an attempt on a decision are refused.
An exact retry returns the prior receipt. Receiving, reading or quoting the
input cannot start work. The [single entry](../design/lots-r14.html#short)
keeps the first report position and the latest delivered state. When only
an update fits in the initial window, show the group before intervening
messages until the reader loads its exact opening.
The individual reports remain available in details.

For a plan, send the [structured GO answer](forms.md). Its message ID identifies the work. The approving device sees `approved` immediately. A text message saying GO has no effect on the summary. Only the original session can report on the approved plan, after receiving the answer. A reply-only session can do this without initiating a conversation.

For independent work, a device or a session with permission to initiate sends a message with a target, a title and an initial state of `running` or `waiting`. Its message ID identifies the work. Only the original sender can update it.

## Reporting and closing

This example shows the input for an update. Use the usual request ID and deadline around it.

```json
{
  "in_reply_to": "018fd6a5-6811-74fc-9e7f-191f852f894b",
  "content": {
    "type": "text",
    "version": 1,
    "text": "The first two folders have been checked.",
    "operation": {
      "state": "running",
      "lot": {"id": "a9b08388-fe32-4e8c-a779-24877eb3f38b", "name": "File review"},
      "label": "Checking folders",
      "percent": 40
    }
  }
}
```

Always reply directly to the opening message or GO answer. The state is required. Optional `label` and `title` are nonblank single lines of up to 120 characters. The title stays fixed. Optional `percent` is an integer from 0 to 100. Omitting the label or percentage clears it. Use a separate message for forms, attachments, actions or guidance. An ordinary message requesting progress leaves the state unchanged.

A report of `completed`, `failed` or `cancelled` closes the work. The session can close directly after a GO. Exact retries return the same receipt. Further reports on a closed operation fail. Keep the final report in history.

## Reading the summary

The author can recover a commitment without replaying a message. Read
`tasks.list.v1` with `{"work":true}` alone on the exact live session, or
`messages.list.v1` for one authorized contact as a device. The result field
`work` is null until a report is accepted and after closure. It gives the
opening ID and latest authored report, plus `lots` with the last report ID,
server timestamp and state per measured lot. Include simultaneous completions
when counting. This snapshot is independent of page size, the selected page
and report delivery deadlines. A missed delivery does not undo a commitment
or a terminal report. This read gives no authority to start a task, change
contacts, inherit an archived registration or replay a write.

### Private reminders

The author’s work snapshot includes `reminders` only when a report is due.
Each UUID points to the latest report of one still-open measured lot. An
operation without open measured lots uses its own latest report. Recheck
the current snapshot before reporting. Never replay a reminder or use it
to start work. A closure removes that reminder on the next read.

The default deadline is 20 minutes from server acceptance of each report.
The server operator can set `SOHUB_PROGRESS_REMINDER_MINUTES` to an integer
from 1 through 1440 in the PHP process environment. Missing or invalid values
use 20. Restart those processes after changing their environment. Older
servers omit this field. This setting changes the reminder only.

The paired bridge checks privately at routing confirmation and after an
accepted publication. The standalone channel checks after a linked reply.
An inactive or disconnected client gets no wake-up or automatic turn.
Failure of a reminder lookup cannot undo a publication or authorize a retry.
Nothing is sent to the phone.

`messages.list.v1` with `contact_point_id` returns `result.ongoing` for that exact pair, independently of page boundaries. It contains `id`, `title`, `state` and any reported `lot`, `label` or `percent`. For an approved plan, `plan_id` identifies the original card. An inactive pair returns `null`. Unfiltered history omits the field. An incoming report becomes visible only after delivery.

Only the newest opening can be current. An approval without a report disappears at the GO message deadline so older plans do not remain visible indefinitely. A delivered GO can still receive a report after that deadline. An explicit `running`, `waiting` or `blocked` report keeps the operation current and prevents another opening or plan proposal for that pair until closure. A bare GO does not block a later plan.

While the opening message is only recorded, the summary includes `pending: true`. Display the operation but defer requests for progress until dispatch allows a correlated reply.
