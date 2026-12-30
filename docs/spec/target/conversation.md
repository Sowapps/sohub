# Conversations and delivery

[Outstanding differences](README.md) · [Current behavior](../current/conversation.md)

## CV-001 Groups and notification routing

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D23, scenarios 18, 21 and 22
- Evidence: [alerts.md](../../protocol/alerts.md)

Deliver to everyone or one eligible member according to the action. Count a person once across devices. Prove ordering, contention, expiry, failure visibility and the original target of handing all 1,000 contacts to the notification services in under 60 seconds without error. Verify that a local answer during an outage reconciles once without another decision.

## CV-002 Active contact and mail fallback

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D16 and D54
- Evidence: [push.php](../../../tests/access/push.php)

Review proposed active-device selection, fallback to multiple apps and email delay independently from group membership and atomic claim. The original two-minute activity window, 30-minute delay and ordering rules need confirmation.

## CV-003 Urgency levels

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S1
- Evidence: [alerts.md](../../protocol/alerts.md)

Compare urgent broadcast and different mail escalation times with CV-002. Neither the two priority classes nor the proposed five- and sixty-minute delays are agreed.

## CV-004 Backfill and local draft sharing

- Status: proposed
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · 23 December, conversation continuity and plan D
- Evidence: [continuity.md](../../protocol/continuity.md)

Revisit full transcript backfill only if recent history and catch-up prove insufficient. Independently assess owner-approved transfer of local editor drafts when a client exposes them. Check denied consent and a busy writer.

## CV-005 Relative links and shared folders

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · 30 December, r38 follow-up
- Evidence: [launches.md](../../protocol/launches.md)

On an explicitly authorized installation compare [read-only viewing](../../design/viewer-r5.html#message) with the actual shared folder and handset. Confirm the local mapping, a revoked folder, a target outside the allowed root and return to the original message after a redraw. The [controlled checks](../current/hosts.md#authorized-folders) cannot establish a real installation. Assess this evidence before any decision on editing.

## CV-006 Sustained conversation recovery

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r26 and r32–r38 follow-up
- Evidence: [wake-queue.cjs](../../../tests/access/wake-queue.cjs)

Exercise prolonged load, multiple windows, interrupted uploads, alert catch-up, sign-in loss and version changes during edits. Preserve ordered queued replies and quoted context after a forced series or network return. Investigate uncertain submissions separately from missing replies.

The operator's r5 [notification journey](../../design/notice-r5.html) needs a handset check. Record the first visible frame from a cold start and an existing conversation against a large directory. Check an interrupted lookup, withdrawal, identical names and a second tap before the first answer. A delivery receipt alone cannot establish what appeared.

## CV-007 Editor and reader refinements

- Status: retained
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r31–r34 and r38
- Evidence: [guide.md](../../design/guide.md)

Review loading indicators and attachment boundaries. Compare a three-state lightning outline, visible emoji categories, reaction controls and source labels. Assess client-specific filter choices without prescribing them. Keep code editing, slash commands, file references and a separate emoji shortcut outside the current editor scope.
