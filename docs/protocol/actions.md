<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Declared actions and task tracking

## Recover a missing preview

If a client denies a request, read the exact task to distinguish registration from execution. Report the refusal to the owner. Never retry a cancelled permission. If the owner explicitly requests another attempt after a known refusal, verify that the same declaration, task, parameters, message and revision are still current. Only a fresh claim can start the consultation. When a claim receipt is lost, a running state or a repeated response cannot substitute for it. Inspect the existing result and report uncertainty if necessary.

The [night preview case](../../tests/access/night-preview.php) demonstrates independent selection after a lost claim and a read-only preview. The [bridge case](../../tests/task-bridges.py) reconstructs the adapter between requests. A plain preview, a claim and reopening a result authorize neither scheduling nor development.

## Contract

[Agent example](../agent.md#declared-session-actions) · [Workshop](../design/actions-r5.html#menu) · [Wire schemas](../../src/Protocol/ActionContract.php)

A registered session may offer an action to the original owner of its live binding. The owner selects the action directly in **+**. A linked event in the thread or Interactions opens task tracking. An action requests work from an agent. The hub stores the request and its status. It never interprets a command or launches an agent.

### Presentation

A declaration accepts optional `icon` from the [shared catalogue](trees.md#icon-catalogue) and `display`, either `icon_text` (default) or `icon` (requires an explicit icon). Omitted icons use `checklist`. The required title provides the accessible name and the compact button's tooltip. Both reads return supplied fields. Existing declarations need no migration. A withdrawal has no presentation. Update the server before publishing these fields through the session tools.

Entering a conversation starts discovery, including when attachments are available. The current view holds only shortcut labels, presentation, identifiers, versions, revisions and a history indicator. Opening **+** uses the snapshot immediately and refreshes it in the background. New offers appear on the next opening. Invalid offers are excluded. Without offers, history or standard options, the menu stays closed. Selecting an offer reads its exact definition again. A different version, consumed revision or lost right stops selection. Only a separate submission can request work.

## Authority and endpoints

Every call, including a retry, checks the active organization, person, device, host binding, current contact and instance, mutual contact access, message permissions and the session's send grant. The direct human owner needs list contacts, list messages and send rights. The target must still receive text. Names, agent dialogue grants, copied notices and matching conversation titles confer no access. There is no group, fallback contact, steering, terminal control or inherited task on a replacement session.

| Caller | Method and path | MCP selector | Result |
| --- | --- | --- | --- |
| Registered session | POST `/api/v1/actions.declare.v1` | `sohub_1_actions_declare_v1` | Stored version, ID, revision and withdrawal flag |
| Registered session | GET `/api/v1/tasks.list.v1` | `sohub_1_tasks_list_v1` | Own catalogue and tasks, or one exact selection |
| Registered session | POST `/api/v1/tasks.update.v1` | `sohub_1_tasks_update_v1` | Task status and revision |
| Owner | GET `/app/v1/actions.list.v1` | — | Available actions and task tracking |
| Owner | POST `/app/v1/actions.execute.v1` | — | Immediate recorded task receipt |
| Owner | POST `/app/v1/tasks.respond.v1` | — | Updated receipt for one answer or cancellation |

Only the three registered-session paths above and GET `/api/v1/form-files/{id}` accept the session's MCP identity on the HTTP API. The latter requires a file UUID and file access checks. The browser uses its normal same-origin session and view header. A host, personal token, represented caller or unregistered MCP client cannot act for either party.

## Selection

Use the [normal envelope](README.md#identifier-ownership) with a fresh `request_id`, UTC `expires_at` within 24 hours and `input` for writes. The local tools limit their own writes to five minutes. The execute deadline also bounds the task. The web client chooses 23 hours to leave room for clock skew. The live binding can end earlier.

1. Declare with `key` (lowercase initial letter, then lowercase letters, digits, hyphens or underscores, 32 characters total), positive integer `version`, `title`, `description`, boolean `cancellable` and optional `form`. Use a higher version on every change. To withdraw, send only `key`, a higher `version` and `withdraw: true`. The current catalogue holds at most 32 entries. An old version never becomes current again.
2. Every owner call includes `contact_point_id` as a GET parameter or inside `input`. Discovery returns `actions` and up to 25 recent task summaries in `items`. For older tasks pass `next_cursor` back as `cursor`. Read one definition with `action_id`, one task with `task_id`, or recover a missing owner receipt by `original_request_id`. These selectors are mutually exclusive. Discovery returns summaries. Only a detail read includes the requested form or values.
3. Execute with `action_id`, exact `version`, top-level `expected_revision` from the reviewed definition and `answers` for its form. Each answer has `id` and string array `values`. The server validates against the stored schema and binds uploaded file IDs in the same transaction. Plans and named decision buttons are excluded. The caller cannot supply a schema, a command or a destination override.
4. An accepted selection consumes its revision, including when a second press uses a different request ID. The owner can deliberately select the action anew. A revised or withdrawn declaration closes an unclaimed request as superseded. Active work stays pinned to its original key and version.

### Return to an existing task

An owner's exact `action_id` lookup returns at most one entry in `items`. It is the latest task summary for that action version and binding, even beyond the first history page. A different version starts empty. No result or parameters are included. Session-side declaration lookup is unchanged.

A session can reply to its task notice with a [read-only plan](plans.md).
For a completed task, an exact task or selected action read may include a separate `preview`
with `task_id`, `message_id`, `created_at` and the read-only `form`.
It requires message read access on the original contact and delivery to the
same device. Only the latest linked plan qualifies. Withdrawing it, publishing
a replacement or changing action version removes the projection. List pages
and agent reads omit it. Clients must match the task ID, keep GO inert, show
the reason and never execute a request while inspecting a preview. An explicit
update consumes the current action revision like any new request.

If a later request has yet to complete, selecting the action may also return `preview_task`, the summary of the last completed task of the same version. In this case match `preview.task_id` to that summary, verify its action and version and show the preview timestamp separately. The latest attempt stays in `items`. A task detail never borrows another task's preview. A removed or superseded result cannot uncover an older completion. A recorded task means the agent has yet to claim it. Follow the receipt to read a reported failure.

The [form](../design/tasks-r29.html#request) separates that summary from the button for a new request.

Selecting the summary, a task message or the drawer reads the same exact `task_id`. Every read rechecks the owner, contact and instance. While visible the detail checks an open task every five seconds, a terminal one every thirty seconds and both on return. A stable revision and state preserve an open editor and its selection. A subsequent answer retires that editor. A refused detail clears it. An outdated answer is reconciled with a read only. Retry of an uncertain submission remains a receipt lookup.

## Delivery and state

The task, receipt, ordinary message, audit and pending delivery commit together. Only a server-generated notice with a task UUID and state travels to the session. Values and file references are read from the authenticated task. A stored task notice gives the thread and drawer a link. Text resembling a notice has no link. After an interruption check the receipt by reading tracking. Never replay a press.

The agent reads `parameters` and optional `input_files` after delivery. A task change always names the `task_id` and supplies the current top-level `expected_revision`. The standalone channel additionally binds task reads and updates to the latest owner notice via `message_id`. A channel declaration requires a mobile parent observed on the current link.

| Current state | Change | Evidence |
| --- | --- | --- |
| recorded | Agent sets running, or fails without starting | Only a **fresh** running claim returns `claimed: true`. A repeated intent returns its stored receipt without this flag. |
| running | Report progress with optional `detail`, ask a question or finish | One question with a form. No replacement question or generic approval. |
| question | Owner responds once with `answers` | The delivered response is available as `answers` and optional `answer_files`. |
| answered | Agent continues or finishes | Continuing never issues a second claim. |
| recorded or active and cancellable | Owner sends `cancel: true` | Before claim the hub cancels directly. After claim the state becomes `cancel_requested`. |
| cancel_requested | Agent reports the actual outcome | Only a confirmed stop is `cancelled`. Completion, failure or uncertainty can win the race. |
| completed, failed, cancelled, unknown, superseded or expired | Read only | Agent terminal reports require a plain text `result` of 1–4096 characters. The hub never asserts an external effect on its own. |

An unanswered question can also end in failure or uncertainty. An expired request that never started cannot be claimed. Running work without a timely outcome remains unconfirmed. No task is resubmitted by the host, browser, local publisher or channel. On a stale revision fetch the current state. On an uncertain claim, verify the existing outcome independently and never execute from a read. Reusing the same request ID with changed arguments is a conflict.

## Evidence

Run `php tests/access.php --actions` on the isolated PostgreSQL fixture, `php tests/task-publisher.php`, `python3 -IB tests/task-bridges.py` and the `actions` and `task-handoff` parts of the browser suite. The cases include a stale selection, duplicate claim, wrong session, copied message, lost receipt, question, cancellation and closed result. These fixtures exercise protocol and adapter behavior. A real external action still needs evidence from its implementing project.
