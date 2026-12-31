# Web, Android and speech

[Outstanding differences](README.md) · [Current behavior](../current/mobile.md)

## MB-001 Installed Android and browser acceptance

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r19–r37, physical checks
- Evidence: [acceptance.md](../../governance/acceptance.md)

Compare the installed app, PWA and browser on the operator's handset and a recent second device. Measure cold launch, browser handoff, first paint and usable conversation separately. Reproduce the dark gap or repeated mark. Verify the installed version, offline or evicted state, update during an edit, zoom (start an enlarged terminal capture at the bottom left), heading, touch navigation, Back, Close, scroll and intentional reply position. Include genuine keyboard image input on both devices, sharing and external browser preferences.

## MB-002 Background delivery and visible alerts

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r29–r37, mobile continuity
- Evidence: [alerts.md](../../protocol/alerts.md)

Check a locked handset and closed app through the actual provider, including lost subscription, permission denial, offline photos, network switch, process restart, ordered return and no duplicate send. Verify sound, priority, session title, icon visibility, withdrawal and exact opening among same-name sessions in foreground, background and cold start. Review the optional event marker separately.

The operator reported a detour through the session list on 30 December 2026. Verify the [direct transition](../current/mobile.md#entry-and-return) on a real handset. Measure time to first useful message on warm and cold launch. Check a different open conversation, offline wake and access withdrawn while asleep. Never expose cached content from another account.

## MB-003 Speech quality and correction

- Status: retained
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r30–r37, reproducible echo issue
- Evidence: [dictation.md](../../dictation.md)

Compare the [compact and immersive study](../../design/voice-r5.html#full) on a phone before deciding whether to implement a second mode. Recover deliberate endings masked by echo. Compare each provider on real French substitutions, quiet endings, silence, unwanted trailing English and deliberate bilingual speech. Exercise delayed edits, erase, partial dictated comments and default streaming on future surfaces. Assess recognition of mixed or corrected dictated ranges without retaining audio by default. Keep live handset quality distinct from reference recordings.

## MB-004 Wider native capabilities

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenarios 33–34 and mobile wrapper review
- Evidence: [device-profile.md](../../protocol/device-profile.md)

Reconcile the early Android wrapper with the wider mobile milestone. Assess other platforms, optional device information and remote actions such as opening an app with explicit local permission. Refuse undeclared actions. Biometric access remains separately tracked in AC-005.

## MB-005 Share a document into a conversation

- Status: retained
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#documents)
- Evidence: [Current Android and web declarations](../current/reception.md#pictures-and-submitted-files)

From another app, share a local document, recognize SoHub by its icon, choose an authorized conversation and review the intended file there. Check the [general intake rules](services.md#sv-009-general-document-intake) from a cold start and an existing conversation. Supervisor proposal: keep the file in the chosen draft until explicit send. Preserve existing draft text. A last-used destination never authorizes delivery.

Verify the result on a supported recent Android version and the operator's device. Test an unreadable or expired source, a changed account, permission withdrawal, interrupted return, cancellation and repeated intent. Never leak a pending share to another person or duplicate an uncertain send. Several documents for one conversation and one document for several destinations are different choices. Multi-destination delivery remains open. Direct destination shortcuts and other Android integrations are options for later study.
