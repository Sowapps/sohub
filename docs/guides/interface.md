# Interface design

Use the [framed journey](functional.md#frame-the-need-before-choosing-a-solution) to label the use case and starting state of each mockup. Show the common path with defaults first. Demonstrate any advanced path separately and preserve the ordinary outcome without opening it.

[Contributor guides](README.md) · [Design decisions](../design/README.md) · [Interface guide](../design/guide.md)

Start with the [decision to involve the user](functional.md#when-to-involve-the-user). Include the state where the prompt disappears and the [evidence](functional.md#evidence-for-remote-actions) behind each remote status.

Before implementation, update the [target](../spec/target/README.md), design decision, visual system and rendered web mockup. Find the existing component, typography, spacing and interaction pattern. Describe the reusable rule this use teaches in the interface guide. Keep the specific journey and alternatives with the design decision.

Show the primary action, pending state, confirmed result, interruption and recovery on the smallest supported view. Check large text, keyboard focus, touch targets, contrast and [both languages](translation.md). For example, an interrupted save must leave a way to check the stored result before another submission.

Follow [preview publication](../design/guide.md#publishing-a-preview) on the workshop site. Link directly to the reviewed screen and verify the shared copy. Record visual approval separately when required. Compare the implementation with the reviewed states and [delivery checks](../design/guide.md#before-a-delivery). Keep missing device observations open.
