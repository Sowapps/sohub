<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Guided questions · v1.2.0-r27

[Interactive example](forms-r27.html#visit) · [Question cards](questions.md) · [Visual system](system.md)

## Target

The same question fits inside an incoming message or an action. A person can answer a short question directly. A longer one can separate input into pages and request a review. Only the final button sends the answers. Going back is safe. Closing a question keeps its contents readable and removes submission.

## Visual system

Keep the warm card, 14 px inset, 12 px rhythm and 44 px controls. Stack labelled native inputs in reading order on phone and desktop. Put help and inline errors beside their control. Use a value beside a slider, two explicit answers for a boolean and a local search above long lists. A quiet numbered heading announces each page. The accent action advances, the outlined one returns. Review lists labels and answers together, using the person's language. Long words wrap.

Use the message type scale for formatted text, a solid accent edge for a callout, a white inset for a card and a numbered view for slides. Provide previous and next buttons alongside arrow keys and horizontal swipes. Keep vertical scrolling, selection and pinch zoom available.

## Behavior learned from a change of destination

On 28 December 2026 the mobile form design added dependent answers to the [question card](questions.md). Changing from an on-site visit to a call removes the site from review and delivery. A temporary search for a different site keeps the current choice. The renderer must distinguish a filtered list of suggestions from a change to the set of permitted answers. Recheck both cases on the server for delivery. This extends the existing question guidance for this release. Review the example by selecting a site, searching for another and switching to a call. Try an empty required answer before advancing.

The example runs locally with sample data. Its receipt, upload and save behavior are illustrative. No information is transmitted.
