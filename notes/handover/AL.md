# AL · 26 December 2026 · SoHub supervision, from Claude to Codex

**Scope.** The operator asked for this handover on the morning of 26 December, once the Codex allowance had renewed. It covers the notes, the publication of this page and the change of holder. It authorizes no development, delivery or tag. The incoming holder proposes the next plan in French and waits for an explicit GO. The approval of AK ended with this handover and covers nothing any more. Until `python3 -IB scripts/dev/supervisor.py status` names Codex, Codex stays on standby. The former checkpoint is [AF](AF.md).

**Starting point.** Candidate v1.2.0-r3, revision `e7ff0e19e8abea79d6e1ccc5ee379296d05b2e94`, is on main and serves on the development host. Schema 044. The last stable release is v1.0.0. The registers [v1.1](../../docs/governance/v1.1.md) and [v1.2](../../docs/governance/v1.2.md) are fully implemented. The release suites passed on this revision. The real Codex and Claude suites passed on `30a688b`, the last change of the relay.

**Unfinished.**

1. *A grey bar flickers under the composer on a phone.* Cause measured: the turning refresh circle widens the conversation by 4 px, so Android draws a sideways scroll bar. A correction with its test is ready in the private plan folder as `barre-grise.patch`. The test fails without it and passes with it. It is neither committed nor delivered. It has had no independent review and no full pass.
2. *The address bar of the Android application.* The application already answers `/.well-known/assetlinks.json`. The sign-in of the host stands in front of it. The owner of the host infrastructure chooses the way to serve it. The operator passes the request on. See [the application](../../docs/android.md).
3. *Trials on a real phone.* The Android application has never run on one. Check installation, first screen, sharing, speech on the phone, live dictation, notifications, replies to one's own messages, forced messages and general fluidity.
4. *Stable releases.* v1.1.0 was planned on the tested revision `7398dd3` once the trials are good, with its notes and its GitHub release. That revision lacks two corrections: the grey bar, and a relay that stopped when two phone messages joined a turn during a compaction, corrected in v1.2.0-r3. Decide with the operator which revision becomes stable. v1.2.0 follows.
5. *Decisions on the [handover study](../../docs/design/handover.md).*

**Retained for the next plan.** Update a plan inside its own card. Renew the account cookie from the application alone. Clear the last list after a sign-out from the account site. Improve dictation of proper names. Keep a merged answer when its confirmation times out. Make the live client suites close every terminal they open: some stay idle on the host.

**Preserve.** Every failed or indeterminate delivery: none is ever replayed. The running links of both sessions and the independent ADP OS session. The private Android signing key: without it no update can replace an installed application. The local branch `archive/2026-12-22-message-author-time`. The private plan folders.

**Resume.** Read [the current state](current.md), then the head of the private log and `reprise.md` in the latest private plan folder. Run `python3 -IB scripts/dev/supervisor.py status`, `forge.sh revision`, `forge.sh queue` and `forge.sh quota`. A newly started client needs a new approval of its phone link. Restart `held.sh`: no guard runs at the time of writing. Sessions of Claude cannot be addressed from Codex, so a reload of the OS relay goes through the operator.

**Checks.** `bash scripts/dev/checks.sh` and `python3 -IB scripts/dev/matrix.py plan release` show what a change requires, see [repeatable checks](../../scripts/dev/README.md#repeatable-checks). `python3 -IB tests/handover.py` and `python3 -IB tests/authority.py` cover this procedure.

**Going back.** The outgoing Claude session stays open on standby. A reverse transfer needs a new plan and a new checkpoint.
