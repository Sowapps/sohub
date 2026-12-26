# Conversation drawer motion

[Start in the conversation](drawer-ar.html) · [Interactions](drawer-ar.html#interactions) · [Media](drawer-ar.html#media) · [Search](drawer-ar.html#search)

## Target and visual system

Keep the existing panel, touch targets, type, colors and reading position. A direct drag moves the panel or the current page with the finger. The background shade follows the panel. Keep both sections in view across the seam until the departing page slides out, using placeholder rows or tiles when the new content has not loaded. The orange line tracks the section being approached. On release the panel and line settle over 250 ms with a quick start and a gentle stop. Reduced motion keeps direct control and removes the settling animation. Selecting a section requests only its own results. Do not fetch a gallery in anticipation of a gesture.

## Interaction scenarios

- Drag left from 24 to 84 px inside the thread’s right boundary. Leave the outer 24 px to system navigation. A rightward drag on a message still replies.
- Pull the title right to dismiss from either section. A rightward pull on Interactions also closes the drawer. Dismissal preserves the draft and the reading position.
- Drag left from Interactions to Media and right to return. The indicator moves continuously. A tap on either label selects it. Opening, closing, Escape and all existing keyboard controls remain available.
- Commit at 40% of the travel or a deliberate short flick of at least 30 px above 0.5 px/ms. A pause cancels the velocity bonus. A reversal, interrupted touch or insufficient travel returns to the starting state.
- A vertical scroll, pinch, search edit, attachment control or form action stays with its original target. A swipe cannot also select a result. Changing conversations or losing access cancels any in-flight gesture and ignores late replies.
