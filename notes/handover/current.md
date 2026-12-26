# Resume here · AO, 26 December 2026

Read this page and the head of the private log. Open other documents only when the task needs them.

- **Development target:** v1.2.0-r6. The separately signed Android package remains v1.2.0-r4 (414). Stable release v1.0.0. Verify with `forge.sh revision`.
- **Progress:** [v1.1](../../docs/governance/v1.1.md) has 59 implemented criteria. Operator validation remains open. [v1.2](../../docs/governance/v1.2.md) is a target only.
- **Holder:** transfer from Claude to Codex, described in [AL](AL.md). Verify the actual holder with `adp.sh --status`. The former holder stands by.
- **Daily commands:** `forge.sh sessions`, `queue`, `quota`, `health`, `backup`, and `speech.sh status` for the dictation. See [managing the service](../../scripts/dev/README.md#managing-the-running-service).
- **Protect:** every failed or indeterminate delivery, none is ever replayed. The private signing key of the [Android application](../../docs/android.md): without it no update can replace an installed one. The local branch `archive/2026-12-22-message-author-time`. The independent ADP OS session.
- **Before going back:** [return point](before-AF.md). Migrations 038 to 045 were added after it, so the earlier code needs a check against the current database.
- **Operator preferences:** short French reports, important information first, progress in percent with the finish time and the quota, one readable script instead of long commands, the fix together with the diagnosis, a new GO for each plan, and a final next step in every message. Apply the [writing guide](../../docs/governance/authoring.md) across clients.
- **Resume a plan:** the latest `local/plan-*/etat.md` holds its state and the remarks received during work.
- **Next:** Check the [release register](../../docs/governance/releases.md) and private handoff. Verify actual links separately. The [agent guide](../../docs/agent.md) covers native and fallback publication. The infrastructure supervisor stays on a separate WSL host. Follow the [outbound connector guide](../../docs/remote.md) only after confirming the gateway conditions. Keep gateway activation, the Android device trial, stable publication and a real transfer as separate decisions.
- **Evidence:** AO starts at `30b1193`. The reviewed implementation is `ec03b108`. Run `matrix.py release` on the checkpoint and verify the actual served revision before reporting it. Preserve the compatible pre-AO revision and backup. Use `forge.sh check-rollback` before considering a return.
- **Limits:** [Port tests](../../docs/architecture.md) cover substitution. Terminal tests use real clients against local model substitutes. [Inbound MCP](../../docs/channel.md) needs provider acceptance. The remote round trip uses local TLS sites and a synthetic client. [Signed approvals](../../docs/remote-approval.md) remain a design. A chat message never authorizes a protected operation.
