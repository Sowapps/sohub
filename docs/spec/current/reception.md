# Receiving content

[Current scope](README.md) · [Outstanding differences](../target/reception.md)

## Original message and order

In r2 the [original delivery operation](../../protocol/batch.md) reopens a confirmed transmission after dispatch expiry or a later turn. The reader supplies the paired contact, instance and outer message ID. Only the head opens a group. The hub checks the original attempt, current binding and access to every member. A withdrawn member or lost pairing blocks the read. A quote identifies context and cannot replace the outer ID.

The [terminal reader](../../../src/Link/IncomingMessageReader.php) supports Codex and Claude. A cue can direct it to `sohub_message`. Start at page one. [Pagination](../../../src/Link/IncomingPages.php) preserves order, repeated IDs on split items, image references, negotiated quotes and typed answers on the first fragment. The terminal format carries up to five pages of 4,096 UTF-8 bytes. Restart from page one if the cursor is lost. Code embedded in a message travels as text. The [workstation channel](../../../scripts/remote/exchange.py) reopens one delivered message with its original text and any structured answer.

Check [ordered groups](../../../tests/access/batch.php), [interrupted native reads](../../../tests/terminal-incoming.py) and [remote recovery](../../../tests/workstation-exchange.py).

## Pictures and submitted files

The [agent instructions](../../agent.md) distinguish `sohub_photo` from `sohub_file`. A historical photo needs its message, image and attempt. A form upload needs the accepted answer and file reference. Workstation reads also use the outer message ID. The [form file port](../../../src/Link/FormFileReader.php) and [attachment contract](../../protocol/forms-r27.md) constrain access. Partial bytes, a mismatched digest, quoted text or a supplied path cannot prove a complete authorized transfer.

The [terminal transfer directory](../../../src/Link/TransferDirectory.php) supports a local setting per contact and defaults to `/tmp` without configuration. In r2 it covers local copies of pictures and long cues. The [local file reader](../../../src/Link/LocalPublisher.php) uses the runtime temporary directory and the [workstation reader](../../../scripts/remote/workstation.py) uses a fixed temporary directory for form files. Direct MCP text can stay in memory. Check [pictures](../../../tests/access/images.php), [form files](../../../tests/form-files-r27.py) and [local transfer](../../../tests/transfer.php).

## What the receipt establishes

A terminal cue can produce `referenced_message`. A paired reader confirming every page can produce `retrieved_message`. A partial read cannot prove retrieval. Reporting outages have a bounded checkpoint of 128 distinct IDs per receipt kind. Neither receipt proves the model understood the content or that work finished. Read access cannot reopen a reply, claim a task or repeat a decision. Compare [activity](../../protocol/activity.md), [delivery evidence](../../../src/Link/DeliveryEvidence.php) and the [recovery matrix](../../governance/acceptance.md#recovering-an-original-delivery).
