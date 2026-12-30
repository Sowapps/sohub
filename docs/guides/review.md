# Review and delivery

[Contributor guides](README.md) · [Branch review](../governance/lot-review.md#review-a-branch) · [Approved outcomes](../governance/planning.md#approved-outcomes)

At each lot boundary compare the starting revision with the proposed tree. Run the [specification audit](../../scripts/dev/README.md#specification-audit). For every affected path explain its effect on a current behavior, target entry, contract, design rule, installation step or check. Record a reason privately when behavior is unchanged. Trace new requests independently of the diff. Follow each changed ID from the source through success, refusal and remaining uncertainty.

Review the five [code quality principles](../../AGENTS.md#code-quality) across the entire diff. Challenge a simpler alternative. Verify independent findings and corrected failures with the holder before integration. Keep the [acceptance ledger](../../scripts/dev/README.md#acceptance-ledger) private. A missing handset check stays visible even if a browser test passes.

At delivery repeat the integrated checks against the plan base. Update [release scope](../governance/releases.md), version rationale, upgrade order, affected guides and checkpoint together. Separate implemented changes, acceptance gaps and deferred work. Verify the exact published revision and applicable artifacts within authority. Follow the [release decisions](../../AGENTS.md#release-decisions) and [opening review](../governance/planning.md#opening-review).
