# Evidence for the product specification

For the next intake see the [31 December source register](spec/decisions-2026-12-31.md). It distinguishes later decisions from proposals and keeps their horizons separate.

This is a reconciliation of the operator's 20–22 December 2026 design and the decisions through 30 December. It preserves the conclusions needed to change the product without access to the private intake, correspondence, local logs or installation. Read the [release register](governance/releases.md) for shipment history. An old milestone name does not identify a current product version.

## Original needs and subsequent decisions

| Original concern | Durable direction and evidence | Boundary |
| --- | --- | --- |
| Access from a phone across machines, agent input and output | Start with one private conversation, one paired recipient and correlated replies. Follow the [runner](agent.md), [batch rules](protocol/batch.md) and [workstation](workstation.md). | The terminal bridge and a direct channel have different capabilities. Neither an available terminal nor a working tool list proves that a recipient read a message. |
| A distributable product for multiple uses | Preserve self-hosting and hosted operation as design constraints. See [installation](install.md) and [access](protocol/access.md). | The licence and commercial model remain separate decisions. A development instance does not prove hosted tenant operations. |
| Extensible protocol and adapters | Keep operation identity, version and typed input distinct from payload representation. Check [architecture](architecture.md), [contracts](protocol/README.md) and [dependency tests](../tests/architecture.py). | No fixed product workflow in the common transport. A module or future use case is not enabled just because it fits the protocol. |
| Accounts and privacy | Apply the per-organization consent decision, superseding uncertainty about multi-organization consent. Check [identity](protocol/identity.md) and [personal data](protocol/personal-data.md). | No cross-organization delegation on the strength of a name, device or common account. |
| Actions, folders and groups | Keep declarations, authorization, delivery cardinality and execution separate. See [actions](protocol/actions.md), [launch cases](protocol/launch-cases.md) and [acceptance](governance/acceptance.md). | A contact's command list is not arbitrary shell access. A plan or example cannot supply a missing authorization. |
| Files, reusable imports and publishing | Keep attachment retrieval distinct from the original proposal for reusable imports, structure discovery, filtering, sorting, aggregation, paged queries, extraction and retention. See [form files](protocol/forms.md#reading-a-submitted-file). | A working attachment is no evidence of a shared site, video playback or an analytical file service. |
| Mobile and speech | Browser access, the [Android package](android.md) and [local transcription](dictation.md) have since shipped. The early entries under retained work describe their origin. | Check device-specific field observations independently. A passing browser fixture cannot certify a locked phone. |
| Reliability and evidence | Retain a scenario and a counterexample for each requirement, including outage, changes of binding, revocation and concurrent replies. See [delivery evidence](protocol/activity.md) and [review](governance/lot-review.md). | A recovered reference, complete byte transfer and native processing are separate observations. |

The initial design contained seven suggestions and a register of 61 decisions with different origins. Unconfirmed items, examples, estimates and hypotheses do not become requirements with age. Use the subsequent explicit decision for the same scope where it exists. Record unresolved interpretations separately. Do not copy private source material or rely on another project's temporary ticket numbers.

## Reception

On 30 December the operator required a configurable representation per receiving contact, with inherited defaults editable from the application and help for both agents and application authors. Text thresholds also apply to source code unless explicitly overridden. No different limit is justified merely by the code classification. A mixed message can have distinct representations for its parts. Keep the receiver's local path private. No mode or file creation alone proves consumption.

At the v1.3.0-r2 baseline (0f1d95a380), the terminal's [transfer directory](../src/Link/TransferDirectory.php) applied to photos and long file cues, while the [local file reader](../src/Link/LocalPublisher.php) used the runtime temporary directory and the [workstation](../scripts/remote/workstation.py) used a fixed temporary directory for form files. Direct MCP text could avoid disk. This discrepancy motivates the next contract. Inspect the checked-out specification before inferring present support. Stream and repository delivery remain examples for evaluating future extensions.

## Shared practices

On 30 December the operator requested near-term design of voluntary network rule subscriptions. A device should be able to adopt a selected set of reusable guides suggested through SoHub. For example, project leads could share plan presentation without adopting night scheduling, commands or actions. The [device settings contract](protocol/device-guides.md) covers selection, version changes and conflicts. A suggested subscription grants no installation authority or task approval.

## Gateway availability

On 30 December 2026 the operator reported a failed page load during a deployment. The Forge gateway can remain available while the application switches releases or the database changes. Preserve the requested screen and distinguish a current update from an unexpected interruption. [Design](design/maintenance-r5.html#update).

## Revising a decision

A 30 December operator decision requires two separate specifications and a repository that survives loss of all session context. Preserve the smallest independently testable outstanding difference. Put reusable conclusions, migration constraints and unresolved choices in version control. Keep raw correspondence, account identifiers, installation data and execution proofs private. If a design stops fitting the need, document what failed, the replacement, affected consumers and verification. Keep the earlier decision traceable through the recorded history. A design change still needs the applicable approval.
