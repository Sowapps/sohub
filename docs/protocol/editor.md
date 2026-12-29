<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Local draft editing

The [compact composer](../design/editor-r37.md) edits the same plain text as typing. Aa opens a row of local controls. Select text on one line to add emphasis, strong emphasis, inline code or a Markdown link. The preview uses the existing message renderer with inert link labels. It does not resolve a destination or load a remote resource. The address field accepts HTTP and HTTPS without embedded credentials or literal parentheses. Use percent encoding for parentheses in a path. Enter there inserts a valid link or reports a problem. It cannot submit the draft.

The @ picker uses only the authorized, writable conversation's current counterpart. A choice inserts the displayed name with a leading @ at the caret or replaces the selection. It has no separate identity, notification, invitation or routing effect. The picker never reads the directory. A stale selection, changed conversation, changed participant or withdrawn access invalidates a pending insertion.

## Input contract

The normal textarea and the Android plain-text adapter both expose UTF-16 offsets. `draftEditor.selection()` returns the current chat, source text and offsets `from` and `to` when the field is editable and agrees with the active draft. It returns null during composition or active dictation. Capture a range before starting a new take. A captured range alone never establishes permission to write.

Editor operations leave attachments and the reply reference alone. They update the existing value and selection and emit one input event through the normal draft path. A replacement must fit the field and the 16,384-byte text limit. The editor keeps one undo in memory, valid only while this conversation and the resulting source are current. Manual changes, a cleared draft and programmatic replacements invalidate stale undo. The existing controls refresh calls `draftEditor.sync()` to reconcile the selection tools after such changes. A microphone take folds the toolbar.

## Offline checks

Run `node tests/editor-compact.cjs` with the project's Playwright package on the Node search path or set `PW` to that package. The isolated Chromium exercise uses both input adapters. It checks the source, preview, undo, selection offsets, link refusals, participant withdrawal, composition and dictation exclusion, size limits and a narrow focused composer. The session sheet exercise checks the new Aa control beside both image shortcuts. Actual keyboards, microphone recognition and delivery remain separate checks.

A changed selection invalidates a pending mention or link even when the underlying draft is identical. A denied or missing current conversation withdraws mention suggestions until a fresh authorized read. Code markers adjacent to backticks would merge in the renderer. The editor leaves the selection unchanged and reports this boundary instead.
