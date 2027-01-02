# Web, Android and speech

## Entering a conversation

Selecting a conversation restores its draft without requesting the keyboard.
This also applies after going back and opening a notification for the current
thread. Reply still targets the editor. A silent refresh preserves an active
selection. See the [entry scenarios](../../../tests/access/steady.cjs) and
[design](../../design/entree-r15.html).

## Conversation loading

Keep the first loading row in the message area. On a manual refresh,
keep visible messages and use a small indicator at the right. A failed
read can be retried without sending or duplicating a message. The notification
destination can also be retried. A missing thread clears its visible history,
hides the composer and stops further history reads on that visit. The saved
draft stays private. A login refusal still ends access to the whole account
and clears local data. See [recovery scenarios](../../../tests/access/message-recovery.cjs).

## Reading interrupted messages

The [phone recovery view](../../design/message-recovery.md) gives pending text a bounded wait, uses the last available message and offers a retry only on a recoverable row. An expired or inaccessible message, a revoked context and a network interruption have different outcomes. A retry never sends another reply. Check [both languages](../../../tests/access/message-recovery.cjs).

## Mobile navigation and feedback · v1.3.0-r6

- Delivered: MB-005

A directory tap changes the selected view synchronously, including offline. The first read reserves a row, while an update keeps existing rows and shows progress by the heading. A failed read shows a retry suggestion and retains authorized rows. Opening an uncached attachment gives a dismissible loading sheet immediately. A completed transfer cannot reopen a dismissed sheet. See the [held-response test](../../../tests/access/responsiveness.cjs).

[Current scope](README.md) · [Outstanding differences](../target/mobile.md)

## Device directory

Use the current workspace name for the network group. Show only authorized devices and keep session links separate. During a visit keep the loaded devices in memory. In the same tab restore up to 25 names and grouping keys for the exact authorized view. Refresh the list on entry and remove withdrawn rows when the current snapshot arrives. Offline access cannot detect a new withdrawal. Never authorize a write from cached data. See [device checks](../../../tests/access/device-profile.cjs).

## Conversation directory

The Conversations tab names the exchange. A session is the running endpoint and a message is one item. Keep up to 25 active conversation rows for the exact sign-in view on this device. Read receipts refresh counts without blanking known rows. Recheck access on entry and discard withdrawn data. See [policy by view](../../design/guide.md#respond-before-the-network).

[Recent history](../../../tests/access/preload-navigation.cjs) is prepared before entry and reconciled with the latest authorized sequence. [Shortcuts](../../../tests/access/actions.cjs) are display hints for the current contact and instance. A temporary outage cannot extend their 15 second lifetime. A refusal removes them. Always read the current declaration before an action.

## Entry and return

An [alert selecting a conversation](../../design/notice-r5.html#opening) bypasses the list on first paint. Resolve the authorized contact before displaying history. A withdrawn or missing contact cannot fall back to another session with the same name.

In the [mobile composer](../../design/composer-r5.html#compact), gallery and camera remain icon shortcuts. The expanded layout adds the round formatting control after More, the timing selector when supported and full-width message and send rows. Keyboard traversal keeps the expanded controls reachable.

A [permission alert](../../protocol/alerts.md) can refer to an exact open menu. The next successful notification sweep retires the previous occurrence after a decision, timeout or replacement, including an identical next menu. The [first receipt](interactions.md#terminal-permission) remains independent.

The same web application serves desktop, mobile browser, installed PWA and the [Android package](../../android.md). The [install flow](../../../web/install.js) and [device profile](../../protocol/device-profile.md) separate installation from association. Local appearance, language, offline state and authorized recent history shape the first view. On return the application refreshes access and preserves recoverable edits within their context.

Android uses a browser provider and origin verification. Recovery distinguishes failed handoff from interrupted sharing. An uncertain share cannot be replayed automatically. Optional push, system sharing and supported image intake depend on the installed client and OS permission. Opening a notification should resolve the exact conversation. Reachable Close controls and swipe directions follow the [navigation design](../../design/navigation-r37.md).

Compare [launch fixtures](../../../tests/android-launch.py), [share handling](../../../web/share.js), [browser handoff](../../../tests/browser-handoff.cjs), [touch tests](../../../tests/access/touch.cjs), [background transfers](../../../tests/access/android-transfer.cjs) and [push recovery](../../../tests/access/push-recovery.cjs). These fixtures cannot establish actual lock-screen behavior.

## Sharing into a draft

The [Android package and web manifest](../../android.md) declare multipart document intake alongside text and pictures. The [worker](../../../web/worker.js) stores one pending offer with an owner and expiry. The [conversation chooser](../../../web/share.js) shows filenames and sizes. An explicit selection applies to one visit only. Text MIME files retain their names and bytes. A restored conversation or synchronization cannot consume the offer. Compare [launch contract](../../../tests/android-launch.py) and [phone cases](../../../tests/access/phone.cjs) with [remaining device checks](../target/mobile.md#mb-006-share-a-document-into-a-conversation).

## Dictation

[Local dictation](../../dictation.md) supports installation-hosted recognition and optional Android recognition. The app can fall back to the installation when the phone service is unavailable. The [composer](../../../web/dictation.js) tracks the insertion range, streaming results and intervening edits. Undo can cancel recognition and restore a draft. Recovery preserves text origin without draft audio. Sending clears the local undo snapshots. Silence checks cannot reliably decide what the speaker intended.

An unanswered microphone request and missing first samples have separate deadlines. After Stop a single deadline covers pending previews, both providers and retries. The [local recovery control](../../../web/voice-field.js) starts a new take. It cannot submit a form. A late permission grant releases the stream. See [interruption cases](../../../tests/access/dictate.cjs).

In the conversation, a finalized passage may offer a local spelling from the authorized project's name or the current contact. The person can keep the words, replace them or undo the replacement. The offer is tied to that text and conversation. It does not enroll a vocabulary with a provider. See [recognition and corrections](../../dictation.md#local-project-suggestions).

See [service entry](../../../src/Http/Dictation.php), [streaming tests](../../../tests/speech-live.cjs), [edit tests](../../../tests/dictation-edits.cjs) and [model checks](../../../tests/speech-model.py).

[Field dictation](../../dictation.md#speaking-into-a-field) covers text
and multiline answers, action parameters, searches and device names in
the SoHub app. Form state remains authoritative during a recording.
