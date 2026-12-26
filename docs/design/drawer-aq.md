# Conversation drawer

[Workshop](drawer-aq.html) · [Media](drawer-aq.html#media) · [Search](drawer-aq.html#search)

## Target

An operator reading a conversation wants to find a question or attachment without loading the complete thread. The right panel belongs to that conversation. Opening it does not mark its results as read. Closing it returns to the same position. Choosing a row opens the original message in context. Approval and replies stay on the original card.

## Visual system

Use one 44 px side-panel icon before refresh. Open a white modal panel from the right, up to 420 px wide, leaving a narrow dimmed strip on small phones. Use the orange top rule, a conversation title, close button and full-width search field. Search spans messages in the current thread. Clearing the query restores the selected section. Use two equal controls with a selected underline for Interactions and Media. The results list alone scrolls. Avoid motion when reduced motion is requested.

The first interaction doubles as the direct jump to the latest, even after a decision. Show its date and state with text, using amber for waiting, green for answered and neutral for closed. A photo tile shows a thumbnail, date and source action. Only supported, authorized message attachments appear. No temporary terminal captures are re-created.

## Scenarios

The [media variant](drawer-media-aq.html#media) includes screen pictures retained on this device. Mark them as local and use the existing viewer. Never request another capture or retrieve an expired ticket. Use the same image tiles as for message attachments. Only image files have a message transport in this release.

The [swipe study](drawer-gestures-aq.html) explores the operator's question about horizontal navigation. The study alone does not enable gestures in the delivered application.

- Open from a narrow conversation, switch between the two sections, then close. The draft, reading position and usable conversation width stay unchanged.
- Choose the latest question, an older answered plan or an expired request. Each opens its own message, without authorizing or submitting anything.
- Pick a media result on a longer thread. The matching source opens. An unavailable preview does not open an unrelated image.
- Type a message fragment and choose a result. A late reply for another query or another conversation cannot replace this list. Loading and a confirmed empty list look different.
- Open on desktop, use the keyboard, then dismiss with Escape. Focus returns to the opener. At 320 px all actions remain reachable.
