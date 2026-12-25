# After v1.1.0-r1 · planning input, 25 December 2026

The operator requested a proposal. AF covers handover alone. The following candidate v1.1.0-r2 outcomes need their own approval. Maintain the [release register](../../docs/governance/releases.md). Include the development host delivery, a reviewed main publication and no stable tag in the proposal. Before implementation assign permanent scenarios and measurable acceptance criteria, including negative cases. Review the [visual system](../../docs/design/system.md) and publish interactive web mockups first.

| Origin and need | Acceptance direction |
| --- | --- |
| Operator missed a low quota warning and cannot see available capacity | Show provider, authorized account scope, remaining windows, renewal, freshness and available reset credits when known. Distinguish stale, unavailable and zero. Never combine providers or infer consumption by session. |
| Proposed warning policy, thresholds still open | Evaluate monitoring independent of a running agent. Test 20%, 10%, 5% and 1% remaining, deduplication across shared sessions, renewal and notification consent. Never purchase or redeem implicitly. |
| Operator wants the toast close timer visible | Progress ring around the close control aligned to the six-second timeout and any pause. Test early close, focus, another message and reduced motion. |
| Operator dislikes the warning triangle beside the name | Compare a circular sync indicator on refresh with distinguishable idle, updating, delayed, offline and failed states. Preserve access to details and independent agent activity. Avoid flicker on fast success. |
| Operator requested a smaller top inset | Try 8 px above mobile session sheet content. Check rounded corners, scroll, keyboard, small screens and other sheets. |
| Operator observed interruption selector flicker and redundant updates | Investigate repeated option writes in web/preferences.js. Unchanged data should produce no DOM churn or business change event. Preserve native focus and scroll. Real changes and revocations must still apply. Verify on Android separately. |

Outstanding reliability work from AE includes missed toasts after repeated preview failures, cached preview key failure, reconnection after sleep, full reload, ordered delivery with images, a separate intermittent single sign-out failure and simultaneous capture or lost-response behavior. Retain the physical notification, installation, sharing and terminal download checks. Review the existing [deferred work](../../docs/governance/releases.md) including wrapper and local transcription before assigning later releases. Keep new suggestions distinct from confirmed requirements.
