# Decisions, forms and actions

## Recovering reported work

The author can [recover a reported operation](../../protocol/operations.md#reading-the-summary)
and every measured lot independently of history pagination. A report remains
binding after its delivery deadline. Access stays with the current author on
the same contact. [Protocol checks](../../../tests/access/operations.php) cover
an expired report, a five-message history and a different session.

On a delivered mobile request, a reply-only session can explicitly
[take on short work](../../protocol/operations.md#starting-work). Each report
keeps the input ID and title. The [group](../../../web/lots.js) keeps the
first loaded position while updates change its state. Reading alone, a
second acceptance and a late update after closure cannot start another row.

An author’s [private reminder](../../protocol/operations.md#private-reminders)
names each overdue lot independently on recovery or a supported interaction.
A fresh report on a different lot leaves the reminder in place. The
[integration cases](../../../tests/access/operations.php) cover overdue
parallel work and refusal after closure.

[Current scope](README.md) · [Outstanding differences](../target/interactions.md)

## Requests and reports

In the per-lot view each explicitly running lot animates while the operation
is live. Completion stops its own arc and shows a green check. Missing closure
is distinct from a successful outcome. Reduced motion keeps the same labels.
Individual agents still have to publish those states.

The [updated bridge](../../../scripts/remote/exchange.py) separates a
measured lot completion from global success. A blocked lot stays open,
stops animating and prevents success until it resumes and completes.
See the [protocol and legacy compatibility](../../protocol/operations.md#independent-lot-reports)
and [browser cases](../../../tests/access/lots.cjs).

The personal assistant's [account settings](../../design/assistant-content.html#assistants)
separate questions and plans from [document access](../../assistant-documents.md).
Both start disabled and apply to the shared connection. An enabled author can
ask a question, publish a plan or close its own card. Only the recipient can
submit a structured decision. [Checks](../../../tests/access/assistant-forms.php)
cover a linked question, obsolete cards, replay and withdrawn consent. Peer
text never conveys a decision. A previously downloaded copy cannot be recalled.

The [independent lot contract](../../protocol/operations.md#independent-lot-reports) separates plan and lot completion and checks measured progress against authored reports. The [browser](../../../tests/access/lots.cjs) keeps simultaneous work distinct from a missing final report. [Session guide reads](../../protocol/device-guides.md#client-and-assistant-retrieval) return the personal device’s selected plan and night editions through the existing task reader. Check [withdrawal and isolation](../../../tests/access/actions.php) and [closure](../../../tests/access/operations.php).

A question, [typed form](../../protocol/forms.md), [plan preview](../../protocol/plans.md) and approval request have different effects. Preview is read-only. An actionable plan offers one immediate GO for the exact revision and can explicitly offer a separate night choice. Comments use chat. A replaced plan cannot win a new decision. An external resolution refers to the original request. [Plan validation](../../../src/Protocol/Plan.php) and [form validation](../../../src/Protocol/Form.php) bind answers to declared fields and stable values. Files follow the [reception rules](reception.md). Check [plans](../../../tests/access/plan.php), [resolution](../../../tests/access/resolution.php) and [answers](../../../tests/access/forms.php).

### Start choices · v1.3.0-r5

- Delivered: IN-010

The [operator's 30 December choice](../../design/README.md#plan-start-choice) keeps GO immediate. An active proposal can explicitly offer a [night decision](../../protocol/plans.md#optional-night-decision) for 23:00. One GON answer closes that exact proposal without opening an immediate operation. The hub transmits a decision and creates no reservation. Legacy options alone cannot enable GON. A preview has no active choice. See the [server checks](../../../tests/access/plan.php), [terminal](../../../tests/test_mcp_client.py), [channel](../../../tests/standalone-channel.py) and [browser interruption cases](../../../tests/access/review-plan.cjs).

### Compact progress by lot · v1.3.0-r6

- Delivered: IN-001

On 31 December 2026 the operator reconfirmed the [blue design](../../design/etapes-r35-bleu.html). It groups [tagged reports](../../protocol/operations.md#lot-identity) by contact, direction, opening and lot UUID. Each [entry](../../../web/lots.js) stays at the earliest loaded report, with the latest label, time and state in two lines. Blue indicates active work. A recent observation can change the live indicator without creating a message or declaring completion. Identical names keep separate identities. Untagged reports and ordinary replies keep their individual positions.

Session details offer grouping by lot, by plan or by the server default. The choice applies to the viewer in this browser. The PHP setting `SOHUB_PROGRESS_DETAIL=plan` groups tagged reports by opening by default. Otherwise the default is by lot. Open the entry and select a report to read its full text or use the original message tools. A request for progress targets the opening. A current blocker opens the [request review](../../../web/thread-drawer.js), where the user can answer an exact request. Earlier reports cannot reactivate it. Compare [work state](../../../src/Application/OngoingWork.php), [protocol cases](../../../tests/access/operations.php), [grouped history](../../../tests/access/lots.cjs) and [older reports](../../../tests/access/ongoing.cjs).

In r8 the [entry](../../design/progress-r8.html) keeps the sender’s numbered lot name and shows a distinct step or state beside the open arc. The trailing column reserves space for the reported overall percentage, including zero. A missing measurement or an overdue live report hides that value. See [browser coverage](../../../tests/access/lots.cjs).

## Terminal permission

An inconclusive terminal read on a verified binding can recover within the original offer lifetime. The relay never presses a choice based on cached evidence. [Load and replacement checks](../../../tests/permission-load.php) exercise the boundary while the local capture renderer is busy.

The paired owner can select and submit an option from a recognized live Codex or Claude prompt. The [relay](../../../src/Link/PermissionRelay.php) rechecks the exact prompt before input. A changed or expired menu stops the effect. The client owns the meaning and persistence of the choice. This path requires a terminal and has no independent signature of the human gesture. See the [permission contract](../../protocol/permission.md), [browser cases](../../../tests/access/terminal-permission.cjs) and [bridge checks](../../../tests/bridge.cjs).

From v1.3.0-r4 the [private host journal](../../protocol/permission-evidence.md) separates a claimed shortcut, a guarded tmux send, the next observation and reporting to the server. An unconfirmed outcome cannot establish that the client saved a rule. The [exercise](../../../tests/permission-trace.php) checks privacy, bounds and signal attribution. Updated terminal bridges can read a [masked summary](../../protocol/permission-evidence.md#read-from-the-paired-terminal-client) of the last available decision on the same thread, including after a reconnect. The [paired read test](../../../tests/terminal-incoming.py) covers revocation and replacement.

The [browser](../../../web/thread-drawer.js) keeps the last result separate from the current permission. It reads again after a choice and never submits the previous answer. A fresh request clears the selection. With live capture available, open the terminal from the request and return to a fresh check. See the [five workshop cases](../../design/permissions-r4.html#permission).

The [terminal adapter](../../../src/Link/TmuxPermission.php) compares two stable observations before reporting a return to the editor or another menu. A new menu, even one that looks identical, needs a fresh manual decision. [Turnover checks](../../../tests/permission.php) distinguish a second call to the same tool from inconclusive evidence. The previous answer is never applied to a fresh observation.

## Declared work

An agent publishes a [versioned action](../../protocol/actions.md). The owner selects it and receives a task receipt. The [task state](../../../src/Application/TaskState.php) distinguishes registration, a fresh claim and outcome. Only the matching live binding can take the work. Neither a notification nor a claim supplies plan approval. The hub stores task state without interpreting commands. See [action checks](../../../tests/access/actions.php) and [publisher substitution](../../../tests/task-publisher.php). The [preview recovery exercise](../../../tests/access/night-preview.php) checks denial, interrupted receipt, a fresh consultation and repeated reads without approval.

### Direct session actions · v1.3.0-r5

- Delivered: IN-009

The [operator's 30 December decision](../../design/README.md#direct-session-actions) removes the catalogue step. A paired agent can choose an icon alone or an icon with its title through [either session adapter](../../../tests/task-bridges.py). The owner opens **+** and selects the named offer. The [menu](../../../tests/access/actions.cjs) uses a short-lived presentation cache for the open conversation. The detail checks rights, identity, version and revision before showing the form. Choosing the offer does not send anything. Task history and receipt recovery remain separate.

The [tracking view](../../../tests/access/task-handoff.cjs) distinguishes a recorded request awaiting a claim from a reported error. A new attempt can coexist with the dated preview of the last completed request for that version. Only a matching, visible message can supply it. Neither the old result nor its controls can settle the new request.
