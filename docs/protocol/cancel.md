<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Priority cancellation and return to live view

A phone can request one cancellation on its current, paired terminal. This action never submits chat content, selects an answer, approves a command, recalls a delivered message or changes a queue record. A native client decides the effect of cancellation. It can interrupt an active turn or change a draft. The phone may request it even on an unknown screen.

## Browser

A shared, writable link advertises `terminal.cancel.v1` to an eligible browser. A read-only channel offers no terminal control. Only the original account, organization and phone source with current contact, send, history and session configuration rights qualify. A current authenticated view supplies `X-SoHub-View`. Writes require the same origin and JSON. Responses are private and non-cacheable. Query parameters, extra input, arbitrary keys and duplicate JSON fields are refused.

| Request | Result |
| --- | --- |
| GET `/app/terminal-cancel/preferences/{contact}` | Settings only. Opening Details neither issues nor replaces an action challenge. |
| GET `/app/terminal-cancel/{contact}` | 200 with `live`, `client`, `automatic`, `auto_supported` and `resume_supported`. A fresh UUID challenge belongs to this view, contact and connection for at most ten seconds. |
| POST to the same contact with `{"action":"resume","live":"…"}` | 202 with a UUID `ticket` and state `pending`. Only a link advertising `terminal.resume.v1` accepts this action. It shares the single-use challenge, outstanding action limit and cooldown with cancellation. |
| POST to the same contact with `{"action":"cancel","live":"…"}` | 202 with a UUID `ticket` and `state` equal to `pending`. The challenge is consumed. A second request with a fresh challenge during an outstanding action or the two-second cooldown receives 429. |
| GET `/app/terminal-cancel/result/{ticket}` | 200 with the state, only for the requesting view. Read while pending. A newer ticket replaces this one. |
| POST to the same contact with `{"action":"configure","live":"…","automatic":true}` | 200 with the updated inspection fields. The same request with false disables automatic dismissal. The server takes the client from the current host announcement. |

Fetch a fresh challenge immediately before each write. A subsequent inspection replaces it. A stale challenge, lost grant or missing binding hides the action. Never retry a press on a timeout, lost response or reconnection. Missing evidence leaves the effect unknown.

| State | Evidence |
| --- | --- |
| `pending` | Waiting for a host claim or its result |
| `failed` | Expired before claim or refused before a terminal write |
| `unknown` | Possible write without conclusive evidence, including a lost host receipt |
| `sent` | The terminal accepted one cancellation. The native effect remains unverified. |
| `resumed` | The adapter confirmed return from terminal history to the live view. This gives no evidence of delivery or turn completion. |
| `dismissed` | A recognized widget or permission was present before the press and the same pinned client showed an empty editor afterwards. This observation says nothing about completion of a turn. |

## Link

The authenticated delivery poll advertises `SoHub-Cancel: contact/instance/link/client/auto_supported`. The first three fields are UUIDs. The link generates a new connection identifier on startup and after a failed exchange. The final field is 0 or 1. Old links and clients without a matching capability continue ordinary delivery.

A response may carry `SoHub-Cancel: link/ticket` or `SoHub-Cancel: link/auto`. The hub claims a manual ticket once, rechecking ownership, live instance, host and requesting context. The ticket expires after eight seconds or ten seconds from the last announcement, whichever comes first. A changed connection or missed heartbeat invalidates pending input. The link accepts only one matching response within two seconds of starting that poll. Local process, transcript, lease, pane and synchronization guards still apply. The adapter sends one Escape for Codex or Claude. A different adapter implements the same semantic operation without exposing its key map.

For manual return to live view, the host also advertises `SoHub-Resume: 1` on each poll. Both inspection and preferences expose `resume_supported`. Changing support invalidates the challenge. A claim requires support on that poll and uses `SoHub-Cancel: link/resume/ticket`, which older links reject. Separate pending and claimed states prevent legacy poll handlers from issuing a cancellation for a resume ticket. The adapter may only leave history on the pinned terminal. It never sends Escape or any application input. A refusal gives `failed`. Lost evidence gives `unknown`. Only a confirmed return gives `resumed`.

The host reports a manual result once via POST `/api/v1/terminal-cancel/{ticket}` with `link` and `state`. Only the claiming host and connection can report within five seconds. The browser may inspect a result until sixty seconds after its deadline. The worker purges announcements older than ninety seconds on its minute sweep. Transient rows are unlogged and excluded from backup.

Manual input takes priority on the next successful poll. A poll handling a cancellation skips dispatch, leaves every message untouched and restarts discovery at the head. Input that already crossed the dispatch boundary keeps its original evidence. A lost receipt cannot schedule another press.

## Automatic mode

The preference defaults to off and applies to one account and client within an organization. A poll hint permits only a local check for a waiting, unexpired message on that contact and instance. After recognizing the widget the host posts the connection identifier as `link` to `/api/v1/terminal-cancel/automatic/{delivery}`. A single successful response grants one attempt. Recheck the preference, original phone sender, live grant, pending delivery, connection and absence of a competing press under lock. A phone request already waiting wins this race. A granted automatic attempt also starts the two-second cooldown. Relay replacement cannot reuse the same grant or claim it again for the same waiting message.

The adapter compares the exact native frame before and after the check, verifies cursor and terminal width at the write boundary, and waits for an empty editor before another automatic attempt. No screenshot, text or fingerprint leaves the terminal through this control.

The current allowlist covers a complete Claude native question matching the [recorded controls](../clients.md) and [fixture](../../tests/cancel.php). It requires a framed selection, live styled cursor, Submit, Type something and the exact selection and cancellation footer. A native permission request, SoHub form, partial or changed screen, draft, busy hint and unknown widget supply no permission. Codex remains manual until a distinct safe widget is established. Client versions and layouts outside the fixture require separate evidence.

Opening Details and pressing Cancel can overlap. Only the action read issues a challenge. A manual press can finish while the same chat stays in the foreground after closing Details. Keep the last result for that chat for one minute. After submission, loss of a response leaves delivery uncertain even if the session closes. Retry only transient reads of the existing ticket. Never repeat the press.

## Verification

- `bash scripts/dev/checks.sh permission` verifies an isolated native Codex permission, a waiting mobile message, one cancellation, no approved command and one answer. A confirmed dismissal requires a recognized prompt followed by an empty editor on the same client. A sent command alone is insufficient.

- `php tests/cancel.php` checks substitution, stale actions, lost evidence and positive and negative widget frames.
- `php tests/terminal-batch.php` checks both cancellation paths and return to live view before dispatch and subsequent ordered delivery of five messages.
- `php tests/access.php --window` in the disposable database checks access, configuration, stale links, competing manual input, opt-out before automatic action, relay replacement, receipts, cooldown and cleanup.
- `bash scripts/dev/checks.sh terminal` exercises the pinned clients with local model fixtures. Codex closes an unknown menu and Claude receives a manual request during work. Copy mode and synchronized panes refuse the press. The [terminal harness](../../tests/terminal.py) also checks permission refusal in its dialog mode. These checks do not establish native support for every widget layout.
