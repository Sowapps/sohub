<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Offline signed approval fixture

**The gate stays disabled.** This experiment exercises part of the [remote approval design](remote-approval.md) with invented data. Its only result is a test verdict. There is no handler, live session, network request, change to ordinary GO or connection to the application.

Run from the repository root with PHP CLI on Linux, sodium, pcntl and Unix socket pairs.

```sh
php -d sys_temp_dir=tests/approval tests/approval/offline.php
```

[The fixture](../tests/approval/Fixture.php) creates two ephemeral Ed25519 key pairs for each run. The PC signs a domain label and fixed-order JSON. The simulated phone checks the signature before decoding, rejects noncanonical or misleading input and binds its assertion to the exact envelope, including the PC signature. The challenge is the base64url encoding of SHA-256 over a second label and that envelope.

[The verifier](../scripts/approval/Verifier.php) receives public keys and an envelope from local state. The response cannot supply them. It checks the plan and credential IDs, assertion type, challenge, exact synthetic Android origin, cross-origin indicator, relying party hash, presence and verification flags. It verifies the credential signature over the original authenticator bytes followed by SHA-256 of the received client JSON. This deliberately narrow profile accepts one client encoding, flags 0x05, a four-byte counter and no extensions. It does not infer a device identity or biometric from those fields.

The pending record checks the envelope digest and evaluates local authority, the enabled fixture action, exact input digest, wall time and elapsed time under exclusive access. An invalid assertion leaves the pending record available. Expiry or loss of local authority retires it. [The test](../tests/approval/offline.php) covers successful use, replay and refusals including a second signed plan with the same ID. [Two processes](../tests/approval/Concurrent.php) also reach consumption together. Each opens the same temporary file independently. Exactly one appends a success marker under a lock. The file holds only a digest and marker.

## Limits

Keys, pins, time readings and credential flags are simulated. No Android device, user gesture, native display, real WebAuthn provider, enrollment or isolation boundary was tested. The fixture shares one host and has no encryption or relay. It uses a fixed five-minute lifetime and catches observations before creation or beyond expiry. It has no continuous rollback detection, restart handling, crash durability, recovery or audit retention. A successful test cannot authorize an operation or demonstrate readiness for live use.
