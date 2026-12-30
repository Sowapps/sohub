# Functional design

[Contributor guides](README.md) · [Recording a request](evolution.md#record-the-request)

Start from a person, their existing authority, the intended contact and the result they should be able to verify. Follow the [current journey](../spec/current/README.md) from entry to correlated reply. Identify the first observable difference and its owner. Check the [protocol](../protocol/README.md) for identity and delivery semantics.

State what each participant can see and do before selection, after submission, after interruption and after access changes. Distinguish evidence available to the sender from evidence held by the recipient. Describe how to recover without repeating a side effect. For instance, a receipt for a reference cannot settle a requirement to read its contents.

Write a success and a counterexample beside the [acceptance cases](../governance/acceptance.md). Name the initial state, action, expected observation and prohibited effect. Check the same outcome from a second client. Return any unresolved choice to the [target](../spec/target/README.md) with its source. Carry an affected screen into [interface design](interface.md) before implementation.
