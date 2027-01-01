<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Sowapps guides on personal devices

In **Settings → Devices**, open **Sowapps guides** on a named personal device. The owner can recommend one module at a time to another device. On that device, open the same settings to read the offer and decide. Any module can also be chosen locally without a recommendation. The [catalog](../../src/Application/SowappsGuides.php) contains plan presentation, optional night commands, documentation and PHP in English and French. Each is independent. No guide runs, installs files, schedules work, changes permissions or authorizes a plan.

## Decisions

Use `GET /app/guides?device_id=UUID` with the signed-in web or phone session and matching `X-SoHub-View`. The source and destination must be active personal devices of that person in the same organization, each within the current device grant. The direct caller needs `devices.list.v1`. Administrators have no override. A delegated or represented identity cannot change choices.

The result gives `device_id`, `current` (the source matches the destination) and `items`. For each module, read the offered `version` and bilingual `text`, the current `active_version` or null, and `active_text` for a different retained edition. The last `decision` and `decision_version` are null initially. The independent module `revision` starts at zero. Offer only the returned `actions`.

Send a same-origin JSON POST to that URL with the same view. This example adopts an edition on the recipient after one recommendation.

```json
{"module":"plans","decision":"adopt","version":2,"expected_revision":1}
```

| Decision | Who | Recorded effect |
| --- | --- | --- |
| `recommend` | Owner on another device | Offer that edition once. Leave the active version unchanged. |
| `adopt` | Recipient | Select that edition, including an explicit update or reconsideration. |
| `decline` | Recipient | Dismiss that edition. Keep any earlier adoption. |
| `withdraw` | Recipient | End the active selection and dismiss the current offer. |

Every write names the **offered** version, including withdrawal. A declined or withdrawn edition cannot be recommended again. A new edition is a separate choice. Append a new version to the catalog when the text changes and keep all selected editions available. Never infer policy precedence from the version.

Check the returned device, module, decision, decision version, active version and incremented revision. A stale revision, replaced offer or unavailable transition returns 409. Invalid fields return 400, an unauthorized decision returns 403 and an unavailable device returns 404. After a conflict or lost response, read again before another choice. Device revocation clears selections.

## Client and assistant retrieval

On a paired Codex or Claude terminal, check the [current route](../agent.md#session-tools) and the loaded schema. Call `sohub_tasks` with that exact `contact` and `guides: true` alone. Direct session MCP uses `sohub_1_tasks_list_v1` with `guides: true`. The hub resolves the personal host device from the current session binding. On a shared host no personal guide is returned. The reply contains empty actions and items and a `guides` list limited to adopted `plans` and `night` editions. The authorizing phone cannot select a different device for this read. Check policy locally before applying any guidance. A missing selector on an older client, or the standalone reply-only channel, gives no access through this path.

Use the existing authorized [device list](README.md) through HTTP `GET /api/v1/devices.list.v1` or the MCP tool `sohub_1_devices_list_v1`. Match the requested device ID, paging when needed. The optional `guides` array contains only adopted modules. For each, the integer `version` identifies the retained edition of `module`. Read `text.en` or `text.fr` as plain reference material. Use only a current authorized response. An absent selection, inaccessible device or unavailable read provides no guidance. Withdrawal stops subsequent retrieval. It cannot recall previous copies or establish what a client actually used.

## Upgrade and verification

Apply migration 076 before switching services. Existing devices start with no choices. The device revision and memberships remain unchanged. An older migration checker rejects the newer schema. Recover with a compatible forward fix and preserve withdrawals.

Run `php tests/device-guides.php` for [policy substitution](../../tests/device-guides.php). With the isolated test environment, run `php tests/access.php --guides` for [storage, caller isolation and HTTP reads](../../tests/access/guides.php). The [device-guides browser case](../../tests/access/device-guides.cjs) exercises both languages, narrow screens and an interrupted decision. These checks do not prove physical device use.
