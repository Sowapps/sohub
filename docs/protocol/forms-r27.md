<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Declarative questions · v1.2.0-r27

A session sends a text message with an ordered `form`. The recipient answers once with the original message ID in `in_reply_to`, a list of `answers` and the matching readable `text`. The [existing delivery, closure and retry contract](forms.md) still applies. These additions keep `messages.send.v1`, `type: "text"` and `version: 1`. Include useful fallback text for readers without these controls.

## Example

The following object is the standard input for a [question on an authorized terminal route](../agent.md#custom-response-button). For `sohub_question`, use `message` in place of `text` and include the normal routing fields. The direct channel uses the outer mobile message ID as `reply`. At the API boundary, send these two properties inside `input.content` with its type and version.

```json
{
  "text": "Choose a meeting format and add any preparation notes.",
  "form": [
    {
      "id": "mode", "label": "Meeting", "kind": "single", "required": true,
      "labels": {"en": "Meeting", "fr": "Réunion"},
      "review": true, "searchable": true,
      "blocks": [{"kind": "callout", "title": "Agenda", "text": "We will review the calendar."}],
      "choices": [
        {"value": "remote", "label": "Remote", "labels": {"en": "Remote", "fr": "À distance"}},
        {"value": "room", "label": "On site", "labels": {"en": "On site", "fr": "Sur place"}}
      ],
      "defaults": ["remote"]
    },
    {
      "id": "link", "label": "Meeting URL", "kind": "url", "required": true,
      "visible_if": {"id": "mode", "op": "eq", "value": "remote"}
    },
    {
      "id": "notes", "label": "Notes", "kind": "textarea", "required": false,
      "page": 2, "max": "400", "placeholder": "Topics to cover"
    }
  ]
}
```

With the on-site choice, the URL is hidden. Including an old URL would fail. The answer content for a French reader who left the notes blank is identical to the English one.

```json
{
  "type": "text", "version": 1,
  "answers": [{"id": "mode", "values": ["room"]}],
  "text": "Meeting: \"room\"\nNotes: (no answer)"
}
```

## Field contract

A form has 1–32 fields. Every field has a unique `id` matching `^[a-z][a-z0-9_]{0,31}$`, a nonblank `label` of up to 200 characters, a `kind` and a Boolean `required`. A question label cannot start with a prompt character `!`, `/`, `#`, `?` or `@`, including after leading spaces. Optional `labels` gives both `en` and `fr` translations. The original `label` supplies the canonical text. Help and placeholder strings allow 500 and 200 characters respectively.

Answers have 1–32 distinct field IDs. Each entry has only `id` and `values`. Values are distinct **strings**, including numbers and Boolean answers. A present field needs one value unless it accepts a set. Omit unanswered optional fields. The service validates supplied values even when a field is optional. Unknown keys are refused.

| Kind | Value and bounds |
| --- | --- |
| `text` | One line, up to 1,000 characters |
| `textarea` | Up to 4,096 characters, including line feeds and tabs |
| `email` | One address accepted by PHP email validation |
| `url` | Absolute HTTP or HTTPS URL with host, without credentials or backslashes |
| `tel` | Optional leading plus, then 3–32 digits, spaces, dots, parentheses or hyphens, including at least three digits |
| `number` | Signed decimal with 1–9 digits before the decimal point and up to six after it. No leading zeros, exponent or plus sign |
| `slider` | Same decimal format, with both bounds and at least one full increment |
| `date` | Valid Gregorian date in `YYYY-MM-DD` format with year 0001–9999 |
| `time` | Local 24-hour time `HH:MM`, from 00:00 to 23:59 |
| `boolean` | Either `"true"` or `"false"`. A required field accepts either explicit answer |
| `single` | One available choice |
| `multiple` | 1–20 distinct available choices |
| `file` | 1–4 uploaded file IDs, each a canonical lowercase UUID. A file cannot appear twice in a submission |

- `min` and `max` are inclusive strings. For text, email, URL, phone and textarea they bound character counts. The single-line ceiling is 1,000. For multiple choices and files they bound the count, up to the number of choices and the limits above. Count and length bounds are positive integers. For numbers, sliders, dates and times use the same format as the value. Single choices and Boolean fields have no bounds.
- `step` is a positive decimal string for numbers and sliders only. It starts at the minimum or zero. Numbers default to any increment, sliders to one. The service checks exact increments using millionths.
- `defaults` is a suggested list of valid strings. It never satisfies a missing answer. A filtered or hidden default cannot be submitted. Files, plan decisions and named buttons accept no defaults. File IDs require separate verification of the upload and its ownership in the delivery path.
- `options` is the original list of 2–100 unique strings of up to 100 characters. As an alternative, `choices` supplies 2–100 objects with a stable unique `value` of up to 100 characters, `label`, optional `labels` and optional `visible_if`. Each language must distinguish the choices. `searchable` is optional on either kind of choice field. Filtering the display never changes the submitted IDs.
- The numbered `page` defaults to 1. Start at 1, stay on the same page or advance by one, up to 16. Repeat the page number on later fields of the same page. Only the first field can request `review: true`. Review adds no authorization.
- From v1.2.0-r28, set `cards: true` on a single or multiple choice for a selectable card per option. Labels and answers keep their original meaning. Prefer a compact selector for a long list. The descriptive `card` block remains inert.
- An attached PDF has a separate local preview link before submission. The browser chooses the viewer. Removing the file releases the preview. Neither viewing nor removal submits the answer.
- Optional `blocks` hold 1–8 pieces of explanatory copy per field. Each includes `kind` (`markdown`, `callout`, `card` or `slide`), `text` up to 4,096 characters and an optional single-line `title` up to 200. Keep copy inert. HTML, embedded images and inline Markdown links outside HTTPS are refused. Render text safely even when the sender is trusted.
- Text is nonblank UTF-8. Lines exclude control and format characters and Unicode line and paragraph separators. Only textarea values and block bodies may also use tabs and line feeds. Keep the entire CLI question payload within 16,384 UTF-8 bytes.

## Dependencies

A rule refers to an **earlier** field. This excludes self-reference, cycles and unknown IDs. A named response button cannot supply a condition. An atom contains `id`, `op` and, except for `set`, a valid string `value` for the referenced field.

| Operator | Result |
| --- | --- |
| `set` | The field has an accepted answer |
| `eq`, `ne` | Exact string equality or inequality on a scalar answer |
| `contains` | The multiple choice answer includes that value |

Every atom is false when its source is absent, including `ne`. A rule can instead use one `all` or `any` list of 1–8 atoms, or `not` with one atom. Groups cannot nest. Negation inverts the entire atom, including the missing-source result.

```json
{"all": [{"id": "mode", "op": "eq", "value": "remote"}, {"id": "link", "op": "set"}]}
```

The service first evaluates `visible_if` and `enabled_if`. Missing rules leave the field visible and enabled. A hidden or disabled field contributes neither a value nor a line of text. Supplying an answer for it is an error. When active, the field is required if `required` is true or its `required_if` matches. A choice-level `visible_if` further restricts submitted values. The server repeats all checks against the stored declaration.

## Receipt and verification

The canonical answer uses the original labels in field order and stable submitted values as JSON strings. Multiple choices follow declaration order and files follow submitted order. An omitted active optional field reads `(no answer)`. Join lines with a single line feed and no trailing newline. The rendered text may contain up to 8,192 UTF-8 bytes, measured before encoding the enclosing message. The terminal adapter can pass a long answer through a private text file. The direct channel carries it as text.

Run the following offline checks from the checkout with the project PHP runtime and Composer autoloader available.

| Command | Evidence |
| --- | --- |
| `php tests/forms-r27.php` | All field kinds, localized choices, groups, exact decimal and date bounds, hidden answers, duplicate uploads, legacy text and the 8 KiB boundary |
| `python3 -IB tests/forms-r27.py` | Shared PHP vectors accepted or refused through terminal, CLI and direct channel builders, including schema parity |
| `python3 -IB tests/workstation-exchange.py` and `python3 -IB tests/standalone-channel.py` | Existing workstation and channel behavior with simulated delivery |
| `python3 -IB tests/test_mcp_client.py` and `python3 -IB tests/architecture.py` | Offline bridge and inward dependencies |

These checks cover declaration and rendering. Upload ownership, active authorization, expiry, database concurrency and a physical phone need their own integration evidence.
