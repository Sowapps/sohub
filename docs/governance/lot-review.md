<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Development lots outside Web Backlog

This is the common practice requested by the operator on 29 December 2026 for project leads using Codex or Claude, directly or with delegated work. Local release rights and business checks still apply. A notice about the practice never authorizes project changes. SoHub adopts this practice here. Publishing it as Forge guidance is a separate handoff.

## Decide and divide

Obtain one explicit GO for a [plan](planning.md) with outcomes, dependencies, measured estimates, expected progress and publication scope. Retain later feedback without interrupting the plan unless the operator changes its scope.

Choose as many coherent, testable lots as the outcome needs. A technical deliverable counts. Avoid a lot per small edit. Distinguish dependencies that prevent development from those that only prevent delivery. Run independent work in parallel unless a [minimum duration](planning.md#optional-minimum-duration) requires sequential lots. Then parallelize only inside the current lot.

Give each development lot one owner and one integration branch. Keep corrections on that branch. Keep delegated checkouts isolated. Analysis alone needs no branch. The lead remains responsible for the evidence and the result.

Keep `main` and `develop` permanent wherever present. Retire temporary project branches after delivery. Compare local and remote heads, check worktree ownership, verify each tip is reachable from the published revision and keep a recovery reference before removal. Preserve unmerged work and active branches. Report any exception. Confirm the final inventory.

## Check the journey

For every requirement link the original need, starting state, scenario, observable result, counterexample and evidence on the tested revision. Exercise it as it becomes available. Update design and workshop mockups before implementing a visible change.

Follow the user's next step. For example, start with the keyboard dismissed, choose Reply by gesture and by menu, type immediately, cancel, and try again with an existing draft. Verify focus, draft, quoted target, usable space, accessibility and navigation after a refresh. A rendered component alone cannot prove this journey.

## Review a branch

Include the [intervention and remote evidence review](../guides/review.md) in the first review, including existing steps on changed paths.

Apply the [shared code quality rules](../../AGENTS.md#code-quality) to the entire branch, including existing code being changed. For each principle link the finding to a path, test or design decision, or explain why it does not apply. Return REVISE for a violation. The holder rejects generic assurances even when the [coverage command](../../scripts/dev/README.md#branch-review) accepts the format.

Give an independent reviewer the original outcomes, constraints, base revision, candidate, entire diff and available results. Use the terms “review” or “relecture du code” in French.

1. The first review covers every requirement and changed file including removals. Check consumers, architecture, duplication, maintainability, performance, security, access, failure, recovery, regressions, tests, documentation and applicable migrations. Explain exclusions.
2. Return ACCEPT or REVISE with findings, evidence and limits. The lead compares the report to the actual scope and diff. Resolve every finding or document a verified rebuttal. Missing evidence or coverage requires follow-up even on ACCEPT. The [coverage check](../../scripts/dev/README.md#branch-review) supports this comparison. It cannot verify the quality or independence of a review.
3. After a complete review, follow-up may target corrections and affected consumers. Keep the prior report and identify the new revision. Repeat the full review after a structural change, new requirement or changed trust boundary. Never merge an unresolved REVISE.

## Integrate, deliver, open

Verify the integrated journey and review cross-lot risks such as shared storage or event ordering. Repeating every branch review is unnecessary. A blocked dependency holds only affected work. Deliver all authorized, accepted and unblocked changes on the Forge. Group intermediate deployments when useful. Verify the served revision, record remaining limitations and keep publication distinct from production.

Always end with an [opening](planning.md#opening-review) unless expressly waived. Analyze the next outcome from original needs, evidence gaps, or technical concerns including performance, security and maintainability. Keep delivery, implementation and the closure report outside this analysis.
