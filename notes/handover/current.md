# Resume here · AN, 26 December 2026

Read this page and the head of the private log. Open other documents only when the task needs them.

- **Development target:** v1.2.0-r5. The separately signed Android package remains v1.2.0-r4 (414). Stable release v1.0.0. Verify with `forge.sh revision`.
- **Progress:** [v1.1](../../docs/governance/v1.1.md) has 59 implemented criteria. Operator validation remains open. [v1.2](../../docs/governance/v1.2.md) is a target only.
- **Holder:** transfer from Claude to Codex, described in [AL](AL.md). Verify the actual holder with `adp.sh --status`. The former holder stands by.
- **Daily commands:** `forge.sh sessions`, `queue`, `quota`, `health`, `backup`, and `speech.sh status` for the dictation. See [managing the service](../../scripts/dev/README.md#managing-the-running-service).
- **Protect:** every failed or indeterminate delivery, none is ever replayed. The private signing key of the [Android application](../../docs/android.md): without it no update can replace an installed one. The local branch `archive/2026-12-22-message-author-time`. The independent ADP OS session.
- **Before going back:** [return point](before-AF.md). Migrations 038 to 045 were added after it, so the earlier code needs a check against the current database.
- **Operator preferences:** short French reports, important information first, progress in percent with the finish time and the quota, one readable script instead of long commands, the fix together with the diagnosis, a new GO for each plan.
- **Resume a plan:** the latest `local/plan-*/etat.md` holds its state and the remarks received during work.
- **Next:** Check the [release register](../../docs/governance/releases.md) and private handoff. Verify actual links separately. The [agent guide](../../docs/agent.md) covers native and fallback publication. The infrastructure supervisor requires its own endpoint. Retain the Android device trials, publication decision and real transfer as separate decisions.
