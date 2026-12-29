# SoHub governance and delivery

[Release plan and baseline](plan.md) · [Design and decisions](../design/README.md) · [Protocol](../protocol/README.md) · [Development setup](../development.md)

[Acceptance scenarios and criteria](acceptance.md) · [Refinements](refinements.md)

The operator owns outcomes, approval and changes of direction. The project lead owns analysis, design, sequencing, estimates, evidence and follow-through. A requirement, example or question starts analysis. Get explicit approval for the proposed intervention, including documentation. Record the approved scope privately. A design mandate ends at the reviewed proposal. Development and deployment require their own authority. GitHub publication follows the standing delegation below.

## Public repository

Follow the [shared release decisions](../../AGENTS.md#release-decisions) when selecting a candidate and checking authority to publish a stable release.

**Operator decision, 23 December 2026.** The project lead manages GitHub publication for Sowapps/sohub. Pull and push on main and project branches are authorized without advance notice. Announce intended publications in plans, including tags, releases and assets. In supervised checkouts, name each tag with its full commit in the approved plan. Check the exact revision and verify the resulting remote reference. Publishing a commit does not establish release readiness or authorize a production deployment.

Keep the [front page](../../README.md) organized by reader goal. Product and operating guides live directly under docs, interface references in design, contracts in protocol, contributor practices and delivery history in governance, and tool instructions beside the scripts. Keep raw correspondence, account setup, session records and measurements out of all public branches and release assets.

## Working references

Preserve reusable findings beside the decision or test they inform. Link the source, record what it establishes and identify what still needs verification. Distinguish operator requirements, outside examples, proposals and results reproduced in SoHub. Retain private evidence locally and publish only a description that is safe to share.

- [Approved V2 scope](v2.md) separates planned outcomes from the remaining outline.
- [Release scope and deferred work](releases.md) identifies the current target and progress baseline, retained needs, future releases and assignment criteria.
- [Changes to working practices](changes.md) records each process change, decision, superseded rule and verification.
- [Planning and reporting](planning.md) covers the operator view, scope changes, [nightly studies](planning.md#overnight-work) and acceptance during each lot.
- [Lessons](lessons.md) explain which mistakes changed the process.
- The [v1.1 register](v1.1.md) preserves the implementation count incorporated into v1.2.0. The [V1 register](v1.md) is complete and closed.
- [Development tools](../../scripts/dev/README.md) lists the available scripts and their limits.

## From request to release

1. Preserve the source in its original language with its interpretation, date, origin, status and evidence. Keep external identifiers in the source register. Resolve contradictions with the operator. Record which decisions replace earlier ones. Keep hypotheses and examples separate.
2. Compare the target to a named Git revision and local changes. Present the user journey, outcome, exclusions, risks, estimated active time and measurable change. Distinguish reviewed cases from implemented capabilities and real end-to-end acceptance. Record elapsed time and revise the forecast after each lot.
3. Within approved scope update the target first. For every interface change maintain the visual rules, components and responsive mockups **before implementation**. Record any difference between a preview and the approved release. Review the rendered result against the approved screens.
4. Assign a short-lived branch from the agreed base and one owner per bounded task. Use the project launcher for supervision. If separate sessions are commissioned, specify the revision, allowed paths, tests and stop conditions. Keep the mounted development site isolated. No external backlog is required.
5. Check the normal path and failure cases across web, API, MCP, storage, hosts and upgrades where affected. Review both callers and providers. Require an independent review of requirement, access, actual diff, tests and limitations before recommending delivery. Distinguish self-review from independent acceptance.
6. Move proven behavior into current documentation alongside the implementation, tests and operating notes. Stage reviewed paths explicitly. Record delivery, approval, merge, deployment and acceptance separately. Recheck the approved revision after conflict resolution. A failed prerequisite blocks only the affected work.

## Boundaries

Keep source, reusable specifications, reviewed design artifacts and development scripts in Git in English. Use the project author header on code and the commit message hook. Keep operator correspondence, source snapshots, session bindings, machine settings, credentials and raw evidence private under ignored local storage. Use the separate ignored sharing area only for material intended for operator review. Never edit incoming material.

Prefer reviewed project scripts for container work. The existing [test launcher](../../scripts/dev/test-docker.sh) validates the composition with `--check` and runs disposable tests with no arguments. The check cannot establish engine access. The launcher creates an isolated project and removes its test resources. It does not host a site.

Use the [read-only preflight](../../scripts/dev/check-docker.sh) to distinguish configuration, engine and image issues. Use the [Forge launcher](../../scripts/dev/forge.sh) for development lifecycle operations. Fix the project, composition, services and allowable arguments. Separate disposable tests from persistent data. Reject arbitrary Docker arguments and avoid global cleanup. Review any elevated invocation independently. A script does not confer daemon access. Keep production provisioning with the infrastructure team.

For a change of project lead, begin with the [tracked handover](../../notes/README.md) and follow the [client and holder procedure](../../scripts/dev/README.md#supervisor-handover). Keep the original approval private.
