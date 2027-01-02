# Identity and access

## AC-012 Stable discovery and live rights

- Status: approved
- Horizon: v1.3.0-r14
- Source: [Day decisions](../decisions-2027-01-02.md#feature-discovery-and-follow-up)
- Evidence: [Feature checks](../../../tests/features.php)

Verify renewal, missed events, correlated replies and device receipt
independently on the live client. Separate account actions and shared identity.

## AC-011 Optional content on a shared connection

- Status: approved
- Horizon: v1.3.0-r13
- Source: [Night decisions](../decisions-2027-01-01.md#night-review-and-carried-requests)
- Evidence: [Permission settings](../../design/assistant-content.html)

Verify separate owner choices for structured interactions and documents on
the exact shared connection. Check default refusal, independent withdrawal,
stale requests and access by a different account.

## AC-009 Provider attribution and recovery

- Status: approved
- Horizon: v1.3.0-r13
- Source: [Night decisions](../decisions-2027-01-01.md#night-review-and-carried-requests)
- Evidence: [Current behavior](../current/access.md)

Identify a specific assistant independently of a shared plugin. Verify renaming, withdrawal and a second assistant. Preserve the conversation through renewal. Prepare the existing SoHub logo and reusable form guidance. Check the listing and consent view separately. Mask each character of a password or key, including paste and deletion on terminals.

## AC-010 Independent peer choices

- Status: approved
- Horizon: v1.3.0-r13
- Source: [Night decisions](../decisions-2027-01-01.md#night-review-and-carried-requests)
- Evidence: [Current behavior](../current/access.md)

Manage several authorized peers from the phone without leaking an unrelated history. Verify migration, handover, cross-organization denial and withdrawal during use.

[Outstanding differences](README.md) · [Current behavior](../current/access.md)

## AC-001 External caller compatibility

- Status: verification
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenarios 1–9 and D18, V1 follow-up
- Evidence: [identity.md](../../protocol/identity.md)

Verify each intended live assistant, external relay and connected application against discovery, consent, identity metadata, registration and revocation. Include a second organization and withdrawal during use. Local protocol fixtures cannot establish compatibility of every provider.

## AC-002 Sharing a contact across organizations

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenario 20, D60 and earlier V2 outline
- Evidence: [sharing.php](../../../tests/access/sharing.php)

Specify the permitted subset of a contact, check both organizations and deny an out-of-scope send after either withdrawal. Separate OAuth consent per organization remains binding. The original delivery milestone and sharing mechanism remain unconfirmed.

## AC-003 Identity packaging and participation

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D36, D55 and D60
- Evidence: [access.md](../../protocol/access.md)

Reconcile proposed identity hosting and administration page reuse, personal-token policy equivalence to an assistant, invitation links and optional mail transport against actual callers. The later consent decision settles organization scope only. A second factor per terminal gesture was declined in D15.

## AC-004 New-device warning

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S6
- Evidence: [devices.php](../../../tests/access/devices.php)

Consider notifying the account holder on first use of a new device. Define what qualifies as new and avoid false alarms on a reconnect.

## AC-005 Optional biometric sign-in

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenario 34, original V4
- Evidence: [android.md](../../android.md)

Assess opt-in biometric user verification, fallback and refusal on an unsupported handset. Do not infer consent from installing the wrapper.

## AC-006 Personal assistant without a running workstation

- Status: retained
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#personal-assistants)
- Evidence: [Registered assistant limits](../../protocol/identity.md)

Check the [new account sections](../../design/compte-r14.html) with the
owner's actual grants and handset after deployment. The issuer still
cannot prove an individual assistant identity.

Qualify a personal assistant as an identifiable, revocable contact, starting with the proposed ChatGPT integration. Repeat the same cases with another provider. Separate discovery, dialogue, wake, project visibility, agent contact and service use. Each can succeed or fail independently. Keep [AC-001](#ac-001-external-caller-compatibility) open until live evidence exists.

**Supervisor qualification sequence.** Use a disposable project and one explicitly selected test contact. On a phone with the workstation off, check that only authorized capabilities, availability and observation time are visible. Verify an outgoing message, request recovery after a lost response, actual receipt, correlated reply, authorized paged history and access in a later turn. Keep a durable inbox if history cannot show pending deliveries. A receipt, history read and action completion prove different things. Do not retry an uncertain effect blindly.

Try reading project state, contacting one authorized agent and requesting a service health check. Next, with a separate bounded grant, change one disposable value, verify the result independently and restore it. Refuse an unrelated contact, real project write, second organization or ungranted operation. Withdraw access mid-session and verify that reads, sends, renewals and events stop. Initial test grants and the eventual set of services remain to be decided.

Resolve the actor, represented person, client and organization from verified authority. Determine whether the provider can distinguish one assistant from another using the same account. If it cannot, disclose that boundary and withhold individual authority. A name or free text cannot establish identity. An agent message cannot authorize a plan.

## AC-008 Private assistant connection

- Status: approved
- Horizon: v1.3.0-r12
- Source: [1 January decision](../decisions-2027-01-01.md#private-assistant) and [durable connection](../decisions-2027-01-01.md#durable-connection)
- Evidence: [MCP access](../current/access.md#calling-an-operation) and [provider qualification](#ac-007-provider-connection-and-wake-experiment)

Check the [r12 recovery path](../current/conversation.md#sending-and-replying)
on the original phone and the separate agent option after explicit approval.
A retired offer must never transfer prior permission. A repeatable live test
from an agent needs a granted dialogue and a subscription on that stream.

For [r11 wake](../decisions-2027-01-01.md#event-delivery-on-an-existing-connection)
on the r10 connection, retain the two isolated provider configurations.
After the [first live reply](../current/access.md#optional-assistant-wake),
verify a further unattended receipt after the observed first renewal. Confirm natural browser
expiry and explicit revocation separately, without revoking a live user's
access for a test. Another live provider requires separate approval.

Verify service recovery without retyping the key, safe rotation and cost
enforcement. Keep the existing registration usable for personal consent
from either browser after a test peer leaves. Guide the operator from
the last proved stage without exposing credentials or replaying effects.

Qualify a private connection, organization-specific consent and renewal,
two isolated conversations, recovery after interruption, notification,
authorized read and answer, immediate withdrawal and stage-specific
diagnosis. Exercise with synthetic data before the phone trial. Validate
actual assistant identity independently of the connection label. Record
the boundary if the provider shares an installation across assistants.
Leave unrelated service authority, other providers and public hosting out.
Confirm the [dedicated consent](../current/access.md#identity-and-consent)
with the actual provider and test both peer choices on the phone.
Confirm the phone's authenticated receipt separately from the reply
and check recovery when it was unavailable at the time of the reply.
Repeat [withdrawal](../current/access.md#assistant-withdrawal) on the connected provider and phone.

Record each outcome in the [workstation-off trial](../../assistant.md#phone-trial-with-the-workstation-off).
The isolated phone identity and test agent do not establish which plugins
a particular assistant can access in a live workspace.

## AC-007 Provider connection and wake experiment

- Status: proposed
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#personal-assistants)
- Evidence: [Current operations](../../../src/Protocol/Operation.php) · [tool filtering](../../../src/Http/Mcp/Tools.php)

External proposal for AC-006, subject to qualification. Verify support, terms and provider documentation at test time. Record endpoint revision, tested client, configuration steps without secrets and the observed limit of each capability.

- **Connection.** Compare a private plugin with remote MCP over Streamable HTTP and an approved private transport if needed. Inspect machine discovery, protected resource and issuer metadata, unauthenticated challenge and insufficient scope responses. An HTML login redirect fails this test. Preserve the human portal. Do not expose a route or depend on an interactive cookie or extra Basic challenge for provider discovery.
- **Consent.** Test an explicitly registered callback, authorization code with S256, MCP scope, resource and audience, organization consent, rotation and withdrawal. Reject callback changes. Evaluate alternative client registration only where required. Keep credentials under the integration's control, outside prompts, tool arguments and files supplied to the model. Browser sign-in cannot prove persistent background authorization.
- **Tools.** Compare existing versioned device, contact and message operations with separate rights for discovery, history, receipt, sending and subscription. Check parent, author, timestamps, state, cursors and request correlation. Specify input and result schemas, structured results with readable text, truthful read-only hints and denial cases. Reuse the registry. Never simulate a terminal or extend registered-session peer powers implicitly.
- **Wake.** Test actual provider support for discovery, subscription, renewal and removal of a message-created event. Restrict it to the authorized organization, recipient and dialogue. Send minimal references and fetch content under fresh authorization. Validate callback destinations, reject redirects and private targets, protect signing material and verify signed notifications. Check stable event identity across retries, reordered delivery, duplicate suppression, cursor recovery, restart, expiry and self-reply loops. Show an actual awakened turn and authorized read, separately from webhook acceptance.
- **Fallback.** If the provider cannot wake, qualify a scheduled inbox check only with explicit scheduling authority. Report its delay. No permanent process, inbound socket, token store in assistant memory or autonomous wake is presumed.
