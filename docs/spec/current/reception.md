# Receiving content

[Current scope](README.md) · [Outstanding differences](../target/reception.md)

## Original message and order

Since r2 the [original delivery operation](../../protocol/batch.md) reopens a confirmed transmission after dispatch expiry or a later turn. The reader supplies the paired contact, instance and outer message ID. Only the head opens a group. The hub checks the original attempt, current binding and access to every member. A withdrawn member or lost pairing blocks the read. A quote identifies context and cannot replace the outer ID.

The [terminal reader](../../../src/Link/IncomingMessageReader.php) supports Codex and Claude. A cue can direct it to `sohub_message`. Start at page one. [Pagination](../../../src/Link/IncomingPages.php) preserves order, repeated IDs on split items, image references, negotiated quotes and typed answers on the first fragment. The terminal format carries up to five pages of 4,096 UTF-8 bytes. Restart from page one if the cursor is lost. Code embedded in a message travels as text. The [workstation channel](../../../scripts/remote/exchange.py) reopens one delivered message with its original text and any structured answer.

Check [ordered groups](../../../tests/access/batch.php), [interrupted native reads](../../../tests/terminal-incoming.py) and [remote recovery](../../../tests/workstation-exchange.py).

## Pictures and submitted files

The [composer](conversation.md) has image shortcuts and a [document picker](../../design/documents-r8.html). In r8 the [document contract](../../protocol/chat-documents.md) accepts opaque bytes regardless of name extension or MIME type. The name and size stay visible in the draft and history. A rejected selection preserves existing items. The [form picker](../../../web/form-files.js) still accepts JPEG, PNG, WebP, plain text and PDF. Its treatment of Markdown depends on the declared type. See [document intake](../target/services.md#sv-011-general-document-intake) for remaining work.

The [Android manifest](../../../android/app/src/main/AndroidManifest.xml) declares single shares of plain text or images and multiple shares of images. The [web share target](../../../web/manifest.webmanifest) accepts text, titles, URLs and image files. [Draft handling](../../../web/share.js) joins the share to a chosen conversation. Sharing text content does not prove that a file with a text media type arrives with its name and bytes.

The [agent instructions](../../agent.md) distinguish `sohub_photo` from `sohub_file`. A historical photo needs its message, image and attempt. A form upload needs the accepted answer and file reference. Workstation reads also use the outer message ID. The [form file port](../../../src/Link/FormFileReader.php) and [attachment contract](../../protocol/forms-r27.md) constrain access. Partial bytes, a mismatched digest, quoted text or a supplied path cannot prove a complete authorized transfer.

## Contact reception in v1.3.0-r3

- Delivered: RX-001
- Delivered: RX-002

The [reception decision](../../specification-sources.md#reception) applies to paired terminal readers and the direct workstation channel that negotiate the [contract](../../protocol/reception.md). A whole fenced source block has a separate class and inherits the effective text threshold until overridden. Each part uses an inclusive byte limit. A forced method that the reader cannot provide is refused. A typed answer keeps its structure. Quoted prose cannot change a code classification.

Authorized users can edit server, device and contact overrides independently, inspect the source and restore inheritance in the [settings panel](../../design/reception-r3.html). The effective choice travels on a bound poll. Use `sohub_reception` for a dry run. Existing readers without negotiation keep their prior behavior. See [settings checks](../../../tests/access/reception.php), [browser](../../../tests/access/reception-ui.cjs) and [cross-adapter cases](../../../tests/reception.py).

One local destination per contact covers temporary text, photos and form files within each adapter. See the [terminal](../../link.md#terminal-transfer-directory) and [workstation](../../workstation.md) instructions. The server cannot select a path. Explicit inline reads may avoid disk. Files expire locally and a crash can leave private copies. Check [pictures](../../../tests/access/images.php), [form files](../../../tests/form-files-r27.py) and [local transfer](../../../tests/transfer.php).

## What the receipt establishes

A terminal cue can produce `referenced_message`. A paired reader confirming every page can produce `retrieved_message`. A partial read cannot prove retrieval. Reporting outages have a bounded checkpoint of 128 distinct IDs per receipt kind. Neither receipt proves the model understood the content or that work finished. Read access cannot reopen a reply, claim a task or repeat a decision. Compare [activity](../../protocol/activity.md), [delivery evidence](../../../src/Link/DeliveryEvidence.php) and the [recovery matrix](../../governance/acceptance.md#recovering-an-original-delivery).
