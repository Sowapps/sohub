<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Personal device reports

The browser sends a complete observation to `POST /app/device-profile` on opening a signed-in device, when notification permission, push settings or display mode change, and on a return to the foreground or reconnection. Identical recent foreground reports are skipped. The page never waits for the report. An unavailable observation leaves the previous server receipt dated as before.

The browser supplies its active view, never a device ID. The server requires the same origin, an active web or phone source, a direct person, permission to list devices, and the grant on that person's source device. The [closed declaration](../../src/Protocol/DeviceProfile.php) rejects unknown fields. Each device has one replaceable report, removed on revocation, including during account erasure. Reports leave the revision used to withdraw access unchanged.

The existing `devices.list.v1` operation in the web client, HTTP API and MCP may include `profile` for each already visible personal device. Organization access and personal devices without a report omit it. The field extends no grant. Treat all client declarations as untrusted display information. They confer no authority.

| Field | Observation |
| --- | --- |
| `client` | Android launch, standalone display, or browser. |
| `system`, `model` | Optional OS family and, when reported by the Android launcher, Android major release and model. |
| `apk_version` | Optional package version from the Android launch fragment. Only a launch attributed to the SoHub application can introduce these values. They survive navigation to settings in the same tab and view. A previous local speech key does not identify a launch. |
| `web_version` | Release of the loaded web client. It may differ from both an installed package and the server after an upgrade. |
| `capabilities` | Available browser APIs for microphone input, sharing and web push. No hardware test or permission request. |
| `notifications` | Browser permission, unavailable API or unknown reading. |
| `push_registered` | Whether the server had a push registration for the reporting context when the report arrived. This does not establish actual reception. |
| `synced_at` | Server time of the report in UTC. It says nothing about message delivery or current connectivity. |

Omitted measurements are unknown. No user agent, hardware identifier, endpoint, credential, contact name or message content belongs in a report. The personal download retains its existing device inventory fields.

Run `php tests/device-profile.php` for substitution and refusal. With the project test environment, run `php tests/run.php` for storage and API/MCP parity, `php tests/access.php` for removal and the `device-profile` browser case for a narrow screen. Run `node tests/device-profile.cjs` with the project Playwright module in `PW` for simulated Android introductions, a normal browser link and a permission change in flight. These tests do not establish the behavior of a physical phone.
