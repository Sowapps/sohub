# Development

[Contributor guides](README.md) · [Development setup](../development.md) · [Architecture](../architecture.md)

Identify the decision owner, port, adapters and callers before editing. Follow one request through validation, access checks, state transition, delivery and correlated reply. Look for an existing policy before adding logic to a client. Compare affected contracts with [version and capability rules](../protocol/README.md#version-and-capability-rules).

Exercise the common behavior through each affected adapter. For a new connector use the [substitution checks](../architecture.md#add-a-connector). Test refusal before an unauthorized effect, then retry after an interruption with the original identity. For message references use the [recovery matrix](../governance/acceptance.md#recovering-an-original-delivery).

Run the smallest relevant [repeatable checks](../../scripts/dev/README.md#repeatable-checks) as behavior changes. Record the observed result with the revision. Reconcile contracts, affected [configuration](configuration.md), installation order and the [specification delta](evolution.md#deliver-or-replace) before [review](review.md).
