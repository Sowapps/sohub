<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Compact composer

## Target

The [workshop](editor-r37.html#compact) shows a direct conversation before editing, the [selection tools](editor-r37.html#selection) and the [preview](editor-r37.html#preview). Keep the same plain text editor, reply, pictures, dictation and Send action. The existing folded presentation remains the default. Only an explicit Aa action reveals formatting in this revision.

## Visual system

Use the Boréal surface, ink, primary and soft colors, with the existing add, microphone and send drawings. Use typography for Aa, bold, emphasis, code and @. Give each control its own localized accessible name and a 44 px hit area. Keep one horizontally scrollable row of actions above the composer. Highlight the expanded control and the current tool. Constrain the preview to a scrollable area. On narrow screens the focused draft and Send retain their full writing width.

## Interaction rule

Tools operate on the selected source. They must preserve the selection when a control takes focus. Insert Markdown delimiters, link an explicit label to a validated web address and offer the current authorized conversation partner as plain text. Preview locally with inert links. Undo only the editor's last change while the resulting draft is still current. Never restore an earlier conversation, interrupt composition or submit from the address field. Close the tools on a conversation change.
