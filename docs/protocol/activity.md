# Observing an agent

## Text delivery evidence

After observing the reference in the native client, a relay can report the outer UUID as `referenced_message`. After returning all ordered text pages to the paired reader, it can report `retrieved_message`. These optional fields of `sessions.activity.v1` may overlap each other and the native milestones. Only a transmitted attempt on the exact binding can anchor a sample. A reference to an unrelated delivery or a batch member rejects the whole sample.

History keeps each first observation as `referenced_at` and `retrieved_at`. An interrupted read has no completion time. These observations confirm transport only. They neither prove model understanding, attachment download or actual work nor change a decision. A separate `started_at` still requires the native start evidence below. A correlated reply keeps precedence. Clients without the extension provide no such evidence.

All members of the original transmitted group share the observations. For an indirect delivery, details retain the individual ID and offer the head ID as `group_reference` on other members. Use the head ID for recovery, otherwise use the original message ID. Never submit the message again to test recovery.

## Availability

Use `SOHUB_SESSION_ACTIVITY=1` on an approved link. The server and project are display labels configured on the host. A browser cannot choose a process, read an editor, change a permission or resolve a filesystem path. Use the [profile controller](../links.md) for additional links.

The enrolled host writes `sessions.activity.v1` for one current contact and its exact instance. Use the usual request UUID and deadline. Example input with synthetic values below.

```json
{
  "contact_point_id": "018fd6a5-6811-74fc-9e7f-191f852f894b",
  "instance": "018fd6a5-6811-74fc-9e7f-191f852f894c",
  "client": "Codex",
  "server": "Atlas",
  "project": "Journal",
  "state": "permission",
  "observed_at": "2026-12-23T12:00:00Z",
  "incident": "018fd6a5-6811-74fc-9e7f-191f852f894d"
}
```

A sample normally follows a change or five seconds without a change. The latest accepted observation wins. Replaying a request cannot renew it. A late observation fails and the next sample can recover. After 15 seconds the status is unknown. A closed session is offline. An optional random incident UUID distinguishes two successive permission screens. Only the local process compares the displayed prompts. No fingerprint, command, chain of thought, prompt body or typed draft is transmitted by the observation channel.

An enrolled workstation using the Claude channel sends a heartbeat every ten seconds. Before the first one, a retained web directory entry may carry `awaiting_workstation: true` without any activity object. A fresh workstation observation with unknown terminal state means connected. Show unconfirmed presence after 15 seconds and the link as offline after three missed heartbeats (30 seconds). This says nothing about power or keyboard readiness. Do not infer this from a suspended or offline phone. An open session accepts queued messages throughout, and the next heartbeat restores its connected label. Ending the session remains a separate event.

The web device list can include `session_access: true` on an organization access entry issued to a session host. Keep it separate from personal devices and other shared access. This hint does not authorize viewing any additional sessions.

The same authorized device requests retained sessions in contacts or history. Activity has a state, timestamp, client and optional server and project. Its reliability depends on fresh evidence.

| State | Evidence and limits |
| --- | --- |
| idle | Recognized empty editor, with a completed turn where the client supplies that signal. Input is rechecked at the delivery boundary. |
| working, thinking | A current turn or native progress indicator. Thinking requires a specific visible indicator. The generic state covers undifferentiated work. |
| draft, paused | Occupied editor or pane not available for normal input. A wrapped or ambiguous draft may yield unknown. |
| permission | A detected approval dialog. The session can link to an explicit client request. A terminal observation alone offers no remote choices. |
| question, error | Available to clients that report these states explicitly. Structured messages are independently answerable in the chat. |
| unknown, offline | Insufficient or expired evidence, or a confirmed end. Never infer readiness from silence. |

Activity never authorizes delivery. The host checks the exact process, transcript, editor and requested timing again. Guidance requires a separate capability and explicit selection. Read [notification consent](alerts.md), [live updates](live.md) and [answer validation](forms.md) separately.

### Reviewing a blocked request

The current report, session details and a live permission alert open the same interaction drawer. The drawer reads its current page from the server. It can select a single open question linked to the operation, or an unambiguous standalone client question for this contact. An expired, replaced, closed, earlier or already answered card is never selected. Choose from the list if several questions qualify, another page remains, a default is supplied or the server reports a different operation or latest report. A client with no structured request can still offer terminal inspection and manual cancellation in session details.

This is a navigation convention for existing forms. A client declares a single required field of kind `single` with an id of `sohub_choice_` followed by 16 lowercase hex digits and a finite question deadline. Use `cards: true`, stable values and labels with the client's actual shortcuts in the desired order. No default. On an adapter supporting composite replies, address the input using `in_reply_to` with the interaction part and caption. The local relay currently limits that combination to plans. An unlinked request can be selected automatically only with a fresh permission or question observation. Before replacement close the old question with `agents.resolve.v1`. The client checks the original sender, session, still pending question and field, deadline and allowed value once before acting. A label, field name, shortcut or screenshot cannot establish authority or send a keystroke.

The existing [workstation Read request](../workstation.md#optional-read-permission) uses `sohub_read_once_` with the same suffix and its own restricted choices. No generic terminal adapter acquires this capability from an activity sample. See the drawer and stale request checks in `tests/access/ongoing.cjs`.

## Optional per-message observations

At registration, declare `queue_status: true` for queue observations and `withheld_status: true` for withheld observations. Historical registrations retain their original capabilities. New drivers can declare either capability independently of their display name.

A host can attach up to 32 ordered `queued_messages` UUIDs and one `started_message` UUID to `sessions.activity.v1`. Omit absent evidence. The lists cannot overlap or contain duplicates. Only published delivery attempts for that host, instance and organization qualify. Requested timing describes intent. A client that queues a guidance request separately reports the observed queue just like any other separate input. Neither submission nor start alone proves an interruption. An observation can never submit input, complete a delivery or change its deadline. Exact retries are idempotent. Activity never exposes these IDs to the directory.

A linked reply can mark an input `received` while the same turn continues. A fresh sample may still identify that input through its original handoff. The server updates presence and processes other eligible milestones in the sample. It preserves queue, start and withheld observations for that input and its batch. Late text receipts can still arrive independently. A reference to another host, a pending dispatch or a batch member other than the anchor still rejects the entire sample.

History may include the server's first `queued_at` and `started_at` observation times. Sampling may miss a short stage. Older clients omit these fields. A native user event is the start of client processing, without claiming a particular model invocation. A session's general activity is insufficient. The optional `answered` flag requires a correlated reply received by the original device. These fields do not extend the delivery state enumeration.

### Local intervention during a mobile turn

A capable connector may report one optional `withheld_message` after completion when another input superseded the exact mobile request. It identifies a transmitted message for the same host, organization, contact and instance. It cannot also appear among that report’s queued or started IDs. The server records the first observation as `withheld_at`. An accepted reply takes precedence in the display.

The client can explain why a response stayed local without learning the other input or the output. Continuous sharing must also suppress the mixed exchange. This notice never authorizes another delivery. Absence of the notice is inconclusive, including on old connectors and when sampling is interrupted.
