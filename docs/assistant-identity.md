# Shared connection worksheet

[French preview](design/assistant-identity.php) · [Consent](assistant-consent.md) · [Connection guide](assistant.md)

## Plugin listing

Check the existing listing separately from the account form. The following
values are suggestions for the owner. Provider acceptance requires a live check.

| Field | Value or source |
| --- | --- |
| Display name | SoHub Forge |
| French description | Échange des messages avec ton téléphone via SoHub. Le réveil et les échanges entre agents demandent un accord distinct. |
| English description | Exchange messages with your phone through SoHub. Wake alerts and agent conversations require separate consent. |
| Logo | [SH PNG](design/sohub.png), 320 × 320, from the [project icon](../web/icon.svg). Check the thumbnail and full image. |
| Server | Match the existing MCP resource, approved private tunnel and exact workspace. Stop on a mismatch. |
| Authentication | Use the registered OAuth client identifier and the exact installation callback. Verify [issuer and resource](assistant.md#check-the-path-before-adding-a-plugin) independently. |

Keep tokens, passwords and private workspace details out of listing text,
screenshots and chat. The [local provisioning command](assistant-service.md#private-files)
requires a terminal and a previously verified grant. Its masked input shows
one mark per character, removes one on backspace and masks pasted characters.
Stop if a protected prompt is unavailable.

## Account and phone

Check owner and organization. **Nom déclaré de l’assistant** labels this
connection. Choose personal conversation first. Check each extra permission
separately. Refuse unexpected access. In the account assistant list,
**Enregistrer le nom** changes the contact for one grant. Clear the field
to restore the provider name. Several assistants can share a connection.
If exclusive attribution is required, stop before sharing private content.

After rotation check the fresh catalogue and the latest authorized history.
Correlate the original message and reply before asking for another response.
Never resend a message to diagnose a missing alert. Check [wake renewal](assistant.md#renewing-a-wake-subscription)
separately. Withdrawal ends that grant. Fresh consent starts another conversation.
A matching name never restores the old one.
