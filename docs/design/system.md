# Visual system · proposal

[Field voice](micro-r14.html) reuses the conversation microphone, elapsed time, stop control, audio level and processing state. Reserve the trailing edge for the idle button. Move the expanded control below the input so words stay visible. No microphone on a secret.

[Account](compte-r14.html) uses a neutral inset for editing and separate rows for permissions. The final outlined warning withdraws a connection.

## [Assistant content](assistant-content.html)

Keep the provider and connection label above independent permissions.
Show the shared audience before either choice. Pair each current state
with a specific action. Keep withdrawal available during a service outage.

## Session controls

- [Current blocker](lots-r14.html#hold) keeps its state and reason together.
  A two-line label uses the existing touch target with compact vertical padding.
  At normal size keep the example between 44 and 48 px. Let long reasons and
  larger type expand instead of hiding the explanation or the action.

- [Progress rows](lots-r13.html) pair the lot position with its name,
  the last observed state and total progress.
- [Short work](lots-r14.html#short) reuses the same row with the title
  in place of lot number and name. Omit an unknown percentage.
- [Blocked work](lots-r14.html#states) uses the pause symbol and caution
  palette with its own label. Reserve the green check for confirmed success.
- [Agent rows](session-context.html) align with filter edges. Distinguish
  context used from quota remaining in text.
- [Agent permissions](assistant-peers.md) separate each relationship
  from the personal conversation and its notification settings.
- [Paused frames](terminal-r13.html) use labelled controls below the
  image. Wrap controls without reducing their touch area.

## [Provider and account label](assistant-identity.md)

Use the original SH artwork for the listing. Keep the provider name
visible when the user adds a label. A consent warning belongs beside
the field and remains visible on narrow screens.

## Message recovery

Use the incoming bubble and its byline. Replace the missing body with a
wrapping status. Put the optional read button below it in the accent color
on the soft surface, at least 44 px high. Remove both on arrival.
[Mobile states](message-recovery.html)

### Assistant wake

Reuse account rows and compact buttons. Group the connection, permission,
and subscription state. For an expired subscription, give the next action
in the existing status slot and keep the permission switch unchanged. Use an explicit verb for each action. Keep the
revocation button visually separate. See [the French example](assistant-wake.php).

## [Assistant setup](assistant-link.html)

Use the SH mark, ordered steps, a single blue active marker and a compact
status line. Pair color with text. Keep the exact copyable instruction in the
current step. Never put secrets in this view. Hide an unavailable peer on the
account card and explain persistence before authorization.

## [Assistant consent](assistant-consent.php)

Use the account card, organization field, optional checkboxes and refusal
action. Show the provider identity boundary before asking for access.
Name the exact test peer separately. Never preselect a permission or show
directory scopes for a conversation registration.
Show the optional event checkbox only when a verified destination can be
configured. Keep it separate from reading and sending.

## [Lot and overall progress](progress-r8.html)

Retain the [blue entry](etapes-r35-bleu.html) at 3.25 rem with two lines of text and an 8 px gap. Stroke the 20 px icon in the state color with rounded ends and no fill. Each [active lot](lots-r13.html#lots) spins independently while the plan is live, subject to reduced motion. Stop on wait or loss of activity. Only reported completion earns the green check. Align tabular time and optional overall percentage at the trailing edge. Let the title and step truncate independently. Preserve the waiting chevron when review is available.

## [Chat documents](documents-r8.html)

Use the existing add sheet, a page icon and the Document label. Preserve the two image shortcuts. Keep filename and byte size in a bordered tile on the attachment rail. Remove from the draft with the existing dismiss action. Sent tiles identify attachments without executing or embedding their content. A share prepares a single conversation draft. Never infer consent to send from opening it.

## [Terminal zoom](terminal-r7.html)

Keep the existing dark, scrollable viewport with an 8 px radius and a maximum height of 56dvh. Anchor the enlarged grid inside it, flush with the left and bottom edges. If the grid fits on either axis, keep that axis at its origin. Keep the title, close button and playback control outside the scrolling image.

## [Agent launch receipt](launch-r7.html#receipt)

Keep the existing folder receipt and progress bar. Progress measures the launch only. Show presence on a separate line and a single full-width primary action when the conversation is available. Replace its label with the checking state immediately on tap. Remove the action on loss of evidence. A failed check stays in place. Never offer a second start as recovery.

## [Lists and local feedback](directory-r6.html#devices)

Use the existing section heading and row spacing. For an empty destination reserve at least one row with a progress ring and status text. With known rows, use a small ring at the trailing edge of the heading row, outside the list flow. Keep the heading height and avoid layout shifts. Respect reduced motion and provide a non-visual busy state. A failed refresh preserves authorized rows and reports the failure. A confirmed withdrawal clears them.

## [Gateway fallback](maintenance-r5.html#update)

Center the existing SH mark over a short live heading and one line about automatic return. Reuse the Boréal floor, ink and accent, with the dark palette and wrapping text. Keep the same positions for [connection loss](maintenance-r5.html#fault). Avoid countdowns, fabricated progress and repeated announcements.

## [Agent conversations](peers-r5.html#settings)

Show a single icon, label and chevron in settings. Open the full management page, with the current session above a compact list. A row opens a read-only thread. Keep withdrawal separate from reading, with the affected peer named before confirming. Space the form label 20 px below the last divider. Preserve a single scroll surface and the shared Markdown and message colors.

## [Shared text](viewer-r5.html#file)

Use the message link color and underline for the file label and relative path. Open a sheet over the conversation. Show the name in a wrapping heading, a short status and selectable plain text on the existing quiet background. Keep the return control outside the scrolling content. Use the same neutral refusal for a missing file and a withdrawn share.

## [Start choice](night-r5.html#choice)

Use the existing full-width GO button followed by a full-width outlined night button. Keep at least 44 px of height per button. Give the primary button an explicit immediate label only when the second button is available. Use a single live status and one receipt lookup for both choices. Keep closed cards legible with disabled controls.

## [Direct offers](actions-r5.html#menu)

Use the existing media sheet and 48 px rows. Group adjacent icon-only offers into wrapping 48 px square buttons, with the same accent drawing as the labelled rows. Wrap long titles inside the available width. Keep task history on a separate row. Omit empty groups and place verification feedback in the action sheet's live status. Use muted timestamps for the last request and preview.

## [Device guides](guides-r5.html#guides)

Reuse the device row action and settings dialog. Keep the device name, scope and one live result above a stack of disclosure rows. Each summary pairs the module with a wrapping version line. Show plain text on the floor surface. Keep the adoption button filled and refusal, withdrawal and verification outlined. Allow each 44 px control to wrap onto its own line.

## [Two composer views](composer-r5.html#compact)

Use circular 44 px controls, consistent tint, accessible names and no visual labels on camera and gallery. Compact keeps space for the draft and send icon. Expanded adds Aa directly after More and timing at the end when available. Put the full-width input and Send on separate rows. Reserve extra rows for narrow displays instead of horizontal clipping.

## [Reception settings](reception-r3.html#reception)

Use one expandable section with the existing accent and disclosure marker. Stack the destination and content selectors. Pair each 44 px field with a text button for inheritance and show its source just below. Use the floor surface to group these three fields. Keep Save and Cancel together with a live result line. In Administration replace the destination selector with the server name.

## [Text delivery](receipt-r2.html#message)

Keep the existing single check and one short status for a reference or a full text receipt. Reserve two checks for a start observation. Use the existing message information sheet, timestamp pairs and copy control. Place a brief explanation inside that sheet while retrieval remains unconfirmed. Keep chat geometry, theme tokens and notification policy unchanged.

For a batch member, put its group reference and a separate copy action in details. Keep the individual ID and existing copy action intact.

## [Sending GO](approval-r1.html#decision)

Keep the full-width 44 px decision button in its original slot while sending. Use a disabled button with a visible pending label and a live status. If the result is uncertain, use the same slot for the outlined receipt lookup. Keep the warning beside it. A confirmed GO has an inert button and a success status.

## [Terminal permission](permission-r38.html#permission)

The [next menu](permissions-r4.html#permission) uses a compact receipt above the prompt with a three-pixel leading accent. Reserve the existing status line for verification of the current menu. The full-width outlined terminal button stays independent of the filled submit control. Disable the previous choices until a fresh request is observed.

Use the first position in the Interactions drawer. Put literal terminal text on the inset surface in wrapping monospace. Keep each complete radio label in a single tappable row at least 44 px tall. Leave a line of status at the send control. A fresh read takes at least one row. A background check preserves the content, selection and focus while the same request remains valid.

Use the existing output line to announce a temporary loss of verification. Keep the fieldset visible and disabled while checking the same request. A new request clears the selection. Never reuse the delivery status for a read failure or show a success state for an unobserved decision.

## [Voice input](voice-r37.html)

Keep the microphone, live meter, eraser and send control in their usual positions. Add a single contextual line with a plain origin label and a 44 px undo or redo control. Use the existing return arrow in opposite directions and keep the verb visible. Echo the origin alongside delivery information.

## [Message trees](arborescences.html)

Use the message surface and a thin divider above the title. Align curved connectors with the disclosure chevrons. Keep an optional 18 px [drawing](arborescences.html#icones) next to its label and a direct child count at the far edge. Branches have a 44 px target. Wrap long names. In the [expanded view](trees-r37.md), keep search, counts and close controls outside the scrolling list.

## [Conversation and notices](day-r35-alerts.html)

Reuse the message typography and width in the first view. Use the existing work line for the plan phase. For foreground notices use a single line, a session name with client suffix, a short label and one drawing. Use the checklist for a pending answer, the download arrow for a shared file, and the speech bubble for a message. Keep the timed close ring separate. Ellipsize only the session stem. Keep a labelled native select in personal preferences.

## [Chat controls](mobile-r32.html)

Use the shared icon drawings for the centred back arrow, close, microphone and
bolt. In all three delivery modes keep the same 44 px hit area and outline as
neighbouring controls. Use the same Boréal tokens for light and dark. Give each
attachment its own solid contrasting boundary and a separate removal control.
Keep activity compact like an incoming bubble, visually distinct and inline
after the latest reply. The editor remains outside the scrollable log.

## [Boréal in SoHub](boreal-r30.php)

Keep the mode pairs in `web/app.css`. Use a blue primary action, a sea-green success state and a thin gradient across the header. Derive line, muted text, field border, outgoing message and secondary surfaces from the mode bases. Use the surface color for text on filled primary controls. Apply the browser's native color scheme to fields and menus. Keep a visible focus ring and underline the pressed choice so selection survives forced colors. These roles supersede the warm palette in earlier SoHub examples. The account service keeps its original palette.

The installed SVG supplies the geometry. Only the first stroke changes color. Keep drawing names singular and describe all actions separately in the catalogue. Test the SVG paths against the installed asset at each review.

## [In-thread tools and status](controls-r30.html)

Use the same compact sheet for session controls and the emoji catalogue. Put immediate actions first and group timing settings. Retain a readable title and a custom stage even without a percent. A command copy acts only on its code element. Show the eraser only during dictation. Keep an accessible name on icon-only controls. The short emoji row starts with selected reactions, then personal recents and frequent choices without duplicates.

## [Sending from Android](transfer-r30.html)

Reuse the outgoing bubble and its existing caption. Put delivery ticks next to the timestamp with an accessible text equivalent. Do not communicate failure with color alone. A quoted label is a small separate line above the excerpt. Keep the whole quote clickable.

## [Agents in Messages](servers-r28.html)

Reuse the existing location selectors. Below the reset control, pair a wrapping agent name and a short status with a 44 px action. Stack the two when space is tight. Use neutral text for a stopped agent or missing evidence, blue for a pending start and green only for a verified connection. Explain an unavailable action in place. Keep the agent list scrollable on short screens.

Place an amber status above the list while the server is unreachable. Keep it visible when the list scrolls. A read-only Check button uses the same touch target as Start.

## [Personal devices](devices-r28.html)

Use the existing row with a native disclosure and a 44 px minimum target. Use muted labels and wrapping values in a definition list. Keep the date and time together where space allows. Avoid a connected indicator for a past report.

Form selects reserve 36 px on the right, with a centered arrow inset 13 px. Use a labeled file button with a native focusable picker and display the selected files below it. Preserve forced color controls.
<!-- First contact · r27 -->
Reuse the existing neutral caption, focusable controls and full-width picker for [workstation states, location filters and attached files](access-r27.html). Keep a 44 px touch target. Long filenames wrap within the available width.


## [Agent actions](actions-r27.html)

Use one row in the existing + menu. Center the action sheet on desktop and anchor it to the bottom on phones. Keep the session name and a close control visible. Pair the action name with its version and each tracked request with its time and written status. Use the existing question surface for a follow-up and reserve the solid accent button for the next deliberate submission.

Use the existing bubble colors and one text button for [tracking in chat](actions-r27.html#chat). In Interactions use the same event title and status as the corresponding bubble.

## [Gesture and timing feedback](session-r26.html)

Use the existing handle on sheets. While dragging, the surface moves with the pointer. Release or cancel settles it without trapping scroll. Keep centered dialogs independent. Place the single playback control below the frame, keep dismissal at the top, and use the frame for zoom. Describe a changed timing icon with a transient status message and a localized accessible label. Keep the 44 px target and the existing composer width.

## [Send timing](session-r24.html#modes)

Use one 44 px target. A clock waits for idle, a filled accent bolt requests guidance, and a list sends to the client's own queue. Give each a spoken name and a text equivalent in session details. A two-state client skips the list. Keep the single override row and existing composer geometry.

## [Mobile session controls](session-r24.html)

Use a double arrow and “Send now” during dictation, preserving the existing control box. Keep the compact bolt switch for one message separate from account preferences. The red cross is only for confirmed zero. Pair live terminal pause with a visible interval, offer both hold and direct selection. Use the same zoom and chrome as the snapshot. Session details fade and travel slightly in both directions. Respect reduced motion.

## [Shared quota in chat](quota-r23.html)

A 28 px ring with a 3 px track shows remaining capacity clockwise from twelve. Use 12 px tabular digits, 10 px for 100 and no percent sign inside. At 20 and 5 percent use amber and red respectively. Retain digits independently of color. A dashed neutral circle with a dash means unavailable. Below one percent keep a positive fraction distinct from exhaustion. The entire identity button is at least 44 px high.

## [Visible chat area](chat-r22.html)

Use the available visual width for the mobile shell, with the original 9 px thread gutters, 94% bubble limit and independent 12 px composer gutters. Respect safe areas. Keep 44 px tap targets, preserve text enlargement and reserve space for the heading. Do not animate geometry while the viewport changes.

## [Return after sleep](return-r21.html)

Keep the same bubbles and composer during refresh. Reuse the existing header sync indicator, unread badge, and Interactions panel. Show the archive count only while positive. Use one card per download with its original label and host. Closed cards show a state in place of their action.

## [Delivery and message details](delivery-r20.html)

Use the existing timestamp and overflow control for incomplete messages. Display the observed delivery stage separately from intervention intent. The thread and drawer share the read-only closed state.

The [named action](action.html) reuses the question surface, legend, required fields and full-width accent button. Keep the subject in bold. Leave the byte counter out when there are no editable fields. Keep the deadline and use the existing status region for expiry, replacement, uncertainty or a confirmed response. A long label wraps within the button. Plan cards retain GO only.

Use the existing plan heading for the readable title with a revision suffix only after the initial proposal. Repeat that title in the drawer and review control. Keep delivery evidence in the single secondary text line under the bubble and reuse the detail sheet. For launch recovery, place one localized reason above the existing full-width button. Keep the version visible below it.

[Plan and cancellation states](controls-ax.html) reuse the full-width accent GO button, the existing stop icon in Details and the inline status below it. Use a short text result, green only for a confirmed dismissal, amber for uncertainty. Keep a single decision control in both card locations. Do not add a second reply box or move the conversation.

The [session command](session-au.html) sits above timing and closing controls. Use the existing screen-capture row, with a square stop symbol inside a circle, a full-width touch target and a description of its scope. Pair a user-enabled client preference with the name of the client. Never show a destructive confirmation for an ordinary dismissal. Keep technical version information in Details. Distinguish temporary automatic pictures with an expiry label and keep manual pictures under the existing policy.

Follow the [drawer and link controls](drawer-au.md) for action groups, downloads and interaction details. Share one detail view, support one-handed back navigation and reserve document scroll for explicit jumps. The [launch recovery view](android-au.md) keeps the Android app recognizable and offers a deliberate next step.

Use the [recent conversation](recent-aq.md), [right drawer](drawer-aq.md) and [voice control](voice-aq.md) specifications for thread reading, retrieval and dictation. Keep the current chat colors, a stable typing width and a single compact return control above the composer.

[Screen reference](index.html?p=0) · [Conversation](index.html?p=2) · [Form](index.html?p=12) · [Component sheet](index.html?p=16)

Keep the supplied layout with a mode-specific canvas, a blue to sea-green top rule, two-tone wordmark, compact rows, question cards and four mobile tabs. Use sample organization data only. The dark review bar belongs to the mockup. Production navigation contains only released, permitted destinations.

| Foundation | Rule |
| --- | --- |
| Color | Use the primary color for actions, focus and selected navigation. Show incoming messages on the card surface and outgoing messages on the soft surface. |
| Meaning | Use success, attention and critical colors. Pair each state with text. Neutral means unknown or unavailable. Never use a dot alone to communicate status. |
| Type | System sans. Title 22 px, section 15 px, row and input 16 px, body 15 px, metadata 13 px. Use monospace only for terminal content and codes. Localize labels separately from stable values. |
| Geometry | 4 px rhythm, 18 px phone gutters, 12 px row gaps, 14 px card padding, 10 px controls and 14 px bubbles. Aim for 44 px controls. Keep the primary action close to its input. |
| Layout | Mobile single column with bottom navigation. At 860 px introduce a persistent navigation column. At 1100 px add the conversation directory beside the thread. Constrain reading width and keep forms in the same order. |

## Components and states

- **Context row** shows name, point or person, observation time and relevant state. Put secondary actions at the trailing edge. Hide actions the viewer cannot discover. Explain a temporary block on an otherwise authorized control.
- **Conversation** uses one thread, author, optional reply context, local timestamp, text or typed object, and an independent delivery line. Use alignment plus explicit author. Put permitted commands outside the reply area. Keep the scroll anchor and draft when new data arrives. Preserve focus during automatic updates. Announce relevant status changes politely.
- **Composer** supports an empty or editable draft, sending, saved and waiting, uncertain outcome, read-only and offline. Preserve a new draft when reconciling the previous send. Do not retry on reconnect. A proven refusal may offer correction. A possible prior effect offers state lookup only.
- **Question** renders the [declared form](../protocol/conversations.md) with an accessible label per field. Map choice to a select, integer to a bounded whole-number input, plain text to an input or textarea, and an explicit boolean to a yes/no choice. Do not treat omission as false. Unknown mandatory types block submission. Display localized help and inline errors linked to controls. Focus the first invalid field. Revalidate on the server. Keep an answered, expired, superseded or cancelled question readable with its final state and no submit button.
- **Resource** shows kind, title, source and access state. A site and an asset use the same timeline position, with distinct actions. Never embed untrusted active content in the conversation. Show loss of access in place of stale actions.
- **Refresh** is automatic. A manual refresh, if justified by stale data, is a labelled icon. Updating a thread is independent from writing. Show the observation time and offline warning when appropriate.

## Review checklist

Use keyboard order, visible focus, screen reader names and text alternatives. Check long translated labels, zoom, 320 px width, the on-screen keyboard, empty lists and loading or denied states. Verify normal text contrast against the actual surface. Recheck light controls and borders for non-text contrast. A browser screenshot alone cannot establish accessibility or real device behavior.

The preview keeps the eleven source indices. It replaces installation names, private paths, live-looking secrets and speculative alerts with sample data. Extra screens exercise people, typed forms, local drafts, uncertain delivery, shared resources and the component sheet. The [session picker](index.html?p=23) and [linked reply](index.html?p=22) illustrate the limited first release. Broader screens are future studies. Screen controls illustrate appearance. Only prototype navigation, the local sample form and preview switches change the display. They never perform an external action.

## Managing access

The administration destination keeps the device rows, section order and spacing of screens 8 and 10. Until the identity service supplies account names, use the complete stable identifier for a person and make the organization explicit. A device line includes its name, ownership and identifier. Follow a destructive action with a separate confirmation showing the target and effect. Cancel leaves it untouched. Removing the current device ends the view. Provide the same confirmation for changes of role, membership, locks and token withdrawal.

Show only permitted controls. Use the existing form controls for host enrollment and personal access. A token sheet names the program, expiry, destination, operation and fixed targets. Keep the newly issued secret selectable in a temporary panel. Never include a real credential in a mockup, URL, history or persistent browser state. Close the panel when leaving. A lost response must not trigger automatic resubmission. Refresh the list before another attempt. The signed-out view replaces sensitive content.

## Association, installation and alerts

Keep the existing device review card, list rows, title, labels and confirmation styles. Describe the phone and the current organization before activation. A one-use code is selectable, disappears when closed and never belongs in the address bar. Show waiting, expired or refused and confirmed states. A failed proof never displays account details. Show installation guidance near devices. Offer notifications separately after activation, with a specific user gesture and a way to turn them off. On account change clear the previous view, dialogs and drafts before showing the next account. Keep lock-screen alerts generic. Reopen only an authorized conversation.

The home screen icon uses the blue and ink initials from the wordmark on white. Keep the installation help and optional notification controls together in the access view. Refusal and missing support leave the conversation available. The lock screen preview contains only the product and a generic message notice.

## Identity pages

Follow the [approved sign-in card](account.html#sign-in), [consent](account.html#allow), [account](account.html#home) and [people](account.html#people) layouts. Use the supplied neutral greys, white card, 6px orange top edge, 20px corners and 760px breakpoint. The preview switcher belongs outside the application. Consent shows the organization selector before the available tools. Each grant in the account view names its organization. Show bounded sessions below grants. Use the same sign-in fields for invitation acceptance and password changes. Keep people management separate from organization membership and installation locks. The application opens the account module directly. Preview data is fictional.

Open the internal app directly for a single membership. Only when multiple workspaces are available, present the named destinations for SoHub. This is separate from the explicit consent for each assistant and organization. Use an icon and “My account” for profile navigation. Use verbs for actions and adjectives for states. Keep the existing password change route accessible. A temporary credential leads only to a new password with confirmation, followed by fresh sign-in. Provide recovery instructions at sign-in and require a verified private handoff by an administrator.

## First device

Use the [welcome screen](index.html?p=32) with a single primary action. Keep the organization name beside the brand and account in the header. Avoid internal identifiers. Suggest a local device label from platform hints. Let the owner correct it before registering. Separate [association](index.html?p=33) from first registration. Show installation guidance on mobile and notification settings only after enrollment. Use the same bordered cards, labels, secondary actions and spacing for administration as for device settings. Keep the navigation appropriate to the available permissions. Reuse the two-column desktop shell, and show contacts alongside the thread on wide screens. Do not present unavailable destinations during setup. On other devices, continue to the existing association flow. Use the same card and fields for setup, a one-use invitation and a password change. A one-use link is displayed only to its issuer. Reuse the account profile entry to navigate from the access screen.

Account data export uses a quiet button on the account card. Only the signed-in person may request their own archive. Do not offer destructive actions until the applicable retention and restoration rules have been validated.

Host enrollment has two explicit paths. The selected-device card names the existing device. On a new installation an administrator can instead choose a new organization device in the same access view, name it and review the expiry. The device lock applies before creating a new record. The initiating view is the recipient of its session contacts.

## Conversation viewport

The [short-screen example](index.html?p=31) uses the same bubbles, reply quotes and composer for any peer. The message log scrolls independently between the contact and the composer. Anchor at the end on entry or an explicit send. Preserve an earlier reading position through background refresh and prepended pages. A multiline draft grows to a bounded height, then scrolls inside the field. Retain the 44 px send target and safe area. On short screens, remove the decorative header, keep back navigation and identity, and condense spacing. Allow page scrolling when zoom or an unusually long notice requires it. Do not cover the editor with fixed navigation.

The prepared host card belongs above the contacts and in administration. Display the proposed session, expiry, effect on this device and a single explicit action. Do not cover the open conversation or reveal the host credential, terminal path or process identifier. Remove the card when consumed or expired.

## Compact conversation header

Use the existing ink and accent, 44 px minimum controls, a left arrow labelled Back to Messages, a flexible single-line ellipsized name with disclosure chevron and the existing refresh icon. Keep the full name and selectable UUID in details. Show a short warning inline only when the source may be stale. Use native labelled selects and the standard primary Save action inside the dialog. Display local input on the outgoing side, clearly labelled as local. Distinguish progress from final answers by text. Never indicate a phone submission for a local message.

Refresh is the only persistent manual action. It requests a fresh source check when permitted and rereads stored history. Show Check delivery only for an unresolved submission. It looks up the original request without resending the message.

## Primary navigation

Use one primary navigation throughout Messages, Devices and Settings. Keep authorized destinations in that order with identical labels and icons across pages. Move only the current indicator. Hide navigation during first-device setup. The account site remains a separate environment.

## Composer and message menu study

The [composer preview](composer.html) keeps a single scrolling strip of attachments above the writing row. Each image opens a preview. Files show a name and type. Give each item a separate removal control. Preserve the text and caret on removal. Omit the strip when empty. Use 44 px add and send buttons around a flexible textarea. Grow from one to five lines, constrained by the keyboard. Hide the phone tabs during editing.

Open attachment choices and message actions as bottom sheets on touch screens and anchored menus on desktop. Keep the system selection menu in the editor. On bubbles, support long press, secondary click and keyboard access. Keep the source view local to the selected bubble. Gallery, camera and clipboard actions in this study use sample content only.

## Gestures

Operator decision, 25 December 2026. See the [screens](mobile-r8.html) and the [behavior guide](guide.md).

- **Long press is a habit of the whole app.** Every item of a list, every picture and every message offers its useful actions after half a second, with the right click and the menu key as equivalents. Add the menu with the item, never later.
- **Swipe.** On a session, left files or unfiles it and right closes or opens it again. The action shows under the finger and runs only beyond a third of the width. A destructive one always asks first.
- **Pull.** A list pulled down reads itself again, with the solid circle of the refresh control. The whole page never reloads.
- **No hidden function.** A gesture is a shortcut. The same action stays in a visible menu.
- **Confirmation.** An action without a visible result, such as a copy, shows a short message for two seconds.
- **Reading first.** While the person scrolls the thread, the editor folds to one line and the keyboard leaves. A scroll made by the app never does it.
- **One session.** A conversation is one session in every list, count and history. How the computer is connected never appears.

## Connection and delivery choices

Keep a single status line while an accepted connection is registering. A slow host has a distinct waiting label. Show an empty directory only after a genuine lookup. Keep HTTP and HTTPS links operable even in source view. Use a user icon and capitalized accessible name for account navigation. The additional actions menu offers immediate guidance only to contacts declaring support. Make deferred delivery the default. Keep the selected timing visible before submission and show why a pending message cannot be delivered. A local preview is never a receipt.

## Reply and history states

An incoming message can be selected by a rightward touch gesture or Reply in its menu. Leave text links, horizontal attachments, tables, code and vertical scrolling alone. Provide an accessible button for the menu. A short directional indicator confirms the threshold. Give reduced motion users a static marker. Provide the same action on the desktop context menu and keyboard.

Place an accented, single-line quote above the attachment strip with the sender and a short excerpt. A 44 px cancel control returns to the unchanged draft. The sent message shows its reference on the same side as the author. Resolve the parent from the authorized conversation. Use a neutral unavailable label when the source has gone out of view. Do not expose identifiers.

An incoming item without content has one status only. After a delayed fetch, show the recovered text. Only a genuine browser acknowledgement is a receipt. A failed or expired outbound delivery must remain distinct from a delayed incoming message. An eligible connector exposes image and guidance actions in the existing additional actions sheet.

## Session renewal and editing

The [renewal study](renewal.html) separates a current session with its local expiry time from a previous conversation in read-only mode. Return to Messages to approve a new session. Keep the original label and disclose the new deadline before approval. Never move a pending send or draft to the new instance. Distinguish connecting, waiting for registration, failure and confirmed connection. Show one action in progress and announce it. On the [account screen](account.html) preserve the submit action while it is busy and restore it on browser back.

The [composer](composer.html) expands to at least two lines on focus, before input. Grow with text within the viewport limit. Keep the send and attachment controls anchored at the bottom. Collapse an empty editor on blur without moving a button out from under a pointer. Support reduced motion and keyboard use.

### Activity and questions

Use the existing compact 44 px heading. Stack one short 13 px status and an ellipsized name inside its details button. Use green for observed availability, the primary blue for work, amber for local intervention, red for an observed failure and neutral for missing evidence. Always include a label. Keep the last-check time, input capability and signal reliability in details. Use secondary text for the server and folder. Offline, expiry and unknown outrank the last active color. A change must never shift focus. The details dialog separates recent evidence of a link from inferred activity and expected input handling. Use a short queue reason on recorded outgoing messages. Never claim immediate delivery from a status indication.

Use the warm question surface, a 1 px accent border, 14 px radius and 12 px gaps. Use native text inputs, selects and labelled checkboxes. Keep labels above text and select fields. Expose required fields in text. Keep validation messages adjacent and put the primary submit action inside the card. Swap the action for a status after expiry or an answer. While awaiting confirmation, prevent a second click.

## Ordered conversations · 24 December

Keep the account identity independent. Sowapps retains its #ff5f00 accent, white card, type and sign-in controls. Collapse the introductory panel on small screens, keeping the brand and app destination. SoHub uses the Boréal action color, soft controls, ink and a quiet neutral separator. Conversation rows have a 40px initial, labelled activity, one preview line, a local time and a compact unread badge. Keep history in a separate labelled section. Never use color alone for availability.

At rest the mobile composer is one row. On focus move actions into a 44px toolbar above a full-width editor, with one full-width Send control below, at least 44px high. Group the image strip and quoted message above the tools. Limit motion to 140ms, honor reduced motion and keep composing after send. Only show supported actions. Keep a scrollable transcript with the latest message in view. Allow the toolbar to scroll horizontally before shrinking targets.

Show a date through seconds above message actions. Open evidence separately. Contact settings open with known values and the last activity. Disclose identity and diagnostics on demand. A bottom sheet has a close button and supports a downward drag from the handle. Confirm sharing only after revalidation. A conflicting change requires review. Preserve input and keyboard while the background refreshes.

## Mobile continuity · 24 December

Use the existing compact message bubble. Mark locally saved messages with a warm line below the preview on the directory row. Show the pending content in order, thumbnails included, with one action group on the first unresolved message. A primary Resume sending action and a quiet Remove action have 44 px touch targets. Disable transmission during verification. Explain why a different tab, expired deadline, changed permission or missing storage prevents recovery. Keep the next draft independent and the transcript scrollable. A network pause uses the existing live status area. A pending proposal stays visible beside previously linked contacts. Only fresh evidence can mark an agent available.

### Focused composer

Use 12 px side gutters on phones and at least 12 px below Send, respecting the safe area. Leave 10 px of visible space between the three rows. Keep 8 px between actions and a minimum 44 px target for each action. The gallery and camera actions share the remaining width and may scroll with the toolbar for enlarged labels. Use one 2 px inset focus outline on the editor. Its outside edge aligns with the toolbar. Preserve a clear focus indicator and reduced motion.

### Navigation, drafts and updates

A quoted message is a full-width inset control with a leading accent and a 44 px target. Reveal its source in the log and briefly highlight it without moving the entire page. Keep keyboard focus visible and respect reduced motion. Show an unavailable source explicitly. Tables scroll inside the bubble. Match the composer icons, weight, tint and radii across the studio and client.

Back closes the conversation before leaving Messages. Preserve unsent text locally for its authorized conversation. Update the shell quietly when safe. Keep the current document intact while a transfer, form, attachment selection or unsaved draft is at risk. On reconnection distinguish waiting for the host, checking a lost receipt and refusal. Never display an old observation as live.

### Continuity

Use a muted, centered divider with the local date at a session boundary. Keep message actions attached to the original bubble. In narrow layouts, a single labeled action on its own line fills the available width within the card padding, including while busy. Small icon controls and paired actions keep their own layout. Show a short busy transition with reduced motion support and announce changes in a live status region.

### Contact controls and connection feedback

Use stacked full-width labeled native selects, minimum touch height 44 px. Place delivery mode, visible categories and recent count in that order. Hide inactive controls. State that the limit applies to a recent import and that signed-in contacts can share sensitive text. Keep the sheet scrollable with the action reachable on short screens. A connection failure has its own persistent live status next to the offer, separate from the updating directory. Use plain text with an action the user can take. The directory remains usable.

### Connection group

Stack the existing warm-tinted connection cards above the ordinary contacts. One compact heading per group. Use the existing text hierarchy for project name, scope and local deadline. On narrow screens the single action fills the inner card width with at least 44 px of height. Wrap the name and show the short request reference on collisions. Each card owns its busy, retry and expiry messages. Announce unresolved failures outside cards removed by refresh. Preserve focus and reading position on unchanged cards. Never use color alone to distinguish states. See [parallel requests](flow.html#connections).

### Delivery evidence · 24 December

Use the existing secondary text row below each outgoing bubble and the same wording in message details. Give the latest proven milestone in words, independent of color. Include a time for each observed milestone in details. An ordinary message waits in order. Guidance has an explicit per-send label and may wait. Client submission alone says nothing about processing. Working or thinking in the header describes the session, never an individual message. No inferred receipt from elapsed time, an active tab, or a terminal screenshot.

### Concurrent conversations

Use an accent dot with a white keyline inside the 44 px back control and an accessible name when another conversation needs attention. Keep counts in directory rows. Never add incoming text to another thread. Busy clients with steering can expose the next-message choice in a compact accent pill. Local blocks and unavailable updates use short, non-interactive status text. Suppress stale busy choices. Keep header height and full-width focused input stable. Preserve keyboard focus, 320 px layouts, reduced motion and the separate account identity.

### Same-name connections and recovery

Distinguish simultaneous identical labels using the shortest distinct trailing reference starting at six characters. Show it as secondary metadata only where ambiguity exists. A renewal reference belongs to its offer. Keep the approved contact ID for routing. The Messages tab may show the same accent dot from another area. Keep stale data labeled during a failed refresh and restore the reading anchor of each conversation on return.

## Recovery and single actions · X

The [mixed draft](flow.html#mixed) and [remote work](flow.html#remote) screens show the acceptance targets. Use the existing action colors. A single action on a separate row fills its content column. In the mobile editor, label the wide Send action and center its arrow and label. Keep the compact icon when sharing the row. When only one attachment action remains, expand it. Keep 12 px side margins and at least 44 px hit targets. With a short viewport, prioritize the editor and Send, limit the editor height and allow the remaining context to scroll separately. Preserve the order of the quote, images, tools, text and Send.

While a saved draft is being checked, show a read-only restoring state and prevent changes to its text, images and reference. Restore after ownership and authorization are confirmed. If recovery is unavailable, explain what remains on the device. Never restore guidance as an implicit choice for a new message. Keep the selected directory row in focus while updating other unread counts. When verified local input changes the audience of a reply, explain in the outgoing bubble that the answer stays on the computer. Do not expose the input or imply that a private reply was published.

A paused terminal or explicit client error has an explanatory status while fresh. Neither grants input. Staleness removes the instruction.
In the [draft preview](flow.html#mixed), an unreadable draft leaves a warning that a new draft will replace it. The editor remains usable once the send queue has been checked. Opening or leaving alone must preserve the record. The original images and quote stay together on successful recovery.

Keep the scrolling editor text inside fixed top and bottom insets. Even at minimum height one full 22 px line must fit, including while editing a multi-line message. The focus outline stays within the usable width.

## Mobile field corrections · Y

The [remote conversation](flow.html#remote) keeps one status under the name. An amber warning icon beside it identifies a synchronization warning, explained in session details. Previous messages use one labelled, centered control before the oldest visible entry in the scrollable thread. Preserve local permission alerts in the thread. Place normal queue information and guidance inside the existing + menu. Only explicit guidance needs a persistent reminder. The three focused rows retain their gutters and touch targets. Neither normal queueing nor a sync warning may add a row above the focused composer or below the heading. On Back keep available rows while refreshing. Initial loads and changes of destination still announce loading.

Give enabled controls immediate pressed feedback using brightness without moving content. Keep the restoring editor read-only until its owner and draft are confirmed. Returning to an authorized open thread keeps its history visible during a background read.

Use the [simultaneous window](flow.html#writer) state while another editor uploads. Keep the queue notice with its message.

The mobile chat rule and the back and refresh hit areas reach the edges of the shell. Preserve the inner message and typing gutters independently.

## Conversation continuity

The header has a 56 px minimum height, 6 px vertical padding and 44 px minimum targets. Keep the accent rule and the outer hit areas flush. Show the project lead name, one status, Back and Refresh. Put technical identity in details. Previous messages occupy no permanent header space. Retain the reading anchor across prepends. Use a single subdued history note for consecutive inaccessible entries. Never substitute a failure claim for missing content.

An additional window has an independent editor. A pending transfer in another window may delay dispatch but never typing. Use a short queue label on the waiting item. Show authorized image thumbnails as they approach the viewport. Keep a text action on failure. Preserve focus, composer width, swipe, copy and per-message time.

During an authorized continuous switch leave the earlier local draft separate from the new composer. Use a quiet outgoing card with a local unsent label, preserve any previews and never turn a quotation into a new message. Keep the new editor empty. Unrelated or withdrawn contacts must not display this card. An inaccessible earlier message uses the muted history label.

## Reports and waiting messages

Keep long reports within the bubble. Make the first heading larger than secondary headings, keep visible underlines inside emphasized text and use the same link color in each variant. Keep numbered and nested list indentation compact. Mark quotations with a narrow accent rule. Preserve literal code and align table cells to the top. Horizontal motion belongs to wide tables and code samples only. Keep the unformatted source accessible through the existing message menu.

Use one fresh status in the header. A waiting bubble uses one compact explanation when there is a known obstacle, never a second status strip. A stale observation cannot make an agent appear available. Do not equate work with a delivery failure. During wake, preserve drafts and reading position until the server confirms the same access. Withdrawal clears the previous view.

For narrow phone reports, two left-aligned text columns share the full bubble width. Read the column titles together and stack each row with its first value in bold. Keep numeric, wider and irregular tables in their own horizontal scroller. Never split ordinary words into strips to fit a column.

### Network loss during first open

The [offline draft](flow.html#offline) keeps the existing offline notice, local-only warning and text input. A user can type while waiting for the first authorized read. Keep sending and attachment actions unavailable until the verified editor is ready. Never disclose or replace an earlier saved draft before verification.

### Chat entry and message spacing · 24 December

The operator requested direct typing and half the phone message margins. Below 860 px use 9 px between incoming bubbles and the left edge of the conversation, and between outgoing bubbles and the right edge. The operator clarified the minimum gap on the opposite side after comparing the mobile previews. Cap both directions at 94% of the space between the two 9 px insets. At 393 px this leaves 31.5 px on the opposite side. Limit swipe feedback to the remaining 6% so even the moving bubble stays inside the thread. Keep the full-width history notice and session separator in place during the gesture. Keep the 60 px reply threshold and reduced-motion behavior. From 860 px retain the desktop cap of 78%. Preserve the 12 px editor inset, full-width top rule, message padding, vertical rhythm and desktop layout. Measure bubbles on both edges, including at 320 px with a visible keyboard.

On entering a conversation, follow [conversation entry](#conversation-entry-and-loading): use the heading as a neutral reading position, without scrolling the document or outlining the peer name. Preserve the keyboard indicator for interactive controls. Never take focus back from a dialog, an answer, the history or a user who closed the keyboard during a refresh. Saved text is protected during verification. A fresh offline draft must stay separate. After sending or clearing that text and reopening the same authorized thread, recover its previous draft only if the editor is free. Never merge drafts, send old text implicitly or transfer it across devices.

Android Reply uses native focus. For a tap that landed during a protected draft read, request the keyboard once on unlock only while activation and focus still belong to that interaction. Cancel on blur, another press or visibility change. The [VirtualKeyboard specification](https://w3c.github.io/virtual-keyboard/) and [MDN API notes](https://developer.mozilla.org/en-US/docs/Web/API/VirtualKeyboard/show) describe the constraints. The browser test records requests. Only a physical device can verify the keyboard actually appeared.

### Personal preferences and delivery · AC

[Interactive reference](preferences.html) for the operator-approved settings flow, 24 December. Use the existing SoHub surfaces, ink, muted text, line and blue accent. Keep Messages, Devices and Settings in the same order wherever permitted. Personal defaults, this device, installation, notifications and personal credentials come first. Use a distinct Administration heading for permitted organization, enrollment and installation controls. The identity provider remains separate.

Use a 44 px minimum target and a compact switch with a sliding thumb in the surface color, a neutral track when off and blue when on. Give the account switch a visible label and explanation. Beside the attachment tools in a compatible conversation, show a lightning symbol and switch for the continuing preference. Do not add a row, crowd the heading or shrink the focused editor. Changing this switch affects this conversation. Open conversation details to select the account default again or explicitly choose either mode. A selection under the plus menu overrides only the next submission. Only a temporary override gets a removable reminder. Hide these controls on unsupported or read-only conversations. Never promise that a busy client will act before it accepts the guidance.

Apply edits locally at once. Show a short pending or retry state and keep edits usable while the server is slow. Sharing changes take effect on the server only after the rights and current revision are verified. Preserve different edits, name the server choice, and offer an explicit choice between saving the local draft and retaining the server version. Do not show credentials, identifiers or transport details as labels.

### Approved v1.1.0 · compact conversation control

The operator selected the compact variant of the [comparison](delivery-button.html) for compatible, writable conversations. Keep the account switch and next-message menu unchanged. Replace the paired symbol and switch in the conversation with one 44 × 44 px target. Use an outlined graphite bolt on a neutral surface for queueing and a filled accent bolt on a tinted surface for guidance. Expose a stable accessible name and checked state. Keep keyboard focus visible, announce changes, and use distinct shapes in forced colors. Preserve the existing pending and conflict cues and keep the composer width unchanged. Never display this control for an unsupported contact.

Use the [settings groups](personal.md) for navigation and the delayed synchronization hint. Put [retry information](retry.md) in the affected bubble. Keep the [unopened preview](inbox.md) distinct from interactive history. Put the [snapshot action](capture.md) in conversation details and the image in a separate dialog with the same 44 px minimum targets.

### Chat continuity · v1.2.0-r4

Use the [mobile study](mobile-r4.html). Keep the refresh control inside its allocated width throughout the animation. Use the existing plan title, equal facts, lot rows, single GO and author line for revisions. The version and current facts update together. Only the current revision is actionable. Use the existing signed-out screen and microphone states. No new controls.

## Session dialogue

Use the existing session sheet and a collapsed disclosure, labeled native picker and full-width actions. Distinguish the two speakers by name and bubble alignment. Keep the local permission explanation in the details sheet and queue label. Use text along with color. Never duplicate the compact status in the composer. [Workshop](mobile-an.html)

## Agent dialogue notice

Use the existing explanatory text under the dialogue heading, with the same contrast and natural wrapping. Avoid a second warning color or a new control.

## Drawer motion and delivery receipts

Use the [drawer motion reference](drawer-ar.html) for the right panel. Preserve the 420 px cap, 44 px controls and the conversation's full reading width. Keep the scrim, section indicator and moving content in step. Settle within 250 ms. Reduced motion skips the automatic slide. Keep keyboard, pointer and button access equivalent.

Reuse the [single receipt line and detail list](delivery-ar.html) for an interruption requested, a separate client queue and a started turn. Use the existing muted ink and natural wrapping. Do not add a banner, second inline status or new color. A phone-originated task that later includes local input taught this distinction.

## Selection and disclosure

The [control examples](controls-r28.html) pair a 44 px native choice label with an inset border and a tinted selected surface. The radio or checkbox conveys state without color. Compact access rows use a single full-width disclosure, a chevron and a separator. Keep the accessible pair name even when it must truncate. Reveal the full names before removal. Group media by capture time, keeping source-specific labels.

### Terminal controls
A conditional secondary action in the session sheet uses the existing terminal panel spacing, title and short effect text. Use a screen with a play triangle for return to live. Keep the stop mark for agent cancellation. Feedback is an inline live region. A stale refusal never implies that input was sent.

### Directory hints and the add menu

Use existing session status typography, one label for each state. A remote workstation can be connected, awaiting first contact, unconfirmed or offline. A local network loss makes remote state unconfirmed. Keep an offline conversation writable while its grant is live. Reuse section headings in the inventory and the task list symbol for either Actions or Task history, never both. Do not shift attachment actions on late discovery.

### Inactive interaction

Use the existing fieldset, a neutral disabled button, no hover flash, and a textual status. The disabled state must be native, including keyboard handling. Never rely on color. Keep applicable pages readable as one static form without navigation controls. Avoid exposing hidden answers, duplicate submissions or draft prompts. Preserve the active card layout.

### Reaction row and detail sheet

Use a single compact summary per message with a 44 px hit area, one total per identical symbol and a separate outline comment mark. Allow wrapping inside details, truncate only the summary, and expose a text alternative. The sheet uses the existing surface and contrast tokens, visibly selected quick choices, an input accepting additional keyboard emoji and a counted optional comment. Keep one primary save button. Removing the last symbol clears that participant's comment on save. Announce stale or refused changes inline. No reaction acts as an approval.

## [Boréal workshop and icon inventory](boreal-r30.php)

One set of semantic color roles derives from mode-specific bases. A blue tint distinguishes outgoing messages. System mode observes the device while open. Use the same values for the same meaning. Validate text at 4.5:1 and control boundaries, focus and meaningful non-text at 3:1. Keep explicit status labels in both modes.

The [icon catalog](guide.md#theme-preview-and-icon-ownership) stores each shape once with its application uses in English and a default 24-unit view. The consumer controls size, stroke and state. Sender data can select only an allowed action kind. Native status icons use the SH silhouette. A small event marker in the lower right of the larger notification artwork is a proposal only. The session name identifies the sender.

## [Recent messages during an outage](recent-r29.html)

Use the existing recent panel, message alignment and muted 14 px heading. Keep excerpts static and time-stamped. Do not reproduce controls, links or attachments in the offline panel. Reuse the network status, without an extra dialog or retry button.

## [Task review](tasks-r29.html#result)

Use one ordinary full-width row with the prior time and state, distinct from the filled request button. Give the input, reply and result their own short labels in the existing action sheet. A result stays plain text. Use the existing muted status area for temporary refresh failures and a retry row for unavailability. Preserve the back route to the initiating form or drawer.

## [Opening an alert](notice-r5.html)

Reuse the conversation surface and existing back control. A short status replaces the thread during verification. Keep the network status visible and use the same space for withdrawal. On success the regular conversation owns the first content and focus. No contact name or message comes from the notification.

## [Conversation entry and loading](entree-r15.html)

Opening from the list, a notification, Back or a switch never focuses the editor. Focus the heading and restore the draft. Only a writing gesture, such as Reply or a touch in the field, opens the keyboard.

Show a first read as a local row in the thread. During a refresh, keep the messages and place a small indicator at the right of the status line. On failure, replace the indicator with a short error and Retry. Background polls stay quiet until one succeeds. Disable Retry while its read runs.

Withdrawn access is final: remove the thread content, show one sentence and the route to the conversations. Offer no Retry and keep the saved draft hidden.

## [Dictation recovery and suggestions](dictee-r15.html)

Reuse field controls. Keep the error next to its microphone, maintain a
readable cause and provide a fresh take. Keep typed words editable. Offer
changes individually, with the original visible and an explicit choice.
