# Translation

[Contributor guides](README.md) · [Words and marks](../design/guide.md#words-and-marks)

Start with the exact visible state and the action a reader can take. Reuse an existing key only for the same meaning. Update [English](../../web/locales/en.json) and [French](../../web/locales/fr.json) together. Preserve parameter names such as `{minutes}`, positional substitutions such as `%s`, protocol values and user text. Translate the surrounding sentence as a whole.

Trace the key through the [web entry point](../../src/Http/Web.php) or [account pages](../../src/Http/AccountSite.php) and its consumer. For author-supplied forms check the [label fallback](../../web/forms.js) and [choice constraints](../../web/form-schema.js). Translated labels must still distinguish different choices.

Exercise the affected view with both language preferences, a long substituted name and an unavailable value. Check the accessible name, pending and error states, notifications if relevant, and the same underlying action. Use [the browser checks](../development.md) and a focused fixture such as [connection features](../../tests/access/connection-features.cjs). Reject a raw key, lost parameter or clipped decision.
