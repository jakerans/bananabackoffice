# Slice 45: production edge cases

**45b's photo of the signed sheet is built (decision 244). The rest is a
plan, not built.**

From the first walkthrough on production
([walkthrough-2026-11-23.md](walkthrough-2026-11-23.md)): a subcontractor
taken off a job mid-project and a second brought in to fix it; the completed
walkthrough needs a photo of the walkthrough document, or is filled in the
app and shared by link. "Go ahead" (decision 240), but both parts turn on
money and on what a customer may open, which are Jacob's to decide first.

## 45a: a subcontractor replaced mid-job

**Today.** Work given out can be taken back at any time, with whose doing it
was and why, and given to someone else, even after work has started. But a
work package has **one payout**, and job costing, the after-payout figures
and the scorecard count only whoever has the package now. So after a
replacement the first subcontractor's work and pay disappear from the job's
costs, and they are never scored.

**Proposed,** as product-architecture.md 7.9 describes:

- Taking work back after it has started asks **what the first subcontractor
  is paid for what they did: all, part, or nothing**, with why. That amount
  is kept as theirs and counted in the job's costs.
- The rest of the work becomes a **completion package**: what is left to do
  or fix, its own days, its own payout, given out and scheduled like any
  package.
- Job costing counts both. Each subcontractor is scored on their own part.
- A manager's or Finance's approval for the first subcontractor's part pay,
  as a payout change needs today.

**Questions for Jacob (45a)**

1. **Who decides what the removed subcontractor is paid:** the Production
   Manager, or a manager only? *Recommended:* a manager, as for any payout
   change.
2. **"Partial" pay:** typed as an amount, or worked out as the original
   payout less what the replacement costs (7.9 says the second)?
   *Recommended:* typed, with the worked-out figure shown as a start.
3. **The removed subcontractor's scorecard:** scored for this job, and does
   being removed count against them by itself? *Recommended:* scored, and a
   removal that was their doing is a mark on their record.

## 45b: the signed walkthrough

**When this was written.** The walkthrough, punch list and the customer's signoff are
recorded by the Production Manager: who, how (in person, phone, text,
email), which day. Photos can be added to the walkthrough and to each punch
item. There is no signed document, and no page a customer can open.

**Two ways, as the note says:**

- **A photo of the signed paper.** The signoff asks for a photo or scan of
  the walkthrough sheet the customer signed. Small, and can be built as soon
  as question 2 is answered.
- **Filled in and signed in the app.** The walkthrough opens on the
  Production Manager's phone or tablet, the customer signs on the glass as
  they do the agreement, and a copy is emailed to them. Bigger, and it reuses
  what the agreement already does.
- **"Shared by link"** would be the first page in Backoffice a customer opens
  without signing in. That is a security decision of its own (what the link
  shows, how long it lasts), and is not needed if the customer signs on the
  Production Manager's device and gets the copy by email.

**Questions for Jacob (45b).** Questions 1 and 2 were answered as recommended
on 2026-12-02 (decision 244); question 3 is open.

1. **Which first:** the photo of the signed paper, or signing in the app?
   *Recommended:* the photo now, signing in the app next.
2. **Is the photo required** to record a signoff, or asked for?
   *Recommended:* required when the signoff is in person; asked for when it
   was by phone, text or email.
3. **A link the customer opens by themselves:** wanted, or is signing on the
   Production Manager's device with an emailed copy enough? *Recommended:*
   the second.

## The photo as built (2026-12-02, decision 244)

- **The Customer signoff dialog asks for the walkthrough sheet they signed:**
  a photo (JPEG, PNG or HEIC) or a PDF, up to 20 MB. In person it is
  required; by phone, text or email it may be left out; for a customer who
  is not fully satisfied it is not asked for.
- **It is shown on the signoff,** "Signed walkthrough sheet: ...", and opens
  by a short-lived link for anyone who may see the job. Attaching it is in
  the job's history.
- **Nothing is stored** when the signoff is refused.
- **Known limits:** one file for each signoff; it cannot be replaced or
  removed on the page, and one cannot be added later to a signoff recorded
  without it. The job's walkthrough photos still take more, after the
  signoff too.
- **Code:** `app/Actions/Projects/CompleteProject.php` (signOff),
  `app/Models/ProjectCompletionStep.php`,
  `app/Policies/ProjectCompletionStepPolicy.php`,
  `resources/views/pages/projects/⚡completion.blade.php`; tests in
  `tests/Feature/Projects/CompletionTest.php`. No database change.
