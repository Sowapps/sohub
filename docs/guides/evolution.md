# Maintaining specifications

[Contributor guides](README.md) · [Product map](../spec/README.md) · [Shared rule](../../AGENTS.md#specification-maintenance)

## Recover a decision

1. From a clean checkout identify the revision and read the [checkpoint](../../notes/handover/current.md), [release register](../governance/releases.md) and [source inventory](../specification-sources.md). Match the actor, scope and date. Follow the domain to its contract, implementation, callers and acceptance check.
2. Reproduce the smallest observable example and its refusal in an authorized environment. Label anything unobserved, such as a physical phone result, with the missing proof and next check. A test file proves what it exercises only after a recorded run.
3. Compare the original scenario with later decisions and verified behavior. Preserve both sides of any unresolved conflict. Trace [private evidence](../governance/planning.md#decision-evidence) locally. Keep a safe summary of the need, decision maker's role, date, rationale, evidence and limits in Git. Missing approval evidence cannot be reconstructed from code.

## Record the request

Record each formulation immediately, including suggestions without a date. Outside authorized file scope, retain it in the conversation for the next authorized record. During approved work record it privately under the [plan rules](../../AGENTS.md#plans-and-process-changes). Reconcile all such records before closing. A restatement can add provenance to an existing need. Distinguish an alternative or conflicting requirement explicitly.

For an outstanding difference, use a second-level heading like `## ABC-001 Resume one transfer` in the relevant [target](../spec/target/README.md) file. Choose an unused, stable ID with 2–12 uppercase letters, a hyphen and at least three digits. Add four single-line bullets, each once.

| Field syntax | Meaning |
| --- | --- |
| `- Status: proposed` | Select one [defined status](../spec/target/README.md) from the evidence. Keep a suggested mechanism distinct from the need. |
| `- Horizon: unassigned` | Use an evidenced release such as `v1.3.0-r3`, a stated `short-term`, `medium-term` or `long-term` horizon, an explicitly deferred `later` or `unassigned`. |
| `- Source: …` | Link a public decision or safe dated summary. Attribute an idea to its source. |
| `- Evidence: …` | Link a check or current observation and explain the remaining uncertainty. |

Use simple inline, repository-relative Markdown links for both references. State the observable change, limit and next check. The [release register](../governance/releases.md) owns assignment and progress. Link the entry there, including work awaiting assignment. Preserve satisfied requests in the current record with their source. A change of status alone cannot approve work.

## Attribute each clause

Split mixed sources at each change of authority. For each distinct outcome keep a safe dated source, the deciding role, scope, status, horizon, evidence, and any unresolved question alongside its [target](../spec/target/README.md) or linked decision. Preserve the exact reference privately. Use these distinctions even if one person supplied the whole document.

| Origin | What the next contributor can rely on |
| --- | --- |
| Explicit operator decision | The stated outcome and limits, including exclusions. Separate examples from commitments. |
| Supervisor interpretation | The inference, its basis and what would disprove it. Keep uncertainty visible. |
| Supervisor decision | The choice, reason, authority delegated and scope. Record the alternative it replaces, if any. |
| External proposal | The suggested method and evidence still needed. Forwarding it grants no approval. |
| Observation | The revision, scenario and exact result. A successful example cannot decide intent. |

Use the [dated intake](../spec/decisions-2026-12-31.md) for a worked example. When a later decision settles only part of a clause, keep the rest open with its original provenance. On handover a reader must be able to recover the goal, the unresolved choice and the next check from Git alone.

## Deliver or replace

- **Partial delivery.** Add only the verified subset, version, limits and checks to [current](../spec/current/README.md). Retain the ID in target with its remaining difference and a link to the subset. For example, if a device retrieves a file but no actual use was observed, keep proof of use open.
- **Complete delivery.** Once every clause is evidenced, move its ID to a standalone `- Delivered: ABC-001` line under the current behavior. Preserve the source and release delta. Remove the corresponding target block and adjust inbound links. Preserve delivered IDs in the dated account of earlier behavior if a later revision changes it.
- **Replacement or withdrawal.** Check the authority, date and scope of the decision against the earlier one. Preserve the original need and reason in [history](../spec/history.md) with the disposition and successor links. Leave unrelated clauses open. A contradictory sketch with no deciding authority leaves the affected change pending clarification.
- **Rule change.** Follow the [writing guide](../governance/authoring.md) and [practice log](../governance/changes.md). Update the rule, affected guides, both clients' entry points as needed, checks and counterexample together. Compare independent readers against identical cases. Record any missing enforcement.

## Adopt a proposal

When an operator adopts a proposal, preserve a dated summary and its reason in [history](../spec/history.md). Include a standalone line like `- Decision: ABC-001 [Scope](../specification-sources.md)` using the original ID and the precise public reference. The comparison checks for that trace when a proposal or a successor becomes approved or delivered. Verify its substance privately, including any intermediate changes of status. A trace alone never authorizes development.

## Divide a domain

When two areas now change independently, name each owner and separate their observable outcomes. Move whole entries with their IDs. If a single need itself splits, account for every clause through the replacement record, including undelivered parts. Use distinct successor IDs. Keep shared rules in one place. Update the product map, current and target indexes, inbound links, evidence, guides and release references. Remove an empty target page and its links when it has no outstanding difference. Keep the current domain discoverable.

Run the [lot audit](../../scripts/dev/README.md#specification-audit) and trace one old identifier to its new home. Compare every introduced or removed clause with the original request. A working link alone cannot establish that its meaning survived.
