# Development

[Contributor guides](README.md) · [Development setup](../development.md) · [Architecture](../architecture.md)

Identify the decision owner, port, adapters and callers before editing. Follow one request through validation, access checks, state transition, delivery and correlated reply. Look for an existing policy before adding logic to a client. Compare affected contracts with [version and capability rules](../protocol/README.md#version-and-capability-rules).

Implement the [decision to involve the user](functional.md#when-to-involve-the-user) in its policy owner. Check existing callers too. Map each adapter's [remote observations](functional.md#evidence-for-remote-actions) to the stages it can prove. Test a matching result and a missing or unrelated one, including what the trace exposes and whether a prompt or effect occurs.

Exercise the common behavior through each affected adapter. For a new connector use the [substitution checks](../architecture.md#add-a-connector). Test refusal before an unauthorized effect, then retry after an interruption with the original identity. For message references use the [recovery matrix](../governance/acceptance.md#recovering-an-original-delivery).

Run the smallest relevant [repeatable checks](../../scripts/dev/README.md#repeatable-checks) as behavior changes. Record the observed result with the revision. Reconcile contracts, affected [configuration](configuration.md), installation order and the [specification delta](evolution.md#deliver-or-replace) before [review](review.md).
