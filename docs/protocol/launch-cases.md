<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Distributed launch scenarios

[Proposal and limits](launches.md) · [Existing exchanges](exchanges.md#stress-the-model-without-expanding-the-release)

These are design checks for a future release. The current executable checks at the end establish the compatibility boundary only. No distributed launcher is enabled.

Assume two authorized hosts, North and South, both offering the same versioned inspection. West is outside the organization. Two eligible hosts belong to the review group. The reviewer has read access, the responder has permission to send and answer, and the build application can request an inspection with those participants.

| Scenario | Expected observation | Change one fact |
| --- | --- | --- |
| A person starts a foreground agent on North from a phone. | The host confirms the run. The phone can join its offered terminal with separate permission. | North is offline. Show that fact immediately. South cannot receive this request. |
| An application requests one background inspection from the review group. | It gets a receipt. The reviewer sees the new link, question and outcome on the phone without sending a first message. | A requested participant has lost access. Refuse before launch. No partial audience or leaked history. |
| Another agent requests one worker in the network. | Resolve the active organization's eligible group. Show the real initiator. One authorized host can claim. | The agent has only peer messaging rights. No start, delegation or human decision. |
| A group action declares delivery to all. | The independent group action can track each recipient under its own contract. | Using that offer for a single launch is incompatible. Do not silently drop members or broadcast. |
| A named group changes after preview. | A new preview can include the changed audience. | Reject the old revision. A member added after acceptance cannot claim the old request. |
| Two machines offer profiles with similar names. | Match the reviewed contract and pinned local revisions. | An incompatible version, replaced folder or changed execution account cannot take over by name. |
| The first eligible machine misses its offer. | While still unclaimed, a later offer can be made to the other eligible machine. | The first reply arrives late. Reject it even if the second host has not started yet. |
| The claim succeeds, then the connection drops. | Restore the single tracking record by original request reference. Reconcile with the winner. | The host may have started. No second grant to start, no fallback to another host and no automatic restart. |
| A phone and a program retry a request. | An equivalent retry in its original actor and source scope finds the same receipt. A different principal cannot read it using the key. | Within that scope a changed target, lifetime or participant list conflicts. Do not reuse the intent. |
| The reviewer opens a question and the responder answers. | Read-only controls remain unavailable. A verified directed reply from the responder advances the same task once. | A send-only participant cannot read the prior transcript. A second answer or an expired question has no effect. |
| A read grant is revoked during a run. | Future reads, notifications, downloads and open feeds stop for that person. | A known task ID, saved link or a fresh browser tab cannot recover the withdrawn access. |
| An MCP caller asks for a long background task. | Return tracking before the first result. Reconnect from an authorized client. A compatible alternate adapter produces the same authorized state. | An MCP-only offer lacks terminal access. Refuse a required terminal, even when the host happens to run tmux. |
| The viewer leaves a foreground terminal. | The same live instance can be rejoined after continuity is checked. | A replacement with the same label does not inherit messages addressed to the old instance. |
| An inspection finishes. | One-off work remains inspectable for the allowed retention period. Retained work can accept a new task until its declared end. | Expiry of a participant grant prevents a new request even when the run persists. |
| An authorized operator stops a permanent worker. | Stop the desired service and reconcile the existing run. Mark it stopped only on confirmation. | A restart racing the stop cannot restore the withdrawn desired state. An uncertain stop stays visible. |
| The host is replaced while a launch waits. | New discovery requires a fresh host and folder identity. | Recovery of an old host or restoration of rights cannot replay an expired or refused launch. |

## Reasoning about races

Consider the 40,320 possible orders of eight events for a single request. North claims, the offer moves to South, South claims, North attempts a start, South attempts a start, a receipt is lost, the mandate is withdrawn and the admission window expires. Treat a start before a claim as refused. A lost receipt changes no rights. Withdrawal or expiry prevents any later start.

A design walkthrough with independent host locks allowed both starts in 64 orders. One example is a North claim, a lost reply, a new South offer and claim, then both starts before withdrawal or expiry. When the claim and change of offer compete against the same request revision, all orders allow at most one start. In this model, a claim closes selection for both hosts and a changed offer makes the previous claim stale. This is a check of the selection rule only. Persistence, crash recovery and independent machines still need implementation evidence.

## Compatibility evidence required for implementation

1. Replay the [existing folder checks](../../tests/access/folders.php) and the [isolated wrapper checks](../../tests/folder-agents.py). A second user, a stale observation, changed privileges and a running terminal must still refuse a launch.
2. Keep the [session action schema](../../src/Protocol/ActionContract.php) closed. Verify one ordinary execution and reject proposed group, connection, participant or lifetime fields on its current major. An old registry cannot accept the proposed operation.
3. Exercise the table through two transports and two independent host stores with controlled time, including lost acknowledgements, process loss, revocation and concurrent claims. Replace a host adapter and a connection adapter independently. Verify exactly one winning authorization. Verify external effects separately.
4. Demonstrate the application-to-phone example on an authorized installation with a real device and two hosts. Distinguish notification, task access, reply and terminal access in the acceptance evidence.
