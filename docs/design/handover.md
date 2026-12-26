# Study: one handover for every project

26 December 2026. Read-only comparison of the supervisor handover of SoHub and of the OS project. Nothing was changed in OS.

## What exists

OS started from the SoHub launcher and then changed it. The two copies now differ.

| Situation | SoHub | OS |
| --- | --- | --- |
| The operator wants the other client | A planned transfer: named plan, checkpoint, independent review, then one command from the outgoing session | Naming the client is enough. The change is journalled with the revision and the number of uncommitted files |
| The outgoing client cannot answer, quota exhausted for instance | Not covered by a command | Same single command. A stricter recovery exists when the full evidence is wanted |
| A session is already open somewhere | Rejoined only on its own terminal | Rejoined whatever command started it |
| The phone | A new process always needs a new approval, and shows up as another session | Same, through the SoHub relay |

SoHub is the stricter one, OS the more usable one. On 25 December the strict path left the operator without a session on the phone after a quota ran out.

## Proposal

1. **The operator's word is the transfer.** SoHub adopts the OS rule: opening a client by its name makes it the holder. The checkpoint and the review stay for a planned transfer, they no longer block an urgent one.
2. **One tool, two projects.** The launcher becomes one small versioned tool with its tests, and each project keeps only its settings: name, clients, models. SoHub hosts it, OS takes a pinned version when its supervisor decides. Until then each project keeps its copy.
3. **From the phone.** A conversation offers "Hand over to Codex" or "to Claude". The host opens the other client, passes the checkpoint, and the conversation continues in place: same name, same history, one session. The former session stops receiving messages only once the new one has answered.

## Order and effort

| Step | Effort | Depends on |
| --- | --- | --- |
| Rule 1 in SoHub, with the journal and the rejoin | 40 to 60 min | Nothing |
| Hand over from the phone | 1 h 30 to 2 h 30 | Step 1, and an approval that covers the next process of the same project |
| Common tool, then adoption by OS | 1 h to 1 h 30, plus the OS side | An agreement of the OS supervisor and of the operator |

## To decide

- Should an approval given once on the phone cover the next session of the same project on the same machine? Without it, every handover asks for a new approval.
- Does the common tool live in SoHub or in the shared toolkit?
