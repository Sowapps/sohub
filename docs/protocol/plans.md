<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Read-only plans

Use `sohub_plan` with `plan.preview` to share a plan for discussion without
asking the recipient to approve it. The value explains why GO is unavailable.
Supply a single nonblank line of 1 to 240 Unicode characters. Control and
format characters, line separators, booleans and null are invalid. Omit
`preview` only for an authorized [active proposal](forms.md#work-plan-and-go).

## Example

The following object is the `plan` argument. Keep the usual
[session route and publication fields](../agent.md#proposing-a-plan).
In a mobile reply, keep the original outer message ID in `reply`.

```json
{
  "key": "SEARCH",
  "version": 2,
  "title": "Search the catalog",
  "duration": "20 min",
  "progress": "40% to 45%",
  "preview": "Waiting for the catalog owner to confirm the sample.",
  "lots": [
    {"name": "Search", "result": "Find a record by title", "duration": "20 min"}
  ]
}
```

The terminal MCP server, [one-shot caller](../agent.md#one-shot-call-without-native-tools)
and Claude channel carry the same reason into `content.form[0].plan.preview`.
Check that the tool supports this field before sending. If support is missing,
keep the preview pending locally and update the component. Dropping the field
would request approval. A publication receipt confirms only the message.

## What the recipient sees

A preview remains a plan in conversation history, Interactions and message
detail. Display its reason alongside a disabled GO. Treat `preview` as the
display state even when the compatibility fields say the question is closed.
The server returns `resolution: "closed"` and sets `question_until` to the
creation time for older readers. It stores no answer or external resolution.
The normal delivery deadline still applies.

The card synchronizes silently. It creates no unread indicator, foreground
alert, push wake, outstanding decision or [operation](operations.md). A
recipient may still write an ordinary message. An existing operation keeps
its current status.

## Replacements and refusals

Publication replaces any earlier unanswered card for the same sending
session, recipient and plan key across that person's devices, even before
the replacement is received. A preview therefore retires a previous active
proposal. Use a different key for an independent discussion. A new active
proposal needs its own publication and message ID. Reusing an existing
request ID with a changed reason or omitting the original reason conflicts
with the first request.

The server checks the original stored card on every answer, resolution and
draft request. An authorized attempt on a delivered preview returns
`409 interaction_closed`. A stale GO on the prior active proposal returns
`409 plan_set_aside` while it would otherwise be open. Publication and GO
share the recipient's decision lock. An answer waiting behind publication
rechecks the replacement after the lock is released. An already accepted
GO remains recorded against its original message.

## Checks

Run `php tests/access.php --forms` in the isolated PostgreSQL test environment
for delivery, read-only projections, replacement races and a subsequent
single valid GO. Run `python3 -IB tests/test_mcp_client.py OneShot`,
`python3 -IB tests/agent.py`, `python3 -IB tests/standalone-channel.py` and
`python3 -IB tests/workstation-exchange.py` for the local and channel paths.

### Unavailable wake-up

An author can include `schedule_unavailable` only with `preview`. It carries
a display time (`time`, 24-hour HH:MM in the reader's agreed local time) and a
single-line `reason` of 1–160 characters. Both must be present. The unavailable
button explains the limitation in the chat and in task tracking. It has no
handler. The display never creates a timer, asks for approval or starts a job.
The fallback includes both the time and the reason. Omitting the field makes
no claim about availability.

Only offer a real scheduling action after a neutral one-shot check proves the
intended local session can receive the wake-up, deduplicate it and cancel it.
A client feature flag or a cloud automation without the local conversation
does not prove this. With no verified route the operator can still request a
separate live proposal at the desired time.
