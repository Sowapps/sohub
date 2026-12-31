# Functional design

[Contributor guides](README.md) · [Recording a request](evolution.md#record-the-request)

Start from a person, their existing authority, the intended contact and the result they should be able to verify. Follow the [current journey](../spec/current/README.md) from entry to correlated reply. Identify the first observable difference and its owner. Check the [protocol](../protocol/README.md) for identity and delivery semantics.

State what each participant can see and do before selection, after submission, after interruption and after access changes. Distinguish evidence available to the sender from evidence held by the recipient. Describe how to recover without repeating a side effect. For instance, a receipt for a reference cannot settle a requirement to read its contents.

Write a success and a counterexample beside the [acceptance cases](../governance/acceptance.md). Name the initial state, action, expected observation and prohibited effect. Check the same outcome from a second client. Return any unresolved choice to the [target](../spec/target/README.md) with its source. Carry an affected screen into [interface design](interface.md) before implementation.

## Frame the need before choosing a solution

The supervisor and contributors on either client apply this check to changes as well as additions. Before selecting a mechanism or drawing a screen, record a short answer to each question with the affected requirement.

1. Who initiates the journey, on which device, with what authority and existing data? What must the person see or be able to do first and at the end? What is explicitly outside this request?
2. Which ordinary steps already follow from that outcome? Trace first use, repeat use, many old items, interruption, a changed identity or permission and recovery. Look for an equivalent working path elsewhere. Test the simplest route against these cases first.
3. What can safely use an existing default? Keep the routine route complete on its own. Offer advanced controls for a distinct, evidenced use. State their effect and limits. A configurable value never confers access.
4. Which answers are explicit, inferred, chosen or still unknown? Use the [source record](evolution.md#attribute-each-clause). Check available evidence before asking. If a gap changes the intended outcome, audience, authority, irreversible effect or acceptance test, ask the operator about that choice before designing the affected part. Continue independent approved work. Resolve routine choices within delegated scope and identify who made them.

For example, listing an agent at creation follows from a requirement to see it there. No separate search or confirmation is needed. Showing it as ready requires independent evidence. If two accounts could receive its first message and the intended one cannot be established, stop that delivery decision and ask. Ranking designs by implementation effort comes after outcome, safety, clarity and maintainability.

## When to involve the user

For each button, permission request, notification or manual operation in the affected journey, review existing steps alongside proposed ones. Record the decision with the journey before design or implementation. Apply the same reasoning before asking someone to act during delivery.

1. Name the person, the trigger and the concrete benefit. What would they lose if the step disappeared? Omit a step with no useful outcome.
2. Check whether the system can already obtain the result safely within the current grant and the person's preferences. Automate only a defined effect on the intended target with a verifiable result and safe recovery. Preserve required approvals, consent and meaningful choices. Never infer authority from convenience, silence or past use.
3. If the person must decide or act, specify what they can do now, why, and when to leave them alone. Suppress redundant requests when the outcome is already satisfied or pending. Respect refusals. If the state is uncertain, check the original operation first. Explain a remaining blocker only to someone who can resolve it, subject to required reporting.
4. Describe one case that needs the intervention and one that must omit it. For an automatic path show where it must stop. Keep changes outside approved scope as outstanding needs.

## Evidence for remote actions

For every remote action, including automatic ones, identify the component that can observe each claimed result. Specify the exact event, field and value or other safe observation, how it relates to the original operation and intended target, and what it proves. For example, a queue receipt proves acceptance there. To claim a setting took effect, check the effective value on the intended target at the revision produced by that operation.

Record the observed stage and time, evidence source and remaining uncertainty in the authorized private record. Use only the minimum safe correlation data. Exclude content, secrets, personal details and raw payloads. Use synthetic examples in public checks. If evidence is missing, stale or mismatched, report the last confirmed stage and the next safe check. Never claim success or repeat an uncertain effect to obtain proof.
