# Receiving a message on a contact

[Protocol](README.md) · [Terminal relay](../link.md) · [Direct channel](../workstation.md)

## Negotiate

Upgrade the hub first, including migration 073. Existing contacts that do not request a policy retain their original contract. A new host opts into `deliveries.poll.v1` with `reception=CONTACT_UUID`. Check the returned `result.reception.contact_point_id` and `instance` against the pinned binding. Discard a missing, invalid or mismatched selection. Never redirect to a different contact. Old clients need updating before a preference can be enforced. The response carries no destination path or credentials.

The authoritative [policy](../../src/Protocol/ReceptionPolicy.php) defines the schema and factory defaults. For a live value use the authenticated response, never a compiled copy of a threshold. Each key is independent. A contact override wins over its device, then the server, then the factory. For an absent code key, resolve the corresponding effective text key. A server code override therefore wins over a contact text override for code only.

| Field for kind K | Meaning |
| --- | --- |
| `K_limit` | Inclusive byte limit. Use UTF-8 before JSON escaping for text and code, original bytes for binary parts. Zero accepts only empty content in the small class. |
| `K` | Requested mode at or below the limit |
| `K_large` | Requested mode above the limit |

Use `text` for prose and `code` for a whole triple backtick or tilde fenced block. A caption, each `image` and each `form_file` are independent. Changing a threshold never enlarges transport quotas. A form answer retains its typed fields and identifiers. Peer notices and permission verdicts keep their own contracts.

## Integrate a reader

1. Advertise only representations the adapter can actually produce for that part. Resolve the key by byte count. Prefer the first supported mode for `auto`. Refuse an unavailable explicit choice or `refuse`. Check the final envelope, path, authority and deadline again before publishing.
2. With `inline`, deliver bytes through the input or the explicit attachment tool. With `file`, use the receiving machine's local temporary directory. With `reference`, send an identifier retrievable by the paired reader. When opened, resolve to the first direct representation without creating another reference. Preserve reply IDs in every case.
3. For an authenticated app the same server exposes `GET /app/reception` with the current `X-SoHub-View`. Omit the query as super administrator for global settings or add `?contact_point_id=UUID` for a permitted session. The response has `defaults`, `maximum` and `levels`. Each level has `editable`, `revision` and `settings`. POST JSON to the same URL with the complete overrides of one level, for example `{"scope":"contact","expected_revision":0,"settings":{"text_limit":512,"text_large":"file"}}`. Preserve untouched overrides. To inherit all fields again send an empty settings object with the last revision. On conflict reload before deciding. Never reuse data across accounts.
4. To preview, use `sohub_reception` with `kind` and `bytes` plus the routed `contact` on a terminal. The direct channel pins its own contact. Inspect `key`, `limit`, `requested`, `supported` and `mode`. This checks the last verified policy without reading content. It cannot reserve disk space, predict quoting or guarantee a later transfer.

## Verify the evidence

A channel flush, an available identifier or a staged file proves only that step. A complete reply from a read tool can establish retrieval at that boundary. Only an observed reader acknowledgement of all inline pages can establish terminal text retrieval. No file read, human reading, model understanding or task completion follows from these facts. Keep unknown outcomes uncertain and recover the original by ID, never by resending it. See [integration tests](../../tests/access/reception.php), [adapter parity](../../tests/reception.py) and [terminal exercises](../../tests/terminal-reception.php).
