# Web, Android and speech

[Outstanding differences](README.md) · [Current behavior](../current/mobile.md)

## MB-001 Installed Android and browser acceptance

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r19–r37, physical checks
- Evidence: [acceptance.md](../../governance/acceptance.md)

[During delivery](../decisions-2027-01-02.md#during-delivery) the operator asked for
no automatic focus on conversation entry. Verify a cold open, notification,
return and switch without the keyboard. An explicit Reply still targets the editor.

The [entry mockup](../../design/entree-r15.html) and its
[design rules](../../design/system.md#conversation-entry-and-loading) define both
corrections before development.

Loading: every read ends with content, a retryable error or withdrawn access.

- A first read shows a local row. A refresh keeps known messages and shows a
  discrete right-aligned indicator.
- A failure stops the indicator and offers Retry. Quiet polls do not restart it.
- Retry runs one read at a time and never duplicates a message or a send.
- A refused read (403 or 404) removes the thread content, ends draft restoration
  and offers the conversation list. The saved draft is neither shown nor erased.
- A notification lookup that fails offers Retry instead of loading forever.

At narrow phone widths, verify the [compact blocker](../../design/lots-r14.html#hold)
on an untagged report. Keep the reason, the state icon and the action visible
when the label wraps. Allow enlarged text to grow without clipping. This is a
candidate correction following the blocked-status size check.

Compare the installed app, PWA and browser on the operator's handset and a recent second device. Measure cold launch, browser handoff, first paint and usable conversation separately. Reproduce the dark gap or repeated mark. Verify the installed version, offline or evicted state, update during an edit, zoom (start an enlarged terminal capture at the bottom left), heading, touch navigation, Back, Close, scroll and intentional reply position. Include genuine keyboard image input on both devices, sharing and external browser preferences.

## MB-002 Background delivery and visible alerts

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r29–r37, mobile continuity
- Evidence: [alerts.md](../../protocol/alerts.md)

Check a locked handset and closed app through the actual provider, including lost subscription, permission denial, offline photos, network switch, process restart, ordered return and no duplicate send. Verify sound, priority, session title, icon visibility, withdrawal and exact opening among same-name sessions in foreground, background and cold start. Review the optional event marker separately.

The operator reported a detour through the session list on 30 December 2026. Verify the [direct transition](../current/mobile.md#entry-and-return) on a real handset. Measure time to first useful message on warm and cold launch. Check a different open conversation, offline wake and access withdrawn while asleep. Never expose cached content from another account.

## MB-003 Speech quality and correction

See [r15 decisions](../mobile-decisions-r15.md) for the approved recovery and suggestion cases. Keep these open until verified with each provider.

The operator asked on 1 January for a vocabulary of project names, short
forms and very short explanations. Assess scoped vocabulary support in each
recognizer before changing the transcript. Compare homophones, out-of-project
terms, edited text, latency and false substitutions. Avoid sending a private
project list to an unapproved provider. This is a study, implementation pending.

- Status: retained
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r30–r37, reproducible echo issue
- Evidence: [dictation.md](../../dictation.md)

Measure silent failures from capture through the readiness probe and
recognizer. Keep the editor usable with a bounded wait, indicate the actual
cause locally and offer recovery without overwriting corrections. Check
the case where an overloaded host misses health deadlines even while an
individual phrase succeeds.

Verify [field voice](../../design/micro-r14.html) with the actual mobile keyboard and both recognition providers. Keep account-origin fields separate until a dedicated authenticated speech route is designed.

Compare the [compact and immersive study](../../design/voice-r5.html#full) on a phone before deciding whether to implement a second mode. Recover deliberate endings masked by echo. Compare each provider on real French substitutions, quiet endings, silence, unwanted trailing English and deliberate bilingual speech. Exercise delayed edits, erase, partial dictated comments and default streaming on future surfaces. Assess recognition of mixed or corrected dictated ranges without retaining audio by default. Keep live handset quality distinct from reference recordings.

## MB-004 Wider native capabilities

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenarios 33–34 and mobile wrapper review
- Evidence: [device-profile.md](../../protocol/device-profile.md)

Reconcile the early Android wrapper with the wider mobile milestone. Assess other platforms, optional device information and remote actions such as opening an app with explicit local permission. Refuse undeclared actions. Biometric access remains separately tracked in AC-005.

## MB-006 Share a document into a conversation

- Status: verification
- Horizon: v1.3.0
- Source: [31 December 2026](../decisions-2026-12-31.md#documents)
- Evidence: [Sharing into a draft](../current/mobile.md#sharing-into-a-draft)

Check coexistence of pre-r8 foreground tabs with a newer outbox and draft before claiming automatic recovery across a downgrade. Older pages can treat an abandoned document as an image. Until isolated, finish pending sends and refresh old tabs before sharing documents. The r8 worker slot guard covers background takeover separately.

From another app, confirm that SoHub appears with its icon and hands the correct streams to the [conversation chooser](../../android.md). Check the [general intake rules](services.md#sv-011-general-document-intake) from a cold start and an existing conversation. Verify the selected authorized draft, original filenames, bytes, preserved text and explicit send. A last-used destination never authorizes delivery.

Verify the result on a supported recent Android version and the operator's device. Test an unreadable or expired source, a changed account, permission withdrawal, interrupted return, cancellation and repeated intent. Never leak a pending share to another person or duplicate an uncertain send. Several documents for one conversation and one document for several destinations are different choices. Multi-destination delivery remains open. Direct destination shortcuts and other Android integrations are options for later study.
