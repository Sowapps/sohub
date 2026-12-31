# Terminal captures

## Inspecting recent output · v1.3.0-r7

The [zoom study](terminal-r7.html) starts enlarged so the most recent output is immediately visible. In the app, opening the viewer keeps the fitted overview. Zooming a live frame or saved capture reveals the last line from its first column. Centering on the tap could hide both. Apply the initial position only on entry into zoom so the reader can inspect earlier lines while frames change. A second tap restores the overview. No additional request or permission is needed.

## Temporary terminal image · 1.1

[Try the interaction](capture.html). The owner wants a still picture of the running agent, on demand, even during work or a local prompt. The phone receives the image from SoHub. It has no direct access to the terminal.

Use a single secondary action inside conversation details, visible only to a supported authorized device. Keep the top bar and composer unchanged. Open a native modal with the contact name, a short status, a dark scrollable viewport, a 44 px zoom control, a download and a close action. Allow a fresh image without reopening the sheet. Use an explicit failure or expiry message and remove the previous image when refreshing. Closing clears the object URL, as does leaving the conversation, losing access or reaching the five-minute limit. A downloaded copy is outside the app's control. Preserve the user's draft and focus. Never turn a capture into a message, notification or delivery receipt.

The opt-in host renders the visible grid of one verified pane to a PNG in memory. Rendering uses a local monospace face and terminal colors. It excludes scrollback, other panes and the surrounding desktop. Cursor, font, complex glyphs and theme can differ from a physical display. Anything visible, including a draft or sensitive output, may appear. Only the original authorized device may request and retrieve the one-time image.
