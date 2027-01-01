# Selecting checks by contract

On 1 January 2027 the operator required checks for observable consequences
and separate timing for [three categories](test-cost.md). The supervisor
chose a dependency graph, with explicit review of shared implementations.
Use [the classifier](../../scripts/dev/impact.py) from either client.

For each changed file outside documentation, identify which behavior
changed and why. A caller of an unchanged service exercises its own boundary.
A storage migration also requires recovery. A changed grant affects chat,
consent and their downstream transport. A draft synchronization fixture
does not by itself change the native clients. Changing unrelated terminal
behavior invalidates that justification. Version metadata alone needs
consistency checks. Never infer unchanged behavior from file names alone.

The supervisor compares the actual diff with each justification, including
changes inside shared entry points. Review every proposed exception. New
ports add their consumer edges and a positive and negative case to
[the selection checks](../../tests/test_impact.py). Assign execution work
only to isolated checkouts. Share successful logs for the same verified
inputs through the existing release journal. An interrupted or newer failed
attempt invalidates reuse. Do not copy a receipt between approvals.

The graph and path constraints check structure. The reviewer checks meaning.
A change outside the supported contracts requires its own impact analysis.
A stable publication always retains the broader release policy.
