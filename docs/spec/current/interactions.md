# Decisions, forms and actions

[Current scope](README.md) · [Outstanding differences](../target/interactions.md)

## Requests and reports

A question, [typed form](../../protocol/forms.md), [plan preview](../../protocol/plans.md) and approval request have different effects. Preview is read-only. An actionable plan offers one GO for the exact revision. Comments use chat. A replaced plan cannot win a new decision. An external resolution refers to the original request. [Plan validation](../../../src/Protocol/Plan.php) and [form validation](../../../src/Protocol/Form.php) bind answers to declared fields and stable values. Files follow the [reception rules](reception.md). Check [plans](../../../tests/access/plan.php), [resolution](../../../tests/access/resolution.php) and [answers](../../../tests/access/forms.php).

An [operation report](../../protocol/operations.md) carries activity and can include a stable lot ID and display name. Different lots can have identical names. Reports remain addressable in history. Live controls require current authority and an exact report. The optional identity added in r1 leaves the existing visual treatment in place. Compare [work state](../../../src/Application/OngoingWork.php) with [report tests](../../../tests/access/operations.php).

## Terminal permission

An inconclusive terminal read on a verified binding can recover within the original offer lifetime. The relay never presses a choice based on cached evidence. [Load and replacement checks](../../../tests/permission-load.php) exercise the boundary while the local capture renderer is busy.

The paired owner can select and submit an option from a recognized live Codex or Claude prompt. The [relay](../../../src/Link/PermissionRelay.php) rechecks the exact prompt before input. A changed or expired menu stops the effect. The client owns the meaning and persistence of the choice. This path requires a terminal and has no independent signature of the human gesture. See the [permission contract](../../protocol/permission.md), [browser cases](../../../tests/access/terminal-permission.cjs) and [bridge checks](../../../tests/bridge.cjs).

From v1.3.0-r4 the [private host journal](../../protocol/permission-evidence.md) separates a claimed shortcut, a guarded tmux send, the next observation and reporting to the server. An unconfirmed outcome cannot establish that the client saved a rule. The [exercise](../../../tests/permission-trace.php) checks privacy, bounds and signal attribution. Updated terminal bridges can read a [masked summary](../../protocol/permission-evidence.md#read-from-the-paired-terminal-client) of the last available decision on the same thread, including after a reconnect. The [paired read test](../../../tests/terminal-incoming.py) covers revocation and replacement.

The [browser](../../../web/thread-drawer.js) keeps the last result separate from the current permission. It reads again after a choice and never submits the previous answer. A fresh request clears the selection. With live capture available, open the terminal from the request and return to a fresh check. See the [five workshop cases](../../design/permissions-r4.html#permission).

The [terminal adapter](../../../src/Link/TmuxPermission.php) compares two stable observations before reporting a return to the editor or another menu. A new menu, even one that looks identical, needs a fresh manual decision. [Turnover checks](../../../tests/permission.php) distinguish a second call to the same tool from inconclusive evidence. The previous answer is never applied to a fresh observation.

## Declared work

An agent publishes a [versioned action](../../protocol/actions.md). The owner selects it and receives a task receipt. The [task state](../../../src/Application/TaskState.php) distinguishes registration, a fresh claim and outcome. Only the matching live binding can take the work. Neither a notification nor a claim supplies plan approval. The hub stores task state without interpreting commands. See [action checks](../../../tests/access/actions.php) and [publisher substitution](../../../tests/task-publisher.php). The [preview recovery exercise](../../../tests/access/night-preview.php) checks denial, interrupted receipt, a fresh consultation and repeated reads without approval.
