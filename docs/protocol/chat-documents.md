# Chat documents

The r8 composer offers a file picker under Add for a writable managed contact advertising `send.device.v1`. Gallery and camera still use the photo path. The file picker accepts any nonempty file up to 8 MiB as opaque bytes, regardless of type or extension. No preview, extraction, execution or scanning is implied. A [form file](forms-r27.md) follows its narrower media policy and cannot substitute for a chat upload.

## Sender

1. Generate a UUID for each original. Keep the name as UTF-8 metadata (1–200 bytes, no paths, controls, line separators, empty names or dot entries). Use the same ID across retries. A name is never a key.
2. Use the existing authenticated form file upload path with `X-SoHub-Document: 1` and `X-SoHub-Media: application/octet-stream`. Supply the target, original size, percent-encoded name, SHA-256 digest and byte offset. Send at most 1 MiB per chunk. Resume at the returned offset. The server verifies the complete digest and stores raw bytes under a random private identifier. The shared organization allocation is 1,024 entries and 256 MiB.
3. Attach `content.documents`, an ordered array of objects with `id`, `name` and integer `size` in bytes. At most four unique attachments across documents and pictures. Use a text caption or the localized document label. A reply still identifies one parent. Referencing an incomplete upload, changing its name or size or mixing upload purposes fails the entire transaction. Replay the original request unchanged to reconcile an uncertain receipt.

## Receiving

An upgraded server advertises `documents: true` on each poll offer. A relay echoes this flag in the dispatch input when supported. An older relay can complete earlier text but cannot reserve a document or skip past it. Upgrade the relay to resume before message expiry.

A session fetches a file by ID on the existing authenticated file endpoint with `X-SoHub-Answer` set to the exact member message ID. The server checks its current binding, sender rights, original reference and file lifetime. A resumed suffix also requires the recorded digest. Deliver as an attachment, with MIME sniffing disabled. Bind for 24 hours from acceptance or until earlier withdrawal. The message receipt proves neither a download nor a human reading.

See [contract](../../src/Protocol/Document.php), [storage](../../src/Infrastructure/FormFiles.php), [browser journey](../../tests/access/chat-documents.cjs) and [authority and replay cases](../../tests/access/documents.php).
