# Question cards

The [action card](action.html) presents the agent's release label and a single button. An optional set of fields uses the same controls and validation as an ordinary question. The test release has no effect outside the mockup. On an uncertain send the person can check its receipt without submitting again.

See [the visual target](night.html), the [design system](system.md) and the [wire format](../protocol/forms.md).

Cards use native controls and visible labels. They keep unsent changes in memory for the same conversation and message. A closed question remains visible. An uncertain submission is checked by request ID before any new action. Answering a question never authorizes a terminal operation.
