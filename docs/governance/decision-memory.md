# Decisions across interruptions

On 1 January 2027 the operator required visible, continuous memory. Both
supervisors follow this procedure on new work and changes to existing work.

Between plans the holder can run the same resume command to inspect archived
intake. It lists unresolved archives and decisions whose unique clause cannot
be found. It never restores an approval. Review suspended evidence separately
and compare incoming messages with the register, including requests outside
the current denominator. The check cannot discover an unrecorded message.
Use a unique phrase in the actual clause. A heading or repeated phrase
cannot support a new release. Keep old records intact when correcting a gap.

1. At receipt, preserve the original source privately. Run
   `python3 -IB scripts/dev/memory.py capture < PRIVATE_ITEM.json`
   in the primary checkout. Use one immutable key per decision. Input has
   exactly seven nonempty strings. Use `key` (lowercase letters, digits and
   hyphens), `origin` (operator, interpretation, implementation, proposal
   or observation), `source` (private reference), `decision` (meaning),
   `replaces` (earlier active key in this plan or “none”), `record` (tracked Markdown under
   docs or notes) and `anchor` (a distinctive exact phrase in that file).
   Repeating an identical item has no effect. Preserve corrections as
   new entries. Never place raw receipts or private text in the repository.
2. Keep the approved baseline immutable. Update the appropriate guide or
   [target](../spec/target/README.md) with origin and status before relying
   on a change. Link multiple affected documents using distinct keys.
   A request outside scope stays open in the target. Where edits lack
   approval, retain the pending source until the next authorized update.
3. At takeover and each boundary run `python3 -IB scripts/dev/memory.py resume`
   from the supervised checkout. Read the actual remaining lots and resolve
   every reported gap against the source before applying that decision.
   Continue independent work. Compare the intake with the received messages.
   After reconciliation put the printed digest in the private
   `review.decision_digest`. Changing intake after review invalidates it.
4. The authority check requires a complete, sealed local intake and
   matching phrases before publication, deployment or closure. Verify
   with `python3 -IB tests/memory.py`. The control checks the recorded
   references. A reviewer still checks meaning, missing messages and
   contradictions. It cannot protect against someone rewriting the tools
   under the same account. Enforcing that boundary needs a separately
   controlled required check and protected deployment rights.

The shared documentation must explain the latest rule from a clean clone.
Only an authorized holder with private records can resume live work.
