# Observing an agent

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

The same authorized device requests retained sessions in contacts or history. Activity has a state, timestamp, client and optional server and project. Its reliability depends on fresh evidence.

| State | Evidence and limits |
| --- | --- |
| idle | Recognized empty editor, with a completed turn where the client supplies that signal. Input is rechecked at the delivery boundary. |
| working, thinking | A current turn or native progress indicator. Thinking requires a specific visible indicator. The generic state covers undifferentiated work. |
| draft, paused | Occupied editor or pane not available for normal input. A wrapped or ambiguous draft may yield unknown. |
| permission | Supported native approval dialog. Handle it locally. Other prompt shapes and languages may go unrecognized. |
| question, error | Available to clients that report these states explicitly. Structured messages are independently answerable in the chat. |
| unknown, offline | Insufficient or expired evidence, or a confirmed end. Never infer readiness from silence. |

Activity never authorizes delivery. The host checks the exact process, transcript, editor and requested timing again. Guidance requires a separate capability and explicit selection. Read [notification consent](alerts.md), [live updates](live.md) and [answer validation](forms.md) separately.
