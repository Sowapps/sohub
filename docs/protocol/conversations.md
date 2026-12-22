# Conversation design review

**Candidate extension for operator review.** The accepted principles in the [core contract](README.md) are unchanged. The examples below are proposals. No operation is enabled by this document.

## Compatibility findings

At revision `3acf464`, [Operation](../../src/Protocol/Operation.php) exposes five ordinary operations and three host operations. [DeliveryContract](../../src/Protocol/DeliveryContract.php) dispatches only version 1 plain text. A device, contact point, session instance, message and delivery each have distinct identities. Each intended write has one request UUID across retries. A read needs no durable intent. Compare intent within the caller's scope, rejecting a conflict even when the target name is unchanged.

| Pressure on the existing contract | Proposed boundary and counterexample |
| --- | --- |
| The earlier answer example adds `expected_revision` to a closed text request | Use a separate conditional answer operation. A normal “yes” remains ordinary text even under an open question. |
| Text replies accept only a direct point or a reply reference. History and receipts accept one delivery at most | Keep this contract intact. Negotiate a separate operation or major and corresponding reader profile for groups or new payload shapes. An old consumer must never see a truncated group as one successful delivery. |
| Available history identifies the peer and direction. A group can have multiple authors | Resolve authors from authenticated identities. Keep author separate from the chosen delivery point and any represented person. A nickname, terminal label or channel cannot attribute a message. |
| A reader can encounter a form, attachment or incompatible action | Keep mandatory decisions visible as unavailable on unsupported clients. Supply an equivalent text representation only when explicitly declared safe. Never infer an answer from a text fallback. |
| Host acknowledgements allow deferral, transmission, failure and uncertainty | A host cannot invent a read receipt. A correlated reply proves receipt. A later client-specific read event needs its own authorized contract. |
| A live view can miss events or sort by device time | Reconcile server IDs and revisions in server order. On a gap or stale cursor reread authorized history. Never resubmit the composer while refreshing. |
| A new client exposes richer activity | Extend the contact declaration and optional presentation metadata. Unknown activity falls back to availability with an observation time. No default capability or write permission follows. |

## One conversation

A conversation groups authorized exchanges. Participant, direction, time, content, reply reference and evidence determine the shared view. People, agents and services use the same timeline. The sender selects a destination on the first write. Replies reference the original message and derive their route on the server. An authorized conversation may span multiple views. The [current store](../../src/Infrastructure/DirectMessages.php) routes replies to the exact source point and scopes history to that point. A new point cannot continue the conversation by sharing a name or account. Decide whether to retain a verified device binding or authorize a person-level view before promising continuity across new tabs. No redirection to a replacement agent.

Four separate decisions keep this model extensible.

1. The operation and major identify the effect. The registered input and result contracts determine the data shape. The content type and version identify the permitted representation.
2. A persistent message, a typed question and an authorized resource reference can have timeline entries. Presence, transient activity and delivery progress update the relevant header or entry. A terminal stream or raw tool log has no automatic path into chat.
3. Display detail is local to the reader within authorized content. Proposed views include authored exchanges, optional published progress and explicitly identified conclusions. A conclusion-only option requires an explicit source classification. Show which categories a client can provide. Never hide open requests, uncertain submissions or access loss behind a detail filter. No private reasoning is requested.
4. A point can report reachability and separately advertise an activity with an observation time. A person may be composing, an agent may be working or waiting for input. A stale report becomes unknown. Aggregate a person's visible points only within the organization. A stale “idle” label cannot enable a terminal write.

## Typed form example

The example uses the aliases from [exchange profiles](exchanges.md). Both phone and PC render a local control for each supported declaration. The proposed question content below is immutable per question revision.

```json
{
  "type": "form",
  "version": 1,
  "title": "Prepare the preview",
  "fields": [
    {"id":"language","type":"choice","label":"Language","required":true,"options":[{"id":"en","label":"English"},{"id":"fr","label":"French"}]},
    {"id":"pages","type":"integer","label":"Pages","required":true,"min":1,"max":10}
  ]
}
```

A proposed `questions.answer.v1` body uses stable IDs, including when labels have been translated. The server loads the original declaration, checks the right to answer, revision, deadline and typed values, then commits the answer and closure together.

```json
{
  "request_id":"answer_8",
  "expires_at":"2030-01-01T10:25:00Z",
  "expected_revision":2,
  "input":{"in_reply_to":"msg_95","content":{"type":"form_answer","version":1,"values":{"language":"fr","pages":3}}}
}
```

Return a linked answer receipt and the closed question revision to an authorized caller. Reusing the same request after a lost response retrieves the receipt. A different concurrent answer conflicts. Unknown fields, duplicate IDs, undeclared choices, an integer encoded as text and out-of-range values fail before any effect. Bound field count, choices, lengths and total size before release. No remote scripts, arbitrary markup, password fields or local permission prompts. Sensitive account flows stay in their own trusted interface.

## Initial delivery proof

Select a registered point, write plain text once and retain the receipt. Match the host, link generation, instance and exact tmux binding. The local input owner must serialize the final check with literal submission, retain origin outside the text and prevent injection into commands or permissions. A screen snapshot, delay or lock among remote workers cannot exclude an invisible draft or a racing local keystroke. Require independent evidence for each client.

Test an interrupted write, busy client, hidden draft, permission dialog, simultaneous local input, restarted server with reused pane ID and withdrawn grant. Before any possible submission, defer on ambiguity. After a possible effect, reconcile an unknown result without retrying. Ended or revoked bindings cannot receive the message. An authorized correlated reply must return to the phone exactly once in the displayed history.

Start with Codex in a disposable tmux session, then repeat against Claude Code. Other clients can advertise a subset. Neither a different native interface nor a pull mailbox silently substitutes for the requested tmux path. If the owner cannot provide atomic input, report the failed requirement and submit alternatives for a separate decision.
