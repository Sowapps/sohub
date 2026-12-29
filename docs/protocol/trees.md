<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Trees in chat

The [agent](../agent.md) can attach one read-only hierarchy to an authorized `sohub_post` on the paired terminal or direct reply channel. Use the existing routing fields and send the following example as the `tree` argument. A suitable `message` is “The Android startup check is in the project tests.” The example opens all four levels.

```json
{
  "title": "Project contents",
  "items": [
    {"level": 1, "name": "Project", "icon": "cube", "expanded": true},
    {"level": 2, "name": "Tests", "expanded": true},
    {"level": 3, "name": "Android", "icon": "folder", "expanded": true},
    {"level": 4, "name": "Startup", "icon": "checklist"}
  ]
}
```

In `messages.send.v1`, a session can add `content.tree` to a version 1 text body containing only `type`, `version` and `text`. Keep the text meaningful for readers without this presentation. An independent post still requires initiative rights. A reply still uses the original message ID. The tree is part of the same intent, receipt and history item. Retrying with a different tree conflicts. Expansion and search are local to the reader. A label cannot open a file, submit a form or run an action.

## Fields

The title and every name are required nonblank single lines of at most 120 characters. Supply 1–128 items in display order. Start at level 1. Each level is an integer from 1 to 6. Increase by at most one to introduce children or return directly to any ancestor level. A new level 1 starts another root. Only a branch can include the optional boolean `expanded`, which defaults to false. The optional `status` of an item is `online` or `offline` as observed when sent. All other fields except the optional `icon` are refused. Limit the compact UTF-8 tree to 16,384 bytes.

## Icon catalogue

Use one exact drawing name or omit the field. The [gallery](../design/arborescences.html#icones) shows the shared shapes.

| Group | Names |
| --- | --- |
| Structure and content | `branch`, `folder`, `sheet`, `cube`, `tag`, `landscape`, `archiveBox`, `codeBracket`, `bulletList`, `checklist`, `clipboard`, `textCursor` |
| Devices and services | `server`, `monitor`, `device`, `terminal`, `cylinder`, `person`, `checkedShield`, `dialPanel`, `sliderPanel` |
| Messages and media | `speechBubble`, `envelope`, `camera`, `microphone`, `smile`, `playScreen`, `bentArrow`, `outboxArrow`, `inboxArrow` |
| States and controls | `tick`, `circledI`, `clock`, `lightningBolt`, `play`, `pause`, `circledSquare`, `powerButton`, `circularArrow`, `eraser`, `trashCan`, `sun`, `moon` |
| Navigation | `sidePanel`, `expand`, `magnifier`, `plusMagnifier`, `plus`, `cross`, `upArrow`, `downArrow`, `leftArrow`, `uTurnArrow`, `outwardArrow`, `downChevron`, `doubleChevron` |

Compare the [interaction target](../design/trees-r37.md) with the [browser cases](../../tests/access/trees.cjs). The [batch tests](../../tests/access/batch.php) cover the linked receipt, replay, invalid inputs and session restriction.
