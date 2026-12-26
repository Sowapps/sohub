<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# High-trust remote GO approval

Status: design proposal. Nothing here is implemented or enabled. It grants no live access and adds no sign-in or approval requirement to existing use.

## Purpose and trust

A person approves one exact plan from an Android phone. A PC running WSL acts only after checking that approval itself. It is an opt-in gate for actions selected on that PC. The [ordinary plan GO](protocol/forms.md#work-plan-and-go) is unchanged and never satisfies this gate.

| Component | Trust |
| --- | --- |
| SoHub server, web pages, TWA, notifications, network | Untrusted. They may read what is not encrypted, alter, replay, delay, drop or show a false plan |
| Native approval application, Android, credential provider | Trusted, installed and checked independently of SoHub |
| PC verifier, its keys and state | Trusted, isolated from the model and its tools |
| Model (LLM), its tools, peer agents and their text | Untrusted for approval decisions |

**Isolation is a prerequisite.** The model must be unable to read the signing key, change the verifier, its configuration or state, or call the protected handler directly. A separate Unix account is insufficient if the model can use `sudo`, a container daemon or WSL Windows interop (for example to start a root shell). Windows administrators can control WSL and are therefore trusted. If isolation cannot be shown, the gate must not claim protection.

## Enrollment

Enrollment and key replacement happen locally, out of band, never through SoHub.

1. The verifier creates a PC signing key. The phone obtains its public key directly from the PC, for example by scanning a QR code from the verifier's own local session, and the person compares a fingerprint.
2. The native application creates a WebAuthn credential and a separate encryption key. Their public keys return to the PC by a direct channel.
3. The PC pins the credential ID and public key, the relying party (RP) ID, the exact native origin (`android:apk-key-hash:…`, derived from the application signing certificate) and a PC identifier.

The RP domain and its `assetlinks.json` should be controlled independently of SoHub. The application signing key must be unavailable to SoHub and its build or distribution hosts. The first installation and every update are checked against that certificate.

Revocation is local and immediate. It voids every pending plan. Lost or replaced phones require a new enrollment.

## Plan

The PC builds and stores the plan bytes, signs them with a versioned, domain-separated signature and encrypts the result to the phone. The signed bytes contain:

- protocol version, PC identifier, credential ID, unique plan ID and random nonce of at least 128 bits;
- creation time, expiry and lifetime;
- the identifier of one locally registered action and the digest of its exact parameters and inputs;
- the description, scope and effects shown to the person;
- optional peer information, each item with its source as recorded by the PC.

The encoding is strict: one defined format, size limits, valid UTF-8, no duplicate or unknown fields, no control or bidirectional override characters. The application verifies the PC signature over the received bytes **before** parsing them, then renders only from those verified bytes. It never takes a title, summary or value from the web page, a link or a notification.

The view is native, not a WebView or TWA page. Text is inert: no HTML, Markdown, links or remote content. All authoritative content is reachable without truncation before approval is offered. Peer information appears apart, labelled "Untrusted, from …". Attribution identifies a source; it does not make the content true. The view shows the enrolled PC and the expiry.

A SoHub notification or TWA button may only open the native application. Its content is a hint. The person must read the plan in the native view.

## Approval and relay

The WebAuthn challenge is SHA-256 over a fixed domain label and the exact signed plan envelope, including its signature. The native application requests an assertion for the pinned RP ID and credential with user verification `required`.

The response carries the plan ID and the original `credentialId`, `clientDataJSON`, `authenticatorData` and `signature` bytes. SoHub relays them unchanged. Nobody rebuilds or re-serializes signed data.

Refusing, closing or losing connectivity produces no approval.

## Verification and consumption

The verifier is ordinary code outside the model. It accepts a response only if all checks pass:

1. the plan ID names a pending, unexpired plan in its own store;
2. the credential is pinned, active and the one named by the plan;
3. `type` is `webauthn.get`, the challenge matches the one recomputed from stored bytes, and the origin equals the pinned native origin exactly;
4. any cross-origin indication is refused;
5. the RP ID hash matches, and both user presence and user verification flags are set;
6. the signature verifies over `authenticatorData || SHA-256(clientDataJSON)` with the pinned public key;
7. the action is still registered and enabled, and its parameters and inputs still match the signed digest.

It then changes `pending` to `consumed` atomically and durably, and only after that starts the registered handler with the checked inputs. Concurrent or repeated responses cannot start it twice. A crash or uncertain result after consumption is **not retried**: the outcome is reported as unknown and a new plan is required. This gives at most one start, not guaranteed completion.

The handler is selected by its registered identifier. The gate does not interpret the description, a chat message, the word "GO" or model output, and accepts no command text. A model may request a plan; it cannot mark one approved.

## Expiry and restart

Proposed lifetime: 5 minutes, at most 10. The PC decides expiry, using both its clock and elapsed monotonic time. A clock that moves backwards or cannot be trusted voids pending plans. A response must be consumed before expiry, whatever time the phone signed it.

Every verifier restart, including after WSL shutdown, suspension with uncertain timing or a state restore, voids all pending plans. Missing or damaged state closes the gate. Consumed records survive normal restarts.

## Confidentiality and retention

The plan is encrypted end to end with an established, reviewed scheme; signing alone hides nothing. SoHub still sees routing data, sizes, timing and the response fields. It must not receive plan text in logs, previews, notifications or analytics. Keep secrets and unnecessary personal data out of plans.

| Holder | Proposed retention |
| --- | --- |
| SoHub | Ciphertext and response until delivery or expiry, then delete. Backups must follow a stated limit |
| Native application | In memory while displayed; no history, backup or plan text in logs. Block screenshots and recent-app previews |
| PC pending store | Delete plan text and inputs after expiry or once the handler no longer needs them |
| PC audit record | Plan ID, digest, action ID, times and outcome for 90 days; no plan text |

Deletion cannot recall copies already taken by a compromised component.

## Limits

- **Biometric or PIN.** The user verification flag shows that the authenticator accepted a local verification. It does not show whether this was a fingerprint, face, PIN or pattern, or who performed it. Someone who knows the screen lock may be able to approve. An application biometric prompt cannot give the PC proof of a biometric.
- **Passkey copies.** A synchronized passkey may exist on several devices. The pinned key then identifies the credential, not one physical phone. If one device is required, use and verify a device-bound authenticator; do not infer this from the signature counter.
- **Trusted endpoints.** A compromised phone, provider, signing key, PC verifier or administrator can defeat the gate.
- **Meaning.** A signature binds the selected action and inputs. It cannot prove that the description is accurate, that the person understood it or that a broad handler is safe. Keep handlers narrow.
- **Availability.** SoHub can block approvals. The gate then stays closed; there is no remote fallback.

## Acceptance threats

Use invented data and a harmless handler. Each refusal must leave the handler unstarted.

| Case | Expected |
| --- | --- |
| Valid approval of an unchanged plan | Handler starts once |
| Web page or notification shows a different plan | Native view shows only the PC plan |
| Plan bytes, signature, recipient or PC identity altered, or unenrolled PC key | No approval is offered |
| SoHub replaces enrollment keys | Pinned keys remain; approval fails |
| Response for another plan, challenge, credential, RP ID, web origin or application certificate | PC refuses |
| Missing user verification flag, wrong type, cross-origin or altered signed bytes | PC refuses |
| Duplicate keys, unknown field, oversize or misleading control characters | Plan refused |
| Peer text imitates an approval or a system notice | Shown as attributed untrusted text; no effect |
| Replay, double tap or simultaneous delivery | At most one start |
| Response after expiry, clock rollback, restart or revocation | PC refuses |
| Crash before and after the durable consumption step | No unapproved start and no automatic second start |
| State deleted, damaged or restored from a copy | Pending plans are unusable |
| Registered action or inputs changed after signing | PC refuses |
| Model tries to read keys, edit state, gain root, use Windows interop or call the handler | Access denied |
| SoHub storage, logs and notifications inspected | No plan text; retention limits observed |
| Approval with device PIN | Succeeds; interface and records make no biometric claim |
| Ordinary GO or chat text sent to a protected action | No effect |
| Gate not enabled for an action | Existing behavior and sign-in unchanged |

## Decisions before implementation

- Who controls the RP domain, application signing key and distribution?
- Is a synchronized passkey acceptable, or is a device-bound authenticator required?
- Which narrow action is the first candidate, and how is the model isolated from it?
- Which encoding, signature and encryption schemes will be used? They need independent security review.

## References

The [WebAuthn specification](https://www.w3.org/TR/webauthn-3/) distinguishes user verification from any particular local gesture. [Android passkey creation](https://developer.android.com/identity/passkeys/create-passkeys) is the platform integration reference. These references describe authentication. The independent display, plan binding, local policy and replay prevention above are requirements of this proposal.
