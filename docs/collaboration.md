# How We Work: Planning, Review and Approval

The standing agreement for how work on Backoffice is proposed, reviewed, approved
and built. It is short on purpose. What Backoffice is and the rules that never bend
are in [project-brief.md](project-brief.md); the canonical target direction is in
[product-architecture.md](product-architecture.md); what is authorized and built
is in [roadmap.md](roadmap.md).

## Roles

| Who | Role |
| --- | --- |
| **Jacob** | Product owner and final decision maker. Only Jacob's approval authorizes a step, a merge, or any change to staging or production. |
| **Implementation agent** | Works in the connected repository: proposes, builds only what Jacob approved, tests, reports, and stops. Tool or repository access grants no product authority. |
| **Review partner** | Helps Jacob review product, architecture and implementation evidence. It may inspect connected sources when Jacob provides access, but it has no authority to approve or change anything. |

Advice from any review partner or tool counts only when Jacob records it as his
decision, and not before.

## Standing staging authorization (2026-10-07)

Jacob authorizes the implementation agent to commit and push approved work,
merge completed and verified work into `main`, and allow its automatic staging
deployment without asking again. This includes the documentation branch
`docs/architecture-roadmap-reconciliation`. Use the connected Windows repository
`C:\Users\PC\Herd\backoffice`, its existing Git credentials, and origin
`https://github.com/jakerans/bananabackoffice.git`. Verify remote commits and the
relevant CI results before reporting completion.

This is release authority for approved scope, not feature approval. Navigation
planning is approved; navigation implementation still requires Jacob's explicit
approval. Do not force-push, deploy to production, destroy important data or expand
feature scope without his approval. These limits supersede earlier per-checkpoint
merge/staging confirmation requirements; all testing and review requirements stay.

## The record

- **The approved documents in `docs/` are the canonical record:** the roadmap,
  decisions, permission model, navigation map, security notes and the current
  checkpoint plan. [README.md](README.md) lists them.
- A decision made in conversation becomes part of the record when it is written
  into those documents. After that, the documents are the record and the
  conversation is not.
- A newer explicit decision from Jacob supersedes an earlier proposal where they
  conflict. It is written into the documents in the same change that acts on it.
- If two documents disagree and no decision settles it, stop and ask. Do not
  guess.

## The workflow

**Quality work, 2026-12-18.** Jacob approved phase-level review for the
[quality plan](quality-plan.md) and authorized Phase 1 (Q01–Q05).
On 2026-12-19 he authorized Phase 2 (Q06–Q09), Phase 3 (Q10–Q12)
and Phase 4 (Q13–Q14) under the same rules. Within
an approved phase, work may proceed in parallel without a review stop after
each lettered step. Verify each change, integrate the phase, run the full
checks below and report at its boundary. Stop for unresolved decisions that
affect the work, paid infrastructure, production changes and actual recovery
operations. Independent approved work may continue. A subsequent phase still
requires approval. The usual workflow below applies outside the quality plan.

For each meaningful checkpoint or step:

1. **Read first.** Read the relevant product-architecture sections, roadmap,
   decisions, permission and navigation rules, security notes and checkpoint
   material for the paths in scope. Use incremental context; do not reread or
   re-audit unrelated material without a change-driven reason.
2. **Do not ask Jacob to repeat** a decision those documents already hold.
3. **Unresolved decisions stop the work.** If the step needs a product or
   architecture decision that is not recorded, write a concise planning report to
   [review/current.md](review/current.md) and stop before implementation.
4. **Jacob reviews,** with ChatGPT if he chooses, and returns only the decisions.
5. **Build only the approved step.** Nothing from the next one.
6. **Run the complete local check:** `composer test` (style, static analysis,
   every test).
7. **Push the working branch and confirm both GitHub jobs:** SQLite, and MySQL 8.4.
8. **Report:**
   - what changed;
   - tests and checks, with their real results;
   - architectural decisions made while building;
   - deviations from the approved plan;
   - known limitations;
   - decisions still needed;
   - exact browser-review steps, when a visual review is appropriate.
9. **Stop.** The next checkpoint or step starts only when Jacob says so.
10. **After a slice is merged, go back to the plan** (decision 122). Check the
    slice against [product-architecture.md](product-architecture.md) and say:
    what the plan describes in that area that was not built; what was built
    that the plan does not describe; and which part of the plan the next step
    comes from. The next step is proposed from the plan. Anything found
    missing is listed for Jacob to schedule or set aside, not quietly dropped.

## Review handoff

[review/current.md](review/current.md) is the one place a review is handed over,
so a review does not need a long conversational prompt.

- Claude Code updates it whenever a step needs product or architecture review:
  a plan awaiting decisions, or built work awaiting approval.
- It holds only what the review needs: the checkpoint or step, the objective, a
  summary of the proposal or the implementation, the decisions needed with their
  tradeoffs and a recommendation, and browser-review steps where they apply.
- It points at the canonical documents and does not copy them.
- It is written to be read by someone who cannot see the repository.
- When Jacob returns decisions, they are written into the canonical documents,
  and the file is then updated or cleared for the next review. Earlier handoffs
  stay in the Git history; there is no archive folder.

## Limits that speed never overrides

- **No secrets, ever, in a review file or any other tracked file:** no
  credentials, tokens, passwords or keys. **No customer personal information**
  either. Examples use fictitious people.
- Jacob is never asked to paste a secret into any chat. Secrets are entered by
  Jacob directly where they are used.
- **Branch discipline stays.** Work happens on an approved working branch, one
  step at a time. Completed, verified work may merge under the standing staging
  authorization above. Never force-push.
- **Staging may deploy approved work under that authorization.** Production
  deployment and destructive data operations remain unauthorized.
- **Testing, authorization and audit requirements are never weakened** to move
  faster. A check that was not run is never reported as passed.
