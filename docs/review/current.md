# Current Review

How this file is used: [../collaboration.md](../collaboration.md), "Review handoff".
No secrets or customer information belong here.

**Updated** 2026-12-30

## Contact Center and Twilio

**Product direction** LOCKED. Backoffice will run Banana's calls and texts
directly through Twilio. **Implementation** approved for the read-only
connection to the existing subaccount. Live routing stays as it is.
See [Jacob's direction](../decisions.md#contact-center-and-twilio-2026-12-29)
and [Contact Center and Inbox](../product-architecture.md), sections 4.2–4.3.

Backoffice gives one setter a lead, opens the device phone and records
outcomes manually. Keep its three queues, location access, calling hours
and contact history. A sent text or voicemail alone never counts as a
conversation. A provider callback and a setter's disposition must count as
one attempt.

**Verified December 29.** The local Backoffice command and owner page
both verified all six lines directly with Twilio. All six local lines
are in HotProspector Sub-Account, shared with other businesses. Albuquerque
has two and Four Corners has four, one in cooldown. All six point voice
and SMS at Monumental OS. Their shared Messaging Service has 24 senders,
a verified campaign and per-number reply routing. Twilio has standard
opt-out handling. Monumental also records opt-outs.

The separate 877 brand line forwards calls to Albuquerque. Its SMS route
points to CallHooks and Twilio flags registration as required. Leave it
out of the local texting setup.

**Owner review.** Open Company → Settings → Integrations → Twilio.
Without credentials, expect a setup notice. On a configured server,
choose **Check connection**. Expect two Albuquerque and four Four Corners
rows, identified only by their last four digits. Verify the summary
confirms Monumental routing. Repeat at phone width. No call, message or
change to Twilio should occur. Check that a Call Center Agent cannot open
Integrations. The server equivalent is `php artisan backoffice:twilio-check
--no-interaction`. A successful check verifies configuration only.

**Before switching.** Reconcile conversations, outstanding callbacks,
assigned numbers, cooldowns, consent and opt-outs. Test inbound calls,
voicemail, SMS replies and missed calls. For each line, stop competing
Monumental activity, switch routing, verify both directions and have a
tested way back. Handle the 877 line separately. Leave other businesses'
numbers and shared settings alone.

### Setter qualification · for review

**Direction.** [Qualify in the workspace and check coverage across
locations](../decisions.md#setter-qualification-and-coverage-2026-12-30).
Use a Facebook inquiry with only a name, email and phone in practice.
Keep missing facts unknown. Manual intake still requires service and
size under decision 41. An automatic inquiry needs a path to collect
those later without inventing either.

**Suggested conversation.** Ask what needs painting, the job ZIP and
full address, surfaces and quantities, condition and equipment, desired
timing and whether the customer wants a prioritized day or a price
for the complete scope. Apply the section 8 restrictions before offering
a painter. Keep booking disabled until the location and the existing
qualification requirements are satisfied.

**[New Mexico is one location](../decisions.md#location-and-territory-assignments-2026-12-30).**
Assign GMs to locations and project managers and sales reps to territories.
A rep can cover several territories.

#### New Mexico ZIP assignments

Monumental OS has two active Banana records. Each has one manual list
named “New Territory” and one active salesperson assignment. The lists
contain 68 distinct ZIPs with no overlaps or blocked ZIPs. The four groups
below use ZIP prefixes and coordinates. Jacob approved the split and
the local setup has all 68 ZIPs.

| Territory | Monumental source | Backoffice coverage | Count | ZIPs |
| --- | --- | --- | ---: | --- |
| Albuquerque | ABQ | Full service | 37 | 87001, 87004, 87008, 87015, 87022, 87031, 87032, 87042, 87043, 87047, 87048, 87059, 87060, 87061, 87068, 87101, 87102, 87104, 87105, 87106, 87107, 87108, 87109, 87110, 87111, 87112, 87113, 87114, 87116, 87117, 87120, 87121, 87122, 87123, 87124, 87144, 87151 |
| Santa Fe | ABQ | Full service | 7 | 87501, 87505, 87506, 87508, 87535, 87552, 87573 |
| Durango | 4Corners | Full service | 13 | 81121, 81122, 81137, 81301, 81303, 81321, 81323, 81326, 81327, 81328, 81330, 81334, 81335 |
| Farmington | 4Corners | Full service | 11 | 87401, 87402, 87410, 87413, 87415, 87416, 87417, 87418, 87419, 87420, 87421 |

**[Santa Fe has full service](../decisions.md#territory-coverage-rules-2026-12-30).**
Monumental marks the seven ZIPs above as [large jobs only](https://github.com/jakerans/monumentalos2.0lar/blob/main/app/Models/Client.php#L1500-L1517).
Backoffice uses full service for all four. No live routing has changed.

**Browser review**

1. Open Call Queue → Territory Manager. Switch the header to New Mexico.
   Verify that Territory Manager stays open and shows four territories.
   Expand Santa Fe and verify the seven ZIPs. Edit shows coverage, rosters
   and status. Cancel to leave the configuration intact.
2. Start a practice run in Call Queue. The Facebook lead starts without
   an address. Enter a fictional address, then try 87501, 87110, 81301
   and 87401. Check the matching territory and try an unlisted ZIP.
3. Choose a size and start the simulated call. Confirm a valid match allows
   an estimate. Large jobs only requires Large and excludes painter days.
4. The real queue preview never saves the typed ZIP. Actual booking checks
   the saved property, location, size and territory sales roster. The
   initial rosters are empty pending staff assignments.

### Setter workspace layout · practice review

[Jacob chose estimate times and a compact performance and rewards strip](../decisions.md#setter-workspace-layout-2026-12-30).
Use Marketing → Contact Center → Call Queue → **Practice workspace**.

1. Try **Focus mode** and Escape. Check the customer, project, conversation
   and **Book** panel. Try **Script** and **My shift** while writing a
   fictional note. Confirm the note survives switching tools and hang-up.
2. On the first Facebook call, choose **Painter for a Day** beside
   **Estimate**. Enter a fictional job address, ZIP 87501 and **Small**.
   Confirm the scope and customer expectations. Pick a day, **Hold
   painter day**, then **Simulate deposit**. Verify the painter count
   changes independently of estimate visits. On the text reply, try a
   different day and keep the callback. Check that its booking is
   visible during the promised call.
3. Repeat on a phone. Try **Release day** or let the five-minute sample
   hold expire. Cabinet work should only offer an estimate.

The rehearsal uses fictional openings on the next three weekdays in
Mountain time. No shared calendar, painter assignment, payment, XP or
loot award is involved. The live queue and Twilio routing are unchanged.

### Activity engine · first build

[Jacob approved priority and explicit callback resolution](../decisions.md#contact-center-activity-list-2026-12-30).
The reference is Monumental OS Workstation, revision `d8e268166`.

**Review with fictional details only**

1. Check Settings → Contact Center → **Calling rules** → **Practice
   auto-dial**. The company delay accepts 0–60 whole seconds. The default
   is 3 seconds. Zero leaves all practice calls manual.
   Open Marketing → Contact Center → Call Queue → **Practice workspace**.
   Start practice. Choose **Pause** during the countdown and wait past
   the delay. Choose **Start practice call**, **Break after wrap-up**,
   then **End practice call**. The minute starts at hang-up. Add a
   fictional note and choose **No answer** before the minute ends.
   Check the note and after-call time in history. Resume and let the
   missed call start automatically. End it and wait past one minute.
   Verify the timer shows time over and the same customer stays open.
   Save the outcome. Check that the text has no countdown.
2. On the text, type a fictional reply and choose **Simulate failure**.
   Refresh and check that the draft and callback note remain. Choose a
   future time and **Book practice estimate**. Keep the callback to see
   it next, or explicitly resolve it to continue with the other callback.
   Try **Retry practice reply** on another run.
3. On the next regular call, open **Skip with a reason**. Verify the
   countdown stops and closing the picker leaves manual dialing available.
   Finish the remaining activities. Check the outcome, first action time,
   total time and break duration in the practice history. Repeat on a
   phone. Starting another run replaces only your own practice history.
4. With fictitious Backoffice leads and within local calling hours,
   choose **Start guided queue** on the ordinary Call Queue. Log an
   attempt, check the next lead and try **Pause after this activity**.
   On a due callback, log a call, then verify the note remains. Open
   **Resolve callback**, cancel, then reschedule or resolve deliberately.
   This view updates real Backoffice records. Avoid customer phone links.

**Limits.** Guided work uses the existing hold and logs. It can show
the appointment card for qualified leads. Practice stores one encrypted
run per user, apart from customer data. Only practice has simulated
inbound calls, texts, aged work and shift timing. There is no live
Twilio delivery, inbound routing change, payroll change or reward award.

## Staff workspaces, phases 5–11

Use fictitious records only. [Scope](../decisions.md#staff-workspaces-and-automation-review-2026-12-29)
and [access](../permission-model.md#staff-workspaces-2026-12-29).
Staging mail is real. Skip invitations, invoice delivery, external
posting and payment submission.

1. **5 · Staff layout.** On desktop and phone open Company → Settings
   → Users and Access. Search a role or location and compare the count
   with the rows. Try no matches, clear the search and open Manage.
   Check keyboard focus and the same row's actions. Check
   the Performance and Audit Log filters at both widths.
2. **6 · Customers.** Filter Customers, open a customer and choose
   Customer details. Follow a visit, an estimate and a job. Check the
   job balance against Payments. In Activity & notes check the timeline,
   Communications and Photos & files. Repeat with a limited role.
3. **7 · Dispatch.** Filter Calendar by estimator. On a phone check all
   seven weekdays in Month, open a visit and use the Sales calendar
   return link. Verify the date, view, location and estimator. Check both
   years on a week spanning New Year in Calendar and Schedule. Compare
   a crew's week with its month and check a multi-day overlap. Drag
   an unstarted booking by its name, crew or grip. Check the proposed
   dates and cancel. Repeat with Reschedule and Escape. Check focus,
   refresh without reopening, then return to the same filtered schedule.
   On a job needing a crew, choose a subcontractor with unknown crew
   size and immediately cancel. Check the dialog stays closed. Repeat,
   waiting for the warning, and check Cancel stays in place.
4. **8 · Money.** Search Receivables by job or invoice number. Try
   opening a previous row immediately, then replace the search. Check
   rows stay unavailable until they match the latest filters. Open a
   partially paid job and compare confirmed, pending and remaining
   amounts. Return to the filtered queue. Review the signed deposit
   guidance and the separate handoff and deposit requirements.
5. **9 · Field work.** On a phone open Schedule → My jobs today. Check
   the address, arrival contact, scope, daily update, blockers, photos
   and the work order. Compare the staff view with Crew copy. Check
   completion and signoff on a finished job.
6. **10 · Automation.** Open Contact Center → Automations. Compare
   the example calls with Calling rules. Choose an event, edit hours and
   message, use `{first_name}`, save the draft and reopen it. Delivery
   remains off. Under the bell open View history and filter by Jobs.
7. **11 · Reporting.** Open Executive Board, switch comparison columns
   on a phone, then Explore reports. Verify the chosen location and
   month in both directions. Compare Sales and Marketing totals, expand
   More figures on a phone and scroll to the rightmost desktop metric
   with row labels still in view. Switch to crew scorecards. Check
   current backlog separately from period results and review balances
   with Finance access.

### Decisions for later activation

- **Crew access.** Should painters sign in directly? The current staff
  screen and external crew copy work within existing access. Separate
  painter accounts would require assignment, revocation and document
  access rules. Recommend assignment-only access with an expiry before
  any outside login is introduced.
- **Customer delivery.** Choose channels, consent and suppression rules,
  sending windows, repeat limits and approved copy before enabling any
  new reminders. Recommend validating one transactional reminder first.
  Drafts have no sending capability. Existing staff notices and approved
  communications run under their current rules.
- **Payments.** Keep checkout on the separate invoice. Provider onboarding,
  sandbox posting and settlement verification remain prerequisites to
  any new live payment path. No additional processor is enabled.

## Historical QuickBooks import

**Release review, 2026-12-29.** Jacob approved the [Livewire patch and
production release](decisions.md#historical-import-release-2026-12-29).
Check the [security notes](security-notes.md#livewire-pagination-2026-12-29)
and verify the installed version after deployment. Keep imports in the
review queue. The source companies remain distinct from the operating
locations. Confirm the count on Home against the pending filter and
verify the original source totals before making classification decisions.

[Decision](../decisions.md#historical-quickbooks-import-2026-12-28) and
[access](../permission-model.md#historical-quickbooks-import-2026-12-28).
Backoffice accepts normalized USD invoices and expenses from October 2026
onward. The private export stays outside the repository and staging.
Source codes are stable aliases for the original files. They cannot
authorize a live posting. An exact replay skips previously imported rows.
A changed original stops the batch for investigation.

**Staging review using fictitious records**

1. As company Finance or Owner, open Finance → Reports → QuickBooks
   history. Download Example file. Select it, preview and cancel. Check
   that no rows were saved. Preview again and import the sample once.
2. Check Home → Review classifications. Follow the link, filter by
   October 2026 and review the expense. For the sample, enter a transfer
   reference and supporting explanation. Verify the saved review and
   confirm that the invoice is still pending.
3. Check the October Monthly close warning. Review the sample invoice
   using Already recorded with a reference and evidence. Verify the
   warning and Home task disappear when no pending records remain.
   Return one item to pending and inspect both reviews.
4. Preview the same file again. Verify zero new rows. Change an amount
   and its control total and confirm the conflict stops the preview.
   Local Finance and location managers should have no access.

**Next decision for existing QuickBooks postings**

The normalized list lacks ledger splits, verified company bindings and
current versions. It cannot establish which account to replace. I recommend
a separate sandbox step to fetch the original expense, compare each line
and require independent Finance approval of the proposed account change.
Update only the reviewed line in the original company and read it back.
Route changed, reconciled, closed or ambiguous records to Finance.
Keep transfers, payroll, tax, splits and invoice corrections outside
automatic updates until their handling is approved. Live writes and
production rollout require separate approval.

## Monthly close and period locking

Jacob approved the [five compatible dependency fixes](../security-notes.md#monthly-close-dependency-review-2026-12-28)
and retesting before staging.

[Close rules](../decisions.md#monthly-close-and-period-locking-2026-12-28)
and [permissions](../permission-model.md#monthly-close-2026-12-28).

**Trial result.** The automated November 2026 rehearsal used fictitious
transactions, an independently entered test snapshot, two job closes,
a matched $12 purchase, $780 of imported payroll and a $600 corporate
accrual. Revenue of $4,000 and $2,000 split the accrual $400 and $200.
After $2,000 total direct costs, Albuquerque finished at $2,288 and Four
Corners at $320. The company result of $2,608 matched the synthetic
QuickBooks figure. No real period was locked.

**Staging walkthrough using test data only**

1. Sign in as Owner or company-wide Finance. Open Finance → Reports →
   Monthly close. Select a completed test month. Verify both offices and
   the company total. Inspect any missing statements or payroll checks.
   Opening a month or running checks saves nothing.
2. Use the linked pages for bank and processor statements, signed job
   costs, payables, payroll imports and estimates. Compare each source with
   its independent ending balance. An unsettled ACH requires evidence,
   an active reviewer, a clearing date and a matching transit reference,
   amount and office. Verify a stale match or overdue item blocks closing.
3. Record each checklist review with a due date and evidence. Document
   any grouped transaction separately under cash. Request GM approval for
   a fictitious timing exception. Only the chosen office's manager should
   see the note in Home → Location profitability. Enter evidence and
   confirm there. Return to Finance, refresh and record the GM review.
4. Finalize variable compensation in Payroll for the test period. Recheck
   Finance after any change. Compare profit after corporate overhead with
   the shared accrual report's net income. When the snapshot is unavailable
   enter a test company total and cite the source. Try a one-cent gap with
   zero explained. It must fail. Investigate the gap before completing the
   comparison. Confirm no payroll only for an actual zero-payroll month.
5. Select Lock month and check Cancel and Escape. Only confirm in a
   disposable test period. The lock is permanent. Check Final on the P&L
   and CSV, including the GM view for one office. Check a range containing
   an open month shows Partially final. Verify earlier figures stay fixed
   when Finance approves a late bill and the current month includes it.

**Remaining validation.** No paired real Backoffice month and accounting
records were available in the local workspace or the company Monthly
Close folder. Keep live records out of staging. Before relying on a real
close, run the read-only review against one fully populated month in the
authorized company environment. Check the inventory of accounts, job and
payroll coverage, any manual evidence and the shared QuickBooks net income.
The workflow can check supplied records and arithmetic. It cannot detect
an omitted account or verify a reviewer's explanation independently.
No further product decision is needed for this implementation.

## Accruals and reversals

[Decision](../decisions.md#monthly-accruals-and-reversals-2026-12-24)
and [access](../permission-model.md#accruals-and-reversals-2026-12-24).

**Staging walkthrough with fictitious data**

1. As Owner or company-wide Finance, note November 2026 management profit
   for a test Location. Open Finance → Reports → Accruals and reversals.
   Select November 2026, Location, Other incurred overhead, the test
   office, $300 and a unique test reference. Enter “November service
   received, invoice pending” as evidence.
2. Choose **Review accrual**. Check the office, month and amount. Try
   Escape and Cancel, then review again and approve. All open shows the
   estimate. Check the evidence and retry the same reference. The duplicate
   should fail. November location profit before corporate overhead should
   fall $300 with no change to gross profit. Check the downloaded P&L.
3. Use an approved test expense of $315 dated in December with the same
   reference and office. On All open, check the match hint. Verify the
   source, then choose **Reverse accrual**, select December 2026 and
   enter the bill reference and explanation. In Month activity inspect
   both dates, actors and evidence. November retains $300, December adds
   $15 net and the combined period includes $315. No second reversal
   is possible. If the bill was already approved before step 1, review
   both entries together and confirm once instead.
4. With a separate fictitious payroll estimate, check an import paid in
   December that records November office pay. Reverse the estimate in
   November. Only actual payroll should remain. Without an actual, use
   the original month to withdraw a test estimate with an explanation.
5. Preview a Project estimate with an open test job ID. Check the office.
   A direct accrual affects gross profit until offset against actual job
   costs. Corporate entries instead change the monthly revenue allocation.
   A GM or local Finance role must be denied the shared page. Their reports
   must exclude references, evidence and other offices' details.

**Limits and next review.** Use a distinct reference for each cost at
each destination, including a correction after reversal. Enter separate
estimates for separate expected bills. Reversals are full, never partial.
Finance must verify each reference and reverse open estimates when actuals
arrive. Different references or an omitted reversal can double-count costs.
Check for later changes to the underlying records. These adjustments
never post journals, issue payments or change payroll and job approvals.
Tests use synthetic data. No additional decision is needed for this step.
See [monthly close](#monthly-close-and-period-locking) for finalization.

## Payroll imports and labor allocation

[Decision](../decisions.md#payroll-imports-and-labor-allocation-2026-12-24)
and [access](../permission-model.md#payroll-imports-2026-12-24).

**Staging walkthrough with fictitious data**

1. As Owner or company-wide Finance, open Finance → Payroll → Payroll
   imports. Expand **Prepare the CSVs and check employee IDs**. Choose
   a fictitious employee with a test payroll ID. Use their pay page to
   set one if necessary. Use the two office IDs displayed on the page.
   Never upload a real payroll file to staging.
2. Download both CSV templates. Keep their headers. Replace DEMO with
   the test payroll ID and 11 and 22 with the displayed office IDs.
   Keep IDs as text so leading zeros survive. Add this earnings row.

   ```csv
   DEMO,2026-11,1000,90,10,0,
   ```

   Add these rows to the allocation file.

   ```csv
   DEMO,2026-11,office,11,60
   DEMO,2026-11,office,22,40
   ```

3. Select Gusto, use a unique test run ID, work dates November 16–30,
   2026 and payment date December 2, 2026. Upload both files. Preview
   with $1,099 and check the rejection. Correct the control total to
   $1,100. Preview should show $660 and $440 with no changes to reports.
4. Choose **Approve allocation**. Check Cancel and Escape, then confirm.
   Open Finance → Reports for November. Location payroll increases by
   $660 and $440. Profit before corporate overhead falls by those amounts.
   Check that repeating the run as QuickBooks Payroll is blocked.
5. View the original allocation in history. Without matching statements
   the comparison is empty. For a completed pay month, optionally compare
   a Payroll totals source with a negative $1,100 entry on the pay date
   and the same reference. The difference should be zero. A separate
   QuickBooks source with a negative $1,095 should show a negative $5
   difference. Neither changes the allocation or clears an exception.
6. Reverse the import with a reason. Check the original run remains in
   history and November results return to their starting values. Select
   QuickBooks Payroll and preview a replacement. To check direct labor,
   replace the office rows with job rows using two open project IDs and
   actual test hours. The preview allocates by hours. Approved job costs
   affect open budgets and forecasts, then profit at job close.
7. Verify a GM, PM and local Finance cannot open the imports URL. The
   management view contains totals and no employee breakdown.

**Pilot limits.** Finance maps reports to UTF-8 CSVs, up to 5,000 rows
and 2 MB per file. Use one allocation method per employee per earned
month. Split cross-month earnings from actual records. Include any net
Backoffice variable pay and its finalized period explicitly. An omitted
commission inside gross cannot be detected from the total alone. Review
the employee breakdown and manual labor offsets before approving. Correct
conflicting or overlapping runs before retrying. No provider connection,
payroll execution, journal posting or automatic statement clearance.

Only synthetic data has been tested. Verify the current provider and
compare a completed run with source records before relying on the figures.
See [accruals and reversals](#accruals-and-reversals) for handling a
payroll estimate when the approved import arrives.

## Reconciliation pilot

[Approved decisions](../decisions.md#reconciliation-pilot-and-cost-attribution-2026-12-24)
and [access](../permission-model.md#reconciliation-2026-12-24).

**Staging walkthrough with fictitious data**

1. Sign in as Owner or company-wide Finance. Open Finance → Reports →
   Reconciliation. Choose November 2026. Add a Bank account source with a
   test nickname. Check that a missing statement is shown. The source is
   expected each month from November onward.
2. Choose CSV template. Use the following fictitious rows with those headers.
   Use UTF-8, one line per transaction, signed dollars and unique stable IDs
   from that source. Leave reference empty if the match reference is unknown.

   ```csv
   date,id,description,amount,reference
   2026-11-08,demo1,Test deposit,300.00,
   2026-11-09,demo2,Test supply purchase,-75.00,
   ```

3. Enter opening $100 and closing $324.99. Preview should reject the
   difference. Correct closing to $325, preview and confirm. Both entries
   need review. Repeating the same file must leave both unchanged.
4. Review the charge, assign its office, Finance owner, due date and next
   action. For a verified transfer in transit record the evidence and clearing
   date. Check overdue follow-up by using a past date after the entry.
   Review history should retain each decision. Return to All activity.
5. In another test source of the appropriate type, use the exact date,
   signed amount and reference of a known approved test expense or confirmed
   payment. Check attribution. Equal amounts alone must stay open. An
   unsettled ACH cannot be matched as cleared. A later reversal must
   surface a changed match. Verify that a GM and local Finance cannot
   open this shared workspace directly.

**Boundaries.** Compare each account separately, including the opening and
closing balance and totals by office. For an activity-only source use zero
opening and the independently verified signed net activity for closing.
The normalized format takes up to 5,000 rows and 2 MB per month per source.
Replacing an import requires a reason and a fresh preview. The prior version
is retained, and the new version needs fresh review. The pilot keeps
transaction details and review notes encrypted. Never use real bank or
personal payroll data in staging or commit statements to this repository.

Only synthetic data has been tested. Real account coverage, a historical
trial against a completed month, and the provider-specific formats remain
unverified. Grouped deposits, fees, payroll totals and transfers need
manual evidence. The workspace does not post to accounting or finalize
the P&L. See [payroll imports](#payroll-imports-and-labor-allocation)
for comparing payroll totals by reference.

## Financial reporting in Backoffice

[Approved rules](../decisions.md#financial-reporting-in-backoffice-2026-12-23)
and [access](../permission-model.md#management-profitability-2026-12-23).

**Review on staging with test records**

1. As Owner or company-wide Finance, open Finance → Reports with **All my
   locations**. Choose a month with closed jobs in both offices. Check
   before and after profit, margins and the prior period. Expand Monthly
   results, Financial closes and corrections, and Open-job forecast today.
2. On Home → Purchases and expenses choose **Corporate expense**. Enter a
   fictitious vendor reference, date in that month, category, amount and
   receipt. Verify the amount is awaiting review. Have a different
   company-wide Finance reviewer approve the test expense. No sync is
   needed to test profitability.
3. Return to Reports. For example, with $300,000 and $150,000 in closed
   revenue and $23,000 shared overhead the shares are $15,333.33 and
   $7,666.67. Before-profit of $68,000 and $34,500 becomes $52,666.67 and
   $26,833.33. Company profit is $79,500. Selecting one office must keep
   its share. Check Download P&L and expand Overhead by category and receipt.
4. Compare the accrual snapshots and dates. With both offices mapped and
   complete data, compare the tagged subtotal, full shared company and
   residual after posted corporate costs. A missing month must flag the
   gap. An unexplained amount must never become overhead automatically.
5. As a GM open Home → Location profitability. Check the local share, jobs,
   receipts and CSV. Other offices, corporate receipts, accounting and
   payroll must stay private. PM job permissions remain unchanged.

**Coverage.** Whole months include any month touched by the date filter.
Management results remain preliminary. Unlinked payroll, book-only entries
and missing or unreversed estimates can cause differences. The forecast covers
known commitments before first close. The nightly read covers this month
and last. Earlier shared months need snapshots. Posting stays sandbox-only.
No live mappings, accounts or financial records were changed by this build.

The next reporting work under architecture §§9.7–9.8 and 10.7 includes
payables, payroll coverage, month-end review, balance sheet and cash flow.
It needs separate approval.

## Banana estimating on staging

Jacob approved the three estimating phases for a staging walkthrough.
Use fictional records. Staging can send real email. Use Preview and
cancel before sending or signing unless testing with an approved mailbox.

1. Open Sales Center → Estimates. Filter by Draft and sort by Value.
   Open an estimate, switch between Estimate, Work Order and Notes, then
   return to the same list. Check the sidebar and phone menu.
2. In Sales visits, open a priced estimate. Check its room, line item,
   options and total. Open Send and choose To. Close the picker with
   Escape. Check that focus returns to To and the draft remains open.
   Cancel Send.
3. Open Preview/Accept, check Terms, then Exit Preview. Follow the return
   link to the same visit. Download the estimate PDF from the editor and
   compare the prices and terms. Use an authorized test link for online
   option review, Draw, Type and customer print. Stop before acceptance.

## Payments on the Customer page

[Approved consolidation](../decisions.md#one-customer-screen-for-job-tasks-2026-12-24),
first step. Use fictitious records on desktop and phone. No need to send
an invoice, collect money or change a payment.

1. As Finance, find a customer with two jobs and an outstanding deposit
   in My work today. Open the job by name. Check the job number and address,
   then open **Payments**. Return to **My work today**.
2. Choose **Prepare deposit invoice** or **Check deposit balance** for
   that job. Verify the same Customer page opens with one stage bar,
   separate handoff and deposit status, and the invoice controls in view.
3. Choose **Sales handoff**, then **View payments** on a held job. Verify
   the selected job remains the same. Switch jobs and check the first
   job's invoice is absent.
4. Filter **Finance → Receivables**, open an invoice or pending approval,
   and check the exact row and the return to the same filters and page.
5. As Production, review a submitted handoff under a deposit hold. Verify
   the job cannot be taken and Finance approval controls are absent.

## Remaining job tools on the Customer page

Use sample jobs on desktop and phone. These checks require no approvals,
charges, sends or edits to real records.

1. Open **Finance → Job costing**, select a location and a job. Check
   the job number, the highlighted Job costing tool and the return to
   the filtered list. Switch to Payments, then back to Job costing.
2. Open a pending adjustment from **Finance → Receivables**. Check
   the amount, the selected customer and job, and the return to the
   filtered page. As Sales, confirm Job costing is absent.
3. Choose **Production → Warranty**, select a location, then open a case.
   Choose **All warranty cases** and reopen it. Verify the job number and
   return to the same location.
4. Open a saved Project link. Check **Job details**, **Change orders**
   and **Brand Ambassador**. Open **Sales handoff**, **Production** and
   **Completion**. Check there is one stage bar and no second next step.
5. In Production, open a crew work order. In print preview verify the
   customer navigation and staff controls are absent. Cancel printing
   and return to the crew. Switch jobs and check the first job is gone.

## Staff design, Phase 1 (2026-12-28)

[Approved direction](../decisions.md#staff-and-homeowner-design-direction-2026-12-28).
The staff menu and Home use the signed-in person's permissions. The
schedule covers assigned visits and crew starts. The Leads summaries
use the existing work lists. The individual inquiry opens as a page.

**Desktop and phone review with fictional data**

1. As a setter, select a location. Open Home and follow an assigned
   priority. On a phone, open Menu to reach search and shortcuts.
2. Open Leads, choose All leads, search and select a source. Sort by
   name. Open one of two inquiries for the same customer.
3. Check the lead number, owner, original request, contact and property.
   Save a staff note, log contact, review qualification and book a visit.
   Check recent activity and use Back to leads to verify list context.
4. Open the customer's Lead stage. Switch inquiries and verify the other
   inquiry remains unchanged. As the assigned estimator, check the visit
   in Sales visits and on Home for the booked day.

## Estimate visit through production, Phases 2–4 (2026-12-28)

[Approved rollout](../decisions.md#staff-and-homeowner-design-direction-2026-12-28).
Staff work stays on the existing lead, visit, estimate and job records.
The presentation, agreement and deposit instructions use the homeowner
design. Pricing, access, audit, signature and production release rules
are unchanged. No migration or new integration is required.

**Desktop and phone review with fictional records**

1. As the assigned estimator, open Sales → Sales visits → Start visit.
   Verify the appointment time, property and project brief. Save a staff
   note, then complete Discovery. Open Job stages to inspect the timeline.
   Under Notes & photos, switch between estimates on the visit. Check
   the four latest option files and their audiences. Manage estimate
   photos opens that same option. Room files stay with their rooms.
2. Select Build estimate → New Estimate → Interior → Empty Quote. Add
   a room, dimensions, surfaces, prep and an extra. Check the price
   breakdown and photo visibility. Reopen the estimate from Sales visits.
3. From a filtered Estimates list, select Present. Go to signing, back
   out and check that the filters and appointment survive. Repeat from
   Sales visits. Check the included work, choose an extra and compare
   the total and deposit. Continue to the agreement and review the
   signature and confirmation on a test record. The existing deposit
   invoice is separate. Signing does not collect money.
4. Complete the visit report and sales handoff. Use a sample job with
   a cleared deposit to check Production → Production jobs. Review the
   handoff, take the job, check colors and schedule the crew.
5. In Production, try the links to colors, schedule and readiness. On a
   two-crew job, use Field log and Work order for the second package.
   Check that both open the chosen package. Compare Staff workspace,
   Crew copy, Phone view, print and Delivery history. Staff record a
   delivery after sending the document externally. Return to the job
   and check field updates, completion and closeout.

The design uses the actual included scope and extras. A job can have
multiple work packages, each with its own full work order. The printed
crew document and PDF keep the approved content.

**Release coordination, December 29.** The [initial branch audit](https://github.com/jakerans/bananabackoffice/actions/runs/52443561690)
flagged [Livewire 4.4.13](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p).
Jacob assigned the update separately and asked for this rollout to
continue in parallel. This branch uses the same 4.4.14 lockfile as
the historical import work. Both local Composer audits and the npm
audit passed. Verify the combined build, full suite, both database
jobs and dependency audits before staging. Production remains separate.

## Customer journey

Use an isolated test location, synthetic contacts, a local mail sink and
disconnected payment, accounting and messaging providers. Run on a phone
and desktop. Give each role only its task and start at Home.

1. As a setter, find a returning customer, create another inquiry, qualify
   and book a visit. Check the assigned rep and leave the old inquiry alone.
2. As that rep, open the visit, capture discovery and price $1,550 of work
   plus optional doors at $290. Check the report guidance before sending.
   Record the visit and send the estimate to the test mailbox.
3. As the guest, select the doors, review the $1,840 total, consent and
   sign. Check that the receipt explains the $920 deposit and no charge.
4. Return as the rep. Save and resume the handoff, then submit it. Confirm
   Production can read the selected work and cannot take a held job.
5. As Finance, open the deposit task and record a $920 test invoice.
   Check a pending check needs a different authorized approver and never
   prompts duplicate collection. Approve it as that second reviewer.
6. As Production, review the matching scope, take the job and find the
   promises, timing and welcome call. Stop before contacting anyone.

Record time, wrong turns and help needed for each role. The first-time
staff target is 15 minutes unaided with no wrong job or unauthorized
action. Automated scenarios and rendered comparisons leave the human
trial open.

## Purchasing and shared books

[Approved scope](../decisions.md#shared-books-and-purchasing-foundation-2026-12-23).
Use synthetic data, two separate operating Locations and one Intuit sandbox
company. No live money moves. Keep Square paused.

1. As Owner, enable location tracking in the test company and create two
   locations. In Settings → Integrations, connect the company to Albuquerque
   once. Choose **Share company**, select its tracking location and map Four
   Corners to the other. Cancel first, then reopen and save. Confirm both
   display the same company and different location labels. A second company
   connection or historical accounting links at Four Corners require review.
2. As a Four Corners PM, open Job costing → Purchases and expenses. Request
   materials within the available budget. Confirm the PO and reduced balance.
   Request a second purchase above the remainder. Verify no second reservation.
3. As that GM, use Home → Purchases and expenses → GM decisions. Approve the
   second order and verify the original budget is unchanged. Confirm the
   Albuquerque GM cannot see it. Decline a different request to test refusal.
4. Record an order at a lower price with an invoice reference, a card
   nickname and a receipt. Confirm one job cost and the released difference.
   Enter a separate over-budget cost directly on the job. Declining its
   overrun must preserve the cost and flag it as disputed.
5. As GM enter a Location expense as an unpaid supplier bill with a due
   date. A duplicate vendor reference in the shared books must be blocked.
   A separate Finance reviewer approves after checking the evidence, then
   picks the sandbox vendor and accounts. Check the location in QuickBooks.
   Record a simulated bill payment there and use **Check QuickBooks** in
   Backoffice to verify the outstanding balance without a second bill.
6. Refresh both profit and loss reports for a month with different tagged
   amounts. Compare each against its own filtered QuickBooks report. Review
   untagged items separately before relying on combined figures.

### Limits

This first workflow closes an order with one actual purchase. One receipt
can support one job or overhead entry. Split receipts, partial deliveries,
supplier credits, external transaction discovery, automatic reconciliation,
automated account selection and live posting remain open. New job costs
flow through Purchasing. Existing costs are not bulk imported. Shared setup
does not migrate a prior company's transactions, create bank accounts,
activate Relay cards or change payroll. Provider connections come later.

## Payment foundation

Jacob approved [payment tracking and early ACH release](../decisions.md#payment-foundation-and-ach-returns-2026-12-23).
Backoffice tracks the job balance independently from posting to QuickBooks.
Finance sees returns and posting exceptions on Home and in Receivables.
Stripe remains deferred. Earlier reviews below remain separate.

### Browser review with synthetic data

1. As Finance, open a test job waiting on a $1,000 deposit with a completed
   handoff. Use a manually recorded test invoice without a live connection.
   In Payments, record $400 by card and $600 by bank transfer with different
   test references. Verify the deposit clears and ACH shows settlement pending.
2. Have the Production Manager take the job. As Finance, choose **Report ACH
   return**, cancel, and verify the receipt still counts. Reopen and confirm
   a simulated bank return. Expect $600 owed and the same manager. No refund
   or charge is sent. The original transaction stays in the history.
3. Open Finance > Receivables. Follow the payment exception to the job.
   Record a $600 replacement with its own reference. Confirm reconciliation
   after checking the accounting correction. Either order works. Both steps
   clear the exception. Another location must see none of this job.
4. On a second test job, enter a failed Square attempt. Check that the
   balance stays due. Have a manager submit a funded lender installment and
   Finance verify it. Only the verified installment reduces the balance.

### Integration limits

- Square checks an existing payment ID, immediately and every five minutes
  while pending. Automatic matching requires a configured read-only Square
  connection, mapped location, matching USD total, card completion and
  Square reference `invoice-<Backoffice invoice ID>`. Missing connections
  use manual evidence. Verify sandbox behavior and check for another sales
  importer before enabling live sync. No checkout or card storage is added.
- QuickBooks checks open work and unsettled linked ACH every 15 minutes,
  with a daily check of paid invoices. Verify actual processor fields on
  the connected account. Missing evidence goes to Finance. A bank rejection
  reported only by email requires Finance to use **Report ACH return**.
  Finance checks the return in QuickBooks before confirming reconciliation.
- Keep existing refund, credit, tax, commission and production policies.
  No live payment, production deployment or Stripe integration is authorized
  by this review.

## PaintScout v2 and Banana estimating

The [disposable-copy review](../decisions.md#paintscout-workflow-comparisons-on-disposable-copies-2026-12-22)
adds Prepared by on desktop, a duplicate preview, separate Estimate and Work
Order media controls, batch confirmation labels and signature field guidance.
Use the local gallery's All steps menu to jump to the 33 revisited screens.
The 33 now include 20 same-step pairs and 13 amber entries for different
actions or outcomes. Same-step pairs can still differ in layout. The
[staff decision review](../decisions.md#paintscout-staff-outcomes-and-the-selected-recipient-2026-12-22)
matches seven more states by comparing the same contact choice and base
work. The live Accepted example came from staff. No customer signed it.
Banana's post-signing examples come from isolated tests.

The previous migration added optional encrypted decline reasons to
invitations. The new attachment migration adds an encrypted title and
description plus a revision counter. Back up before migrating. Rolling
back drops the labels and revisions. Keep invitation access closed if
restoring older file data. PDF downloads remain protected.

1. Open Sales, Estimates and a synthetic two-room draft. Compare Prepared
   for, Job Address and Prepared by. Open Duplicate in the row menu and
   in the editor. Verify Draft, date, job address and Cancel focus.
2. On an isolated draft, open Add Media, upload two test PDFs and verify
   neither is shared initially. Select the first, toggle Estimate, then
   Work Order. Select the second, verify Staff only and return to the first.
   Choose Select all. Both destinations should read (some). Choose Work
   Order, then inspect the second file. It should now go to the crew but
   stay out of the customer estimate. Choose Done, reopen and check both
   selections. Compare the customer preview and work order. Check a saved
   photo and a protected PDF.
3. Select two test drafts. Open Archive and cancel with Escape. Check the
   IDs, focus return and selection. Repeat for two archived test drafts
   with Unarchive. Only disposable test records should be used.
4. In a local test invitation, select the doors, check $1,822 and open
   Accept Estimate, Accept & Sign, Type. Inspect the hint, deposit,
   consent and Back. Close without signing. Open More, Decline Estimate
   and cancel. Reopen it and check that the earlier comment is blank.
   On a disposable local invitation only, enter a test reason and confirm.
   Check that the link closes, Activity shows the reason and the staff
   sales decision is unchanged. Never use a real agreement for this review.
5. Change the recipient on a disposable draft. After confirming, check
   the breadcrumb, title, Prepared for and sidebar. Reload and confirm
   the breadcrumb still opens the original account. Archive a line and
   switch between Area View and Substrate View. Check Archived (1).
6. On the isolated staff sale, open the expanded Activity panel. Check
   the recorded decision, name and amount. Verify the staff result has
   no signature. Open Work Order and switch Customer/Price to Crew/Hours.
   Bedroom and Hall total five hours. The doors remain separate and
   read-only. Compare the signed example separately in the gallery.
7. In Add Media, give one PDF a Title and Description. Select another,
   return to the first and choose Done. Reopen it and verify the labels,
   original download name and visibility. Check the work order, customer
   preview, email and Activity for the intended audience only. In an
   isolated mail test, verify Prepared by shows only the saved name.
   Edit a shared title, verify the previous invitation closes and check
   that restoring the title does not restore access.
8. As a rep who manages the sold estimate, open Work Order, edit Crew
   Note, save and reload. Check the audit entry for the actor and counts.
   Confirm the agreement, price and previously saved work package are
   unchanged. A viewer without management access cannot edit the note.

[Selected products, settings and email controls](../decisions.md#paintscout-selected-products-settings-and-email-controls-2026-12-22)
extend the directory, editor, templates, work order and delivery review.
No new dependency or permission is required. The contact migration below
is from the previous pass on this branch.

[Contact editing and agreement recipient](../decisions.md#paintscout-contact-editing-and-agreement-recipient-2026-12-22)
follow Jacob’s decisions. Prepared for opens the contact editor over the
estimate. The sidebar opens the linked account. Search covers active
contacts on that account. Creating a contact requires a relationship.
Banana keeps only the existing contact fields. Job Address edits the shared
property independently. Use Inquiry Address copies the original address
when available. The original inquiry stays unchanged.

A new migration adds a nullable contact reference, name and email to
estimates. Back up before migrating. Rolling it back loses those selections.
An explicit choice changes this estimate's recipient, closes prior links
and requires a fresh send. The signed agreement keeps the selected email
for future copies. Earlier agreements retain their prior behavior.
No automatic send, new permission or change to the approved terms.
Customers can go back to their selected options, read terms and return to
the signature. The total and signing controls stay accessible on phones.

The browser test caught a narrow-screen Cancel issue. Cancel now
clears and closes the editor together. Chrome checks opening, first-field
focus, the unchecked recipient choice, closing, cleared fields and focus
return at 320, 390, 768 and 1280 px.

Local verification passed 4,397 tests with 24,945 assertions, Pint and
PHPStan. Chrome exercised individual and mixed file visibility, switching
files while editing titles, the empty uploader, the optional decline reason
and Cancel focus. The frontend build passed with the existing custom
highlight and optional font fallback warnings. The private gallery verified
384 image placements, navigation, downloads, zoom and the slider. The PDFs
have 192, 33 and seven pages. Use the supplemental links for saved labels,
the current two-room presentation and editing the crew note after sale.

The disposable test copies were verified in Only Archived. The unintended
test invoice was removed with Jacob's approval. Keep all reference images
outside the repository.

Jacob extended the [PaintScout comparison](../decisions.md#paintscout-estimate-delivery-and-signing-2026-12-21)
to formatted descriptions, attachments, sending and customer acceptance on
`checkpoint-paintscout-estimating`. The latest pass covers
[substrates and delivery](../decisions.md#paintscout-substrate-and-delivery-controls-2026-12-21)
and [line materials](../decisions.md#paintscout-line-item-materials-2026-12-21).
The latest check covers [saved pricing and navigation](../decisions.md#paintscout-saved-custom-pricing-and-navigation-2026-12-21).
Migrations add line notes, recoverable drafts and nullable materials on
estimate line items. Rolling back the latter drops those rows. Earlier work
includes room notes and work order visibility. The prior
migration archives pre-launch drafts and Pending estimates. It preserves
settled records and signed agreements. Back up before migrating. A rollback
could discard new choices or put archived work back into totals.

### What changed

[Editor shortcuts and ABQ pricing](../decisions.md#paintscout-editor-shortcuts-and-confirmed-abq-pricing-2026-12-22)
keep Jacob's confirmed $1,550 calculation. The title opens settings.
Add offers Item or Option. Activity expands beside the draft. Work Order can
show optional prices or hours without changing the saved scope.

Room descriptions include eligible substrate text when generated. Saving
the suggestion unchanged leaves it generated. Hidden work, optional work
and crew notes stay out. Room tables, template search, product ordering,
customer navigation, review and signing have updated layouts and controls.
The earlier shortcut work required no migration or new dependency.

[On Hold and pricing checks](../decisions.md#paintscout-on-hold-and-template-price-checks-2026-12-22)
align estimate labels across the editor, lead card, directory and CSV.
The status badge and Details menu open the existing workflows. Checked
filters move up on reopen. Columns scroll above Cancel and Done. A stale
row action shows an error even with no boxes checked. No new migration or
dependency. The underlying sales result and reports remain Pending.

Templates preserve excluded closets. The original email total must agree
with the work before a customer can review it. Signing checks the final
price in the sale transaction. Emailed signing also compares the amount
shown when the signature form opened.

[Selection, filters and CSV](../decisions.md#paintscout-estimate-selection-filters-and-csv-exports-2026-12-22)
add a selection bar, archive views, multi-select menus, calendar ranges,
additional columns and two export paths. Each rep may export the estimates
they can see. The action rechecks project access before including billing
details. No new dependency or migration in this pass.

[Navigation and mobile review](../decisions.md#paintscout-estimate-navigation-and-mobile-review-2026-12-22)
adds a Sales directory, filtered return links, a compact rail and a
separate breakdown on phones. No new migration or dependency in this pass.
Delivery status uses the same version check in batches for the directory.
Sending, viewing and signing still check the current files and terms.

[Template pricing and customer decisions](../decisions.md#paintscout-template-totals-and-customer-decisions-2026-12-22)
cover a final options review, signature methods, customer PDFs and
decline. The new migration adds a nullable decline time to each estimate
email. Rolling it back could restore an unexpired invitation. Invalidate
outstanding links or wait for expiry before reverting it.

Draw and Type require consent. The signed record and audit event retain
the method. A decline closes that invitation and appears in Activity.
Only staff decide a sale or loss. A rep can edit optional work at the
bottom of Work Order. The crew printout and totals exclude those options.

The line item header and price preview update as the rep enters hours,
quantity or a custom amount. Hourly pricing uses the estimate rate when
the override is empty. Browser checks cover all three modes.

The estimate opens in a document workspace with a right Details panel.
On a tablet, a document menu replaces the tabs. Reps can edit rooms in a
single window and use separate Estimate and Options tables. Changes stay
in the room until Done or Add Area. A saved template can start another
estimate or replace the work in a draft. Templates are shared by location,
price book and estimate type. Only the creator can update one. Current
catalog rates and paint prices apply when reused. Previously selected
extras start unselected. The rep reviews names and opts into descriptions
before sharing. Customer records, agreements, notes and presentation text
stay out of the template.

Trial options stay out of Pending and QuickBooks. Save selection or
continue to signing to keep them. A change invalidates the old tax check.
Work Order shows saved work. Crew notes and product instructions go to
Production review. Internal notes stay private.

Send opens a customer email composer. The message includes the current
quote and a private link. Customers can try extras, review terms and sign
eligible estimates on their own devices. Signing saves the choices, sale
and agreement together. It requires a Run visit and confirmed tax where
connected. An online signature never closes an appointment. The signed
copy follows the existing customer email rules.

Room notes separate customer text from crew instructions. Substrates have
separate internal and customer labels, product color, crew instructions and
a live price preview. Work Order visibility for a line item has no effect
on the customer price. Hidden items stay out of the crew hours, crew
instructions and Production scope. Sales settings, tax and price changes
still use the existing policies and actions. Show Total is a temporary
display preference.

### Review walkthrough

In Sales → Estimates, search for the test contact and select On Hold.
Choose Filter → Estimate Status. Verify On Hold is checked first. Add
Viewed, choose Done and Search, then remove only On Hold with ×. Check
that Viewed becomes the active tab. Open Columns and scroll to Value.
Keep Cancel and Done in view. Repeat with two rows selected.

Open an editable draft. Click the title, check Estimate Name in settings
and close. Try + → Item and + → Option. Each should offer Area and Line
Item. Use the arrow keys in the template search. From a bedroom, click a
price cell and jump to Advanced. Return to Edit, check the description
and reset it. Save as Template starts with descriptions excluded.

In an isolated test with fake mail, open Prepared for → Edit Contact as
a rep who can manage that customer. Change the email without checking
the box. Verify Send still shows the inquiry address. Reopen the editor,
select the checkbox and confirm. Check the name on the document and the
new address in Send. Check that the former link is unavailable, including
after choosing Use Original Recipient. Verify other estimates are unchanged.

Try Swap or Create Contact → New. Add a test person with a role. Search
by name, press Down, choose the match and check that Cancel receives focus
on the swap confirmation. Confirm and review a new simulated invitation.
Try Draw and Type, expand Estimate and Terms, go Back and change the doors.
Check the total again. Sign only in the isolated test. Verify the chosen
recipient on the agreement and its copy after a later contact correction.
Try Job Address and verify the separate shared-property warning.

Expand Activity and close with Escape. Under Work Order,
switch Customer/Price to Crew/Hours and back. The optional doors should
show $272 or one hour and leave the included hours unchanged.

Open a draft and click the status below its ID and then in Details.
Check the seven choices, Escape and focus. Viewed opens Activity. Sent
opens an email draft. Before a completed visit, On Hold explains the
requirement. After a completed visit it opens Mark presented. Once
presented, On Hold opens the objection form and Declined opens the loss
review. Cancel each form. Check the lead and CSV for On Hold.

Save a template with an excluded closet, reuse it, then include the closet
and reapply. Its charge should disappear again. For the two-room example
below, verify $1,550 after reload and $1,822 with the doors. Do this only
in the isolated test environment. Leave the live customer link unsigned.

Use synthetic records with external delivery disabled. Ask a PaintScout
rep to price a bedroom and hall, make doors optional, reuse both rooms
and show a homeowner and crew the results. Give no tour. Record where
they hesitate. Then check these paths on desktop and tablet.

Start in Sales → Estimates. Search for a test contact with two active
drafts and an archived one. Check one active row, both active rows and
then a mixed pair. Verify Archive appears for active drafts, Unarchive
for archived drafts, and neither on mixed rows. Export selected rows
and compare their IDs to the checked records. Try Deselect All. Review
Archive, Delete and Unarchive. Check focus on Cancel and Escape. Test
mutations on disposable records only. Change one draft in a second tab
before confirming a pair and verify neither is removed. Try Duplicate on
an archive and check its original stays archived.

Open Filter, pick Interior, choose Draft and Viewed, and apply a range
with This Month. Compare the filter Export with all matching pages.
Use Search and remove Viewed. Try Only Archived, Clear and Search.
Switch tabs, verify the contact remains, sort by Value and add Hours,
Added Options and Balance Due in Columns. Check that billing figures
are blank without project access. Then filter Draft by date
and amount, and sort by Value. Try Cancel and Done in Columns. Collapse
the rail and open a row. Switch to Work Order and use browser Back.
Check the Details toggle while scrolling. Open Send → Preview/Accept,
return to the editor and use its back arrow. Check search, filters and
page. In the row menu, try Edit and Duplicate. Open Archive and Delete
on a test draft. Verify initial focus on Cancel, Escape and return to
the row. Confirm only on a disposable record, then restore on the lead.
Start New Estimate → Interior → Empty Quote, select a booked lead,
and compare with starting on that lead. Repeat with a two-room template.

1. From a booked lead open Estimates → New Estimate → Interior → Empty
   Quote. Choose Add Area or Line Item → Area → Custom Area. Name the
   bedroom and enter 15 × 15 × 8 ft. Check 480 sq ft of walls. Choose
   Next, the wall category and a rate. Open the added row to change the
   default paint or coats, then choose Done.
2. In the room's Options table add a door substrate. Check the hours and
   amounts, then Add Area. Add a hall and save it. Reopen a room, change
   dimensions and Cancel. Verify the original measurements. Try Area View
   and Substrate View. Use the door menu to move it into the estimate and
   Make Option again.
3. Open the arrow next to Send → Save as Template. Choose a
   name, review any descriptions, and save. On another booked lead in
   the same location choose New Estimate → Interior and that template.
   Check both rooms, their order, current prices and unselected doors.
   Verify the template is absent under Exterior.
4. From Details → Template try replacing the work. Cancel first, then
   confirm. Verify the prior work in Archived. In a second tab change
   the scope while a room is open. The stale room must fail to save.
5. In Send → Preview/Accept try Add option, check Options Added and Remove, then
   open the menu → Terms. Follow a section link and return to Estimate.
   Exit Preview without saving. Work Order should exclude the doors.
6. Add doors and Save selection. Reopen Work Order and check hours, products,
   dimensions and Add Crew Note. Check Hide and Show. On a signing-eligible
   test visit verify Accept Estimate, tax confirmation, the agreement and
   the Production handoff.

7. Open a room → Edit. Check the generated description, edit it, apply
   bold and a list, and choose Reset. Use Next to return to the room.
   Add Media and choose a test file. Verify Cancel discards staged room
   edits. Repeat with Done. Test staff, homeowner and crew audiences with
   separate sample files. Check the customer preview and Work Order.
8. Open Notes, add a highlighted staff note and save it. Verify it stays
   off the estimate preview, customer email and Work Order.
9. Choose Send. Check the lead address, subject, total and file list.
   Format text and insert a placeholder. Open Preview, try a choice, then
   Exit Preview. Check the message is intact. Cancel without sending.
10. In an isolated test environment with a mail catcher and no live
    integrations, send to a synthetic lead. Open View Estimate in a private
    window. Try adding and removing doors and check Activity in the staff
    window. Expand View Message and check the original subject, formatted
   text, file names and total. For a Run visit with current terms and confirmed totals, use
    Accept Estimate. Review the deposit and terms, go Back and check the
    selection. Sign with a test name and verify the saved scope, project
    and agreement. From Activity check the acceptance time and follow the
   signature to the agreement. Reopening the same link should fail. Also try a
    replaced or expired link and verify the recovery message.

11. From Options, open the door row. Confirm that the heading shows
    doors, both tables are present and the included price is unchanged.
    Open Add Notes, enter distinct Client Note and Crew Note text and
    confirm. Check that Cancel drops the edits and Done keeps them.
    Select all options and verify included work remains unselected.
    Verify the blue bar at the bottom offers actions for the selected
    work. Deselect All clears the checkboxes. Hide and Show collapse and
    restore both the rows and Add Option without changing customer scope.
    Show Formula labels the quantity, rate and labor and separates paint
    from the labor total.
12. Choose Line Item → Custom Item → Hours/Cost. Test the three pricing
    modes and Hidden On Work Order. Check the customer price, crew hours
    and Production scope. Add Crew Note on the work order, type and click
    outside. Reopen and check Escape. Open Settings and Calculations from
    the editor. Verify permitted changes, Cancel and totals.
13. Open Swap Products. Choose From Product and To Product and check the
    affected rooms. Choose Add product swap and select the reverse pair.
    Remove the first row and verify the second pair stays intact. Cancel
    and check both original products. Repeat and confirm both together.
    Each swap applies to the original surfaces and line materials, including options. A
    changed price or scope blocks the entire batch. Archived work stays
    unchanged.

14. Open an existing room and edit a door substrate. Toggle Show Formula.
    Choose Materials, Add Product, search and select a second paint. Check
    the coverage and both costs. Reorder, edit the colors and remove one.
    Cancel and reopen. Repeat and confirm the room. Only pricing staff
    can add a catalog product. Use a disposable local book to test that
    separate save, which persists even when the room is canceled.
    Open Add Product from the line material picker too. Enter a name,
    color, coverage and price per gallon. Verify that the job color stays
    off the price book entry. Save and reopen the line, swap the product
    and reprice. Verify the color on Work Order and that the price still
    uses the selected product. Test Back without saving another product.
15. Under Notes edit both descriptions and Crew Note. Under Advanced try
    each visibility setting. Compare Area View, Substrate View, Preview
    and Work Order. Check the customer and crew quantities separately.
    Try the hourly override as a rep and as a manager. Save and reprice.
16. Add a custom line. Select Notes and enter separate crew and client
    text. Open Media and add a test PDF. Check audience, cancel and
    reopen. Repeat with Confirm and inspect Work Order, Preview and the
    fake email. A crew-only file must stay out of the customer copy.
17. Open the arrow beside Send. Try Share with Staff with a local
    test user. Verify the bell opens the estimate and retiring access
    prevents opening it. Download both PDFs. Check pricing and options
    on the customer copy and only included crew work on the other.
18. Copy each link before and after a fake delivery. Check the customer
    link in a guest session. Add an option and compare the total in the
    header, Terms and consent form. Stop before accepting live work.
    On drafts, invoice and deposit commands explain the next step.
    On eligible sales, verify the Payments destination without posting.
19. Duplicate a disposable draft. Check scope, price and that delivery,
    attachments, notes and accounting records stayed behind. Test Cancel
    and Escape, then Archive and restore from the lead. Repeat for Delete.
    A previously delivered link must stay invalid after restore.
20. Choose Add Item → Line Item → Custom Item → Hours/Cost. Enter one
    hour at $196 in a test book. Open Materials → Add Materials and
    select a $187 paint. Enter 0.5 in Qty/Vol. Check $290 in the header.
    Add 0.5 of a $219 paint. Check $94 and $110 on the rows and $399
    above. Use the info button beside Cost to verify the $203 subtotal.
    Confirm and reopen. Remove the second row, check $290 and cancel.
    Both paints should still be there. Verify quantities on Work Order,
    the PDF and Production. Hide the line and repeat.
21. Switch to Custom, enter $100 and confirm. Reopen the $303 line.
    Check Custom, both materials and no inherited hourly time. Add 2.25
    Hrs for Work Order and choose Done. Reopen and check $303 and 2.25
    hours. Test a product replacement, swap, template and reprice with a
    disposable price book. Confirm product costs stay private.
22. From the saved line go back to Hall and Bedroom. Previous stops
    there. Move forward again. Check that changed edits save, invalid
    edits stay open and stale edits fail. Open the door option from the
    estimate. Verify the room heading and both tables at tablet width.
23. On Work Order choose Substrates. Try Show all hours, Hide item hours
    and Hide all hours. Return to Areas and hide Hall. Open Hidden items,
    restore it and try resizing and reordering with the mouse and move
    menu. Reopen Work Order to verify the saved scope is unchanged.

24. With a synthetic Run visit and a test mail catcher, save and reuse
    Bedroom (12 × 12 × 8) and Hall (5 × 15 × 8). Use one coat at 160
    square feet per hour, $178 per hour and $187 per 200 square feet
    of paint. Verify $894 and $656, $1,550 on the link, and $1,822
    after adding two $272-in-total doors. Check the customer PDF from
    More, then remove the doors. Open Accept Estimate, add the doors,
    expand Options Added, and close. The underlying total stays $1,550.
25. Repeat and select Accept & Sign. Back keeps the choices. Inspect the
    deposit, Estimate and Terms. Test Clear and switch between Draw and
    Type. Confirm that blank, unsigned or unchecked submissions cannot
    complete. In separate local tests sign by each method, check Activity,
    the agreement and crew scope, then retry the spent link.
26. On a different invitation use More or the mobile menu to try Decline
    Estimate. Cancel and Escape should return focus without changing it.
    Confirm in the test environment. Verify Activity, an unavailable
    invitation, unchanged sales status and a working replacement link.
    Do not sign or decline anything live.

27. At phone width open Menu → More. Verify Print, Download and Decline.
    Return to the estimate, expand Prepared for and open Accept. Add an
    option, choose Review, go Back and check the total. Open Review again,
    expand Options Added, continue and go Back. Check the same selection.
    On a tablet, options and breakdown should share a single step. On
    synthetic data only, try Type, Clear and a name with no letters.

28. Check one door option. Open Swap Products from the blue selection bar.
    Both fields start blank. Choose the shared paint and verify only the
    doors appear. Cancel. Check a room and a line instead. Verify the
    separate option is excluded. On a phone scroll to the final action
    and return to the count without scrolling the whole page sideways.
29. Click the estimate title. Search settings, press Escape and move
    between sections with the arrow keys. Open General → Status → Viewed.
    Review Activity and verify the status is unchanged.
30. In Send, change the subject. Click To and cancel the contact picker.
    Check that the subject survives. On an isolated draft pick another
    contact on that account and confirm. Check the new subject, recipient
    and message. Verify old invitations are closed and no mail was sent.
31. Select a word in the email. Use Ctrl+K or Command+K to apply an HTTPS
    link, edit it and remove it. Try Estimate Type and Estimator Info
    under Insert Placeholder. Preview and cancel. Never send live mail
    during this review.

### Evidence and open checks

The local review includes 192 comparisons of PaintScout v2 captures and
Chrome renders of Banana's Laravel test pages with recorded Livewire
responses. New comparisons cover the directory and editor at 2048 × 1050,
phones at 390 × 844 and tablets at 768 × 1024. Earlier captures include
1440 × 1100 and 1152 × 880. The first comparison uses an archived PaintScout
test draft and an editable Banana estimate. The second uses a synthetic
Bedroom and Hall template saved and reapplied in PaintScout with Jacob's
approval. One test email went to Jacob from PaintScout with SMS and
follow-ups off. The link was opened, the doors tried and removed and the
staff status checked. The test estimate is Viewed. No one signed it.
The review excludes the private email URL. No captures are in the repository.

PaintScout showed $894 and $656 in the customer rows but $1,459.24
at the top. Adding doors gave $1,822, removal gave $1,550, and reload
brought back $1,459.24. The first-step dialog reproduced this as well.
The saved 4.5 hours and $1,459.24 match corporate half-hour rounding
and unrounded prices at ABQ's $178 rate. ABQ rounds to whole hours
and rounds prices upward. The extra half hour adds $89 and rounding
$359.04 and $299.20 adds $1.76. Another draft using the template
showed $1,550 immediately. A template alone does not explain the change.

The unsent draft showed $894 and $656 plus a separate $303 custom line,
totaling $1,853. Doors at $272 stayed outside the total. Isolated agreement
tests used the two rooms without the custom line. They recorded $1,550
and $1,822 with doors. A one-cent discrepancy rolled back the sale.
Banana consistently uses the five-hour $1,550 base. The test delivery
and signed agreement include the same price for the same selection.
The original live comparison stopped at the blank signature form. The
follow-up used two labeled copies. One received a staff status change
to Accepted with notifications and invoicing suppressed. Its work order
remained at five hours with doors optional. The other received a test
guest decline. No customer signature, name or consent was submitted.
The integration menu unexpectedly initiated a test invoice. Jacob
approved deleting only that invoice. QuickBooks confirmed deletion and
a fresh lookup found no matching invoice. The local comparison distinguishes
staff changes from simulated signed agreements. Live customer signing
and unaided use by an experienced rep remain unverified.

Chrome checks at 320, 390, 768 and 1280 px cover the workspace, room
description reset, template picker, save dialog, options, Terms, work
order, inline notes, upload picker, message formatting, placeholders,
returning from Preview and opening the agreement. At 1440 px the customer
can also navigate directly between Estimate and Terms. The screenshot review led to changes in picker sizing,
room focus, option navigation, inline notes, settings, calculation
controls and the preview drawer. A guest request test adds $290 to $1,009, signs for $1,299 and blocks replay.
Banana email tests used fakes and an in-memory transport. No live Banana
delivery, merge or deployment. Sent and Viewed describe delivery of the
current version and do not advance a sale or appointment.

Banana uses the explicitly selected address or, when no selection was
made, the original inquiry email. It allows 20 MB total customer
attachments. Attachments already delivered by email cannot be revoked.
Anyone with the active link can access the customer estimate. Links last
up to 30 days. A changed version or successful resend invalidates them.
First open in Activity can include an email scanner. A changed selection
on a QuickBooks-connected quote requires the rep to confirm tax and resend.
SMS, automated follow-ups and CompanyCam await providers and operating
rules. Remaining differences include the booked visit requirement,
status changes that require reviewed actions, location and staff controls,
catalog and hourly-rate permissions, closet settings,
the agreement wording, template safeguards, file limits, staff access and
the sold-job requirement for billing. Exact parity and unaided use remain
unverified. The pricing review also used a separate unsent test draft.

Views 188 through 192 show the checked-work product dialog before and
after choosing a source, Status in settings, recipient search and the
inline link toolbar. The live comparison used the unsent test draft.
No replacement was applied and the email was canceled. PaintScout listed
two substrates after only the door option was checked. Banana lists the
reviewed rows and applies the swap only to checked work. Reset clears
both products on that row. Banana requires a valid HTTPS address to
apply a link. The selected words stay highlighted in supporting browsers.
Recipient search opens beneath To in browsers with CSS anchor positioning
at desktop widths and uses the contact dialog on small screens.

Six contact pairs show Edit Contact, Select a Contact, no matches, New,
Job Address and a single search result. The PaintScout search stopped
before choosing the contact. Local examples show keyboard selection, swap confirmation,
recipient opt-in, a new email draft and reverting to the original inquiry.
Views 186 and 187 follow a selected recipient through a simulated
delivery and signing. With doors the agreement recorded $1,822 and sent
the copy to the selected address using in-memory mail.
The prior four pairs show Add, Prepared for, expanded Activity and the
optional work order menu. They use the unsent test draft.
PaintScout's chat and promotional panels
have no Banana equivalent. Earlier unchanged screenshots remain in the
gallery. The prior 25 comparisons cover list selection, archived filters, amount
and date ranges, row actions and sorting. A selected test draft was
downloaded locally from PaintScout to check CSV headings. No PaintScout
records changed in this pass. Banana's three batch confirmations use
synthetic records only. Unsupported export fields such as provider IDs
stay blank. The filter export was tested locally across multiple pages.
Livewire buffers the download. Very large exports remain unmeasured.

### Line item pricing review

In PaintScout, one hour at $196 plus half a gallon at $187 showed
$290. A second half gallon at $219 changed the header to $399, while
the individual rows showed $94 and $110. Banana matches those values
and saves $399. A blind review flagged that the rows appear to sum to
$400 with labor. The Cost disclosure shows $93.50 and $109.50.
Switching to Custom and entering $100 left $399 in the unsaved
PaintScout header until Confirm. Save and reload verified a $303 line
and a $1,853 estimate. Both half gallons remained. Adding 2.25 crew
hours and saving again kept $303. The two rooms plus the line gave
7.25 hours on the work order. Banana matches the saved amounts and
previews $303 immediately. The delivered estimate was left alone.

## Quality review — Phase 4

**Release recommendation — hold.** Jacob authorized Q13–Q14. This review
covers the tested changes. It leaves employee acceptance, the independent
checks and release open. Production remains on `ec3070731c`. Decision 217
deferred the restore drill. No production change, recovery operation or
real invoice send was performed.

**What changed.** The shared forms now have darker boundaries, visible
selection marks, grouped primary services and address feedback. The mobile
menu retains keyboard focus. Three automated checks render real page
responses offline. Three additional role tests follow a returning customer
through booking, a manager to an overdue job and an Owner to an approved
adjustment. Existing Node and Chrome tools run the layout checks with
synthetic inputs and external submissions disabled. No package, permission,
database or accounting rule changed.

**Local checks.** The frontend build, Pint and level 7 PHPStan passed.
`composer test` passed all 4,154 tests with 22,459 assertions on SQLite,
including all three rendered-page checks. No test was skipped locally.

**Results.** See the [13 scores](../quality-plan.md#phase-4-scorecard) and
[operating evidence](../quality-plan.md#q14-operating-evidence). The
15-person simulation met the proposed warm target. First requests with
empty caches remain slow. The clean setup and 122-to-133 SQLite exercise
both passed. Eight signed-out staging requests went to login. Staging's
health command failed as expected for a missing backup observation.
The production backup inventory is current at the recorded check. Restoring
it remains unproved.

**Review using synthetic records and disconnected providers.**

1. At 320 pixels use Tab to open Menu, cycle forward and back, close with
   Escape, and verify focus returns. At 390 × 844 save an empty New lead.
   Follow all four errors. Choose two services, use arrow keys to switch
   the primary service, then try forced colors and text zoom. Confirm
   selection is still clear. Switch from address lookup to manual entry
   and check that focus lands on Street address. With a screen reader
   listen for a count, selection and a failed lookup.
2. Repeat the [Phase 3 walkthrough](#quality-review--phase-3) with the
   actual field phones and signing tablets, portrait and landscape.
   For the timed trials give only the [six goals](../quality-plan.md#q13--run-employee-trials-and-browser-regression-checks)
   and use the [trial sheet](../quality-plan.md#q13-trial-sheet). There are
   no measured employee results yet.
3. Have a second operator follow the [isolated exercise](../recovery-procedure.md#second-operator-exercise).
   Verify monitoring delivery, the provider sandbox and independent access
   review. Agree recovery limits, destination and operator with Jacob
   before a separate drill. Reconcile the full production release gap
   before deciding on rollout.

**Decisions outstanding.** Confirm trial staffing and devices, assign the
independent reviewer and recovery operator, then review the evidence by
category. Keep release approval separate.

## Quality review — Phase 3

Jacob approved Q10–Q12 and [selected the call priority](../decisions.md#quality-phase-3-and-call-queue-2026-12-19).
The [evidence and inventory](../quality-plan.md#phase-3-evidence--2026-12-19)
cover each role, page states, implementation choices and rollback.
No new business workflow or data migration was introduced.

**What changed.** New lead and New customer focus a linked error summary.
Compact controls retain their names. Confirmations protect the reviewed
record, including the rooms in a bulk estimate removal. Call Queue
recommends Next lead when due, then cancelled appointments, then Rehash.
Sales can reach a pending report without scrolling through the backlog.
Customer and Home links preserve the job, handoff or package in context.
Finance keeps billing and margin work independently visible. Reports
distinguish the selected period from current exceptions.

**Verification.** The asset build, Pint and PHPStan passed. The first
local run overlapped an asset rebuild and one Home request could not find
its font stylesheet. That test passed in isolation and the complete
`composer test` rerun passed 4,148 tests and 22,401 assertions on SQLite.
Offline headless
Chrome checked 19 synthetic states at four widths. The agreement button
and a Home shortcut now wrap. All 76 samples fit. This used rendered pages
and replayed Livewire responses because the local Herd site was unavailable.
The signed-in staging walkthrough, real keyboards, devices, screen readers
and staff timings remain unverified.

**Live walkthrough with fictitious records only.** Use isolated accounts
with external calls disabled. Keep the other job open in another tab for
comparison. Do not send an invoice or agreement to a real recipient.

1. At 390 × 844 open Leads → New lead. Save empty. Follow each of the four
   links. Enter an email, choose the channel, service and size, then save
   again. Verify one lead. Repeat with a matching contact and inspect the
   duplicate choices. At 320 pixels open the location and account controls
   with a long location and two roles. Check the header fits.
2. On a linked lead use the keyboard to open **Remove link**. Verify
   Cancel has focus, cycle Tab and Shift+Tab, press Escape and check the
   link remains and focus returns. Repeat using Cancel. In two sessions
   open the same estimate, start removal across rooms, add matching work
   in the other session and confirm. Verify the change is refused.
3. Open Call Queue with all three queues due. Check counts, the single
   recommendation and all three buttons. Repeat with only cancelled
   appointments and Rehash, then Rehash alone. As a manager with nothing
   due and a stale timer, verify the warning and no recommendation.
4. With ten pending visits at 390 × 844 switch Calendar from List to Month
   and back. Open the oldest report, then expand **Visits awaiting closeout**
   to select a different one. From a sold lead check discovery, estimates,
   contact history, the numbered job and its signed agreement.
5. For a customer with two jobs, save a Sales handoff draft, return to
   Home, refresh and resume. Follow the selected job as Production through
   scope review, crew start, blocker, repair and costs. Verify the package
   and return path. Compare the homeowner presentation and signed terms
   with the chosen option. Check the crew print preview and PDF separately
   for the right package, photos and absence of staff controls.
6. As Finance open an empty location, one with a pending check and one
   with overdue balances. Verify totals, job numbers, issue dates, sender,
   payment approval and responsible collector. Finish billing first and
   verify margin work remains. Repeat in the other order. As Leadership
   follow a board exception and check period, location and permitted links.
   Refresh the second job and verify its data is unchanged.

**Follow-up.** Phase 4 covers Q13 employee trials and
device checks. The release decision stays separate. Earlier open evidence
including the restore drill, provider sandbox and independent review carries
forward.

## Quality review — Phase 2

Jacob approved Q06–Q09 and 15 concurrent staff for an expected peak of
ten. The [evidence and limits](../quality-plan.md#phase-2-evidence--2026-12-19)
cover the access matrix, two-location household, synthetic load, scheduler
and page analysis. This phase preserves the existing approval rules.
Production needs a separate release decision.

**What changed.** Competing staff changes preserve a usable Owner.
Needs Attention and saved notices recheck current access. A stale
notification can retain its date and unread state but hides unavailable
details. Receivables shows 25 rows per section with full totals. Month-end
cash includes the entire final date. The payment poller skips settled
invoices without loading their ledgers. A tax response can cross a clock
second without making the estimate look newly changed. Routing and
assignment choices respect the viewer's locations. Level 7 analysis now
covers PHP in all 83 page components.

**Local checks.** The final `composer test` passed Pint, PHPStan and
4,134 tests with 22,238 assertions on SQLite. The frontend built. The
15-person lab recorded 176.8 ms at the 95th percentile across 465 warm
requests. Median first request with separate empty caches was 5.2 seconds.
There is no schema or historical data conversion. If a regression blocks
use, contain the affected workflow and revert the relevant code together
with its callers. Keep the access checks and saved audit history intact.

**Staging check.** The application change `8676e96` passed both
[branch checks](https://github.com/jakerans/bananabackoffice/actions/runs/50544884741)
and the [main checks](https://github.com/jakerans/bananabackoffice/actions/runs/50545945768)
after a SQLite retry. Each database passed 4,118 tests. Two local-only
PaintScout comparisons skipped on GitHub and passed locally. Composer
and npm audits were clean. Forge reported a finished staging deployment.
Health and login responded with HTTP 200. Production stayed at `ec3070731c`.

**Test follow-up.** The first main SQLite run never observed the setter
winning before deactivation. All hold and history assertions passed.
Delaying deactivation alone allowed the other setter to win every spare
round. The follow-up staggers that competitor only in spare rounds when
the affected setter has yet to win. All ten simultaneous races and the
requirement to observe both orders remain. No runtime behavior changed.

**Walkthrough with fictitious records only.** Use an isolated test company
with external calls disabled. Do not change the access of real staff.

1. As Finance with two locations, open Finance → Receivables with 26
   identical $40 balances in one bucket. Verify $1,040 on both pages.
   Open the last job from page two and follow **Receivables** back.
   Check page two and the same location. Change location and verify page
   one, the new total and absence of the other location's jobs.
2. In a separate Owner session remove that tester's Finance grant at
   one location. Refresh the tester's open page and notice list. Confirm
   out-of-scope balances and links disappear. Remove the remaining Finance
   grant and verify the next protected request is denied. Restore the
   test grants. Repeat a lost project permission with a reschedule notice.
3. As a manager open a lead whose ZIP belongs to a location outside the
   manager's rights. Choose **Change location**. Check that only authorized
   destinations appear. Submit **Move** without the required reason,
   verify the error and that the lead stayed put. Cancel with Escape and
   check focus returns to the trigger. Check assignment and browser Back.
4. Compare a month-end receipt and a next-day receipt on the job, Finance
   reports and the cash CSV. Verify only the first appears in the closing
   month and a reversed receipt contributes zero.

**Still open.** Independent ASVS review, authenticated browser and device
checks, representative MySQL load, real scheduler and provider timings,
and Phase 1 recovery and sandbox evidence. No new navigation, crew
replacement policy or production release is included.

## Quality review — Phase 1

Jacob approved the four phases and implementation through Q05. See the
[quality plan](../quality-plan.md) for measurements and acceptance criteria.
The branch fixes ambiguous money entry, updates affected packages, adds
recurring audits and a health command, and protects accounting retries.
Home opened for seven roles on the test schema. The existing local database
was left alone. Production still needs separate release review.

**QuickBooks decision recorded.** After an interrupted email, Finance at
the job's location can check either invoice. The job's salesperson can
check its deposit only. They must verify QuickBooks history before retrying
to the original address. The receipt is permanent and contains identifiers,
hashes, timestamps and outcomes. The decision grants no new billing rights.
See the [permission model](../permission-model.md).

**Recovery decision.** Proposed maximum loss is one hour for total server
loss, with critical work restored within four hours. Confirm limits for
incorrect writes and lost files, name the operator and approve an isolated
destination and cost before a drill. See the [procedure](../recovery-procedure.md).
External alert delivery, an isolated restore and a QuickBooks sandbox run
remain unverified. No real sends, production changes or restores were made.

**Browser check after staging deployment.** Use a fictitious job with no
live QuickBooks connection. As Finance, open the job's Payments, choose
manual invoice entry and complete the other fields. Enter `12,50` and save.
Check that the form retains the input, explains the correction and leaves
the invoice list and balance unchanged. Replace the amount with `12.50`,
save once and refresh. Confirm one invoice for $12.50 and one audit entry.

**Email review with fictitious data and a provider fake.** Start with a
deposit whose email timed out after provider acceptance. On the assigned
salesperson's Home, choose **Check invoice email**. Open **Confirm it was
sent**. Check that focus starts on Cancel, Tab stays inside and Escape
returns focus to the button. Reopen and confirm after checking the fake's
sent history. Refresh and verify the task cleared with no second email.
For a separate verified-unsent deposit, choose **Verified unsent · retry
email** and **Retry to original address**. Verify a single retry, and that
a changed recipient or stale tab cannot retry. Repeat with a final invoice
as location Finance. Verify that Sales has no final review buttons and that
unassigned Sales and out-of-location Finance cannot review either invoice.
Do not simulate this with a real customer or live company.

## Reviewing scope and closeout on staging

For an in-progress sample job, start on the assigned manager's Home.
Choose **Mark crew work finished**, check the package and save the finish
date. After the final package, choose **Start internal inspection** next
to the saved finish. Record the inspection and walkthrough, then add a
punch item for the awarded crew. Check its repair crew and verifier.
Check that homeowner signoff waits for the open item, then choose **Mark
repair verified**. Record the sample homeowner's practice phone signoff.
Click **Record** once and check the signoff. Return to Home, choose
**View all jobs awaiting costs** and find the same job number among the
customer's other jobs. Choose **Enter job costs** on that row and match
the number at the costing heading. Record sample costs, choose **Review submission**, then **Submit job costs**. On the signed-off job, check **With Finance** and its location owner. From Finance’s Home, choose **Review invoice and margin** on the same job number, then follow **Review final invoice** and **Review costs for margin approval** to their respective sections.

1. From the Production Manager's Home, open a sample job with a signed
   estimate and completed welcome call and rough timeframe. Choose **Review
   scope from estimate**. Identify the option and rooms the homeowner
   accepted, the notes Sales recorded, and the editable crew plan. If Sales
   restated a signed exclusion, check that the crew instructions say it once.
2. Confirm the scope and record dates offered. Set the crew payout and
   assign an eligible crew. From an empty roster, follow the action to
   manage crews and return to the same package.
3. Open **Work order**. Check the scope, exclusions, dates and payout.
   Open the color specification. After approval, choose **Return to crew
   work order** and verify that the same package shows the approved colors.
   Only record simulated events on sample jobs.
4. On a sample signed-off job, check the assigned Production Manager's
   cost submission and Finance's billing, margin approval and close.
   Verify that paying the invoice leaves the financial close visible.

On a submitted sample job with outstanding receipts, choose **Approve final gross margin**. Match the count and total in the confirmation to the costs missing receipts. Approve and check the approved margin, the receipt actions and the remaining invoice task on Finance Home.

From Finance Home, find the approved sample job among the same customer's other numbered jobs. Choose **Review final billing** on its row and check the job number, the **Payments** section and the link back to **My work today**.

## Reviewing the Production Manager's Home priorities

For a staging job with an unemailed QuickBooks final invoice, open the numbered invoice from the assigned Production Manager's Home. Choose **Log outcome**, check **Customer requested the invoice by email**, confirm the sample recipient and save. Check **Email requested · awaiting delivery** and the sender on the invoice and Home. From the named sender's Home, choose **Send invoice**, match the job, invoice and recipient, and review the send control.

1. As a sample Production Manager, open Home with an assigned, scheduled
   sample package whose crew order is ready and unsent. Choose **Review and
   send crew work order**. Check the crew and package, then record a
   simulated delivery. If the confirmed start is in the future, check that
   **Upcoming crew starts** gives the crew's start date and offers to show
   the scheduled work separately from today's tasks.
   On the start day, choose **Confirm crew started**, check the package
   and record the practice start. On the crew order, enter a first-day
   arrival window and a fictional access contact, then download the PDF.
   Compare its number, time and scope revision to the previous copy.
   Download again to verify the number stays put. Record only a simulated
   delivery. From Home, choose **Log daily update**. Describe today's work,
   optionally add a blocker or Progress photo, then save. Return to Home
   and use **View daily update** to check the saved entry and its author.
   For a daily update that includes a blocker, find its customer, package,
   text and named owner under open crew blockers on the manager's Home.
   Open **Mark resolved**, cancel and verify the blocker stays. Confirm
   resolution, reload Home and check that the open entry is gone. Reopen
   the package and find the original blocker with its resolver and time.
   Leave the package in progress. No real delivery or call is needed.
2. With both a claimable and a deposit-held handoff in the same location,
   check that **Ready to take** appears first even if a held handoff is
   newer. Open the ready review to find **Take this job**, then open the
   held review to see the outstanding deposit and its Finance owner.

## Reviewing a subcontractor's revised work order

1. As the sample job's Production Manager, change the awarded package's
   crew instructions and record why. Leave the payout unchanged.
2. From Home, choose **Get crew acceptance for revised scope**. Check the
   package name and its acceptance section. Open **Work order**. The earlier
   delivery remains in history. Confirm
   the reason the revised order cannot be recorded as sent. Print or
   download a review copy and check its status.
3. Record the subcontractor's practice acceptance of the revised work.
   Return to Home and choose **Send revised work order**. Check the revised instructions, same payout, and
   available delivery action. **Print** and **Download PDF** should each
   produce the Banana Painting crew document without recording delivery.
4. Attach a sample work photo to the package. Check for it in the crew copy
   and confirm that another package's photos stay out. With a shareable
   video link in the Sales handoff, scan the printed code or tap the PDF
   link. Both should open the link Sales supplied.

## Reviewing the Production welcome call on staging

1. As the assigned Production Manager, choose **Prepare welcome call** on
   Home for a sample job with an outstanding call and rough timeframe. Find
   the same action on its Customer page. Both should open the same job at
   its welcome-call section.
2. Before dialing, identify the commitments from Sales and the rough
   start window to discuss. Check that **Call {contact}** names the right
   person and targets their sample phone number. The call should still be due.
3. Choose **Log welcome call**, enter the day of the sample conversation
   and an optional note, then choose **Save call**. Reopen the job and
   check the date, note and staff name on the completed call.
4. Follow **Set the rough timeframe**. Check that you can record the
   earliest and latest expected start for the same job.

## Reviewing the Customer page

**Handoff reminder.** Use a sample customer with one job waiting for the
salesperson's handoff and a second job already assigned to Production.

1. As the salesperson, check the handoff reminder on Home. Open the
   customer from the directory and check that the chooser has no reminder.
2. Select the Sales job. Follow **Complete this handoff** and verify the
   job title. Return to the Customer page without submitting the form.
3. Switch to the Production job. Its next step and owner should appear
   without a Sales handoff reminder. Switch back to the Sales job and check
   that its reminder returns. On Home, verify the outstanding count.

**Choosing work.**

1. In the customer directory, open a sample household with one active inquiry
   and a previous job. The active inquiry should open immediately. Identify
   the service address, current stage, next action and person or team who owns
   it. Open an earlier stage and check that it still belongs to that inquiry.
2. On the same Customer page, switch to the previous job. Verify its title,
   service address and stage, then switch back to the active inquiry.
3. Open a customer with two active items from the directory. Choose one by
   its work and service address. Open the other and check that its timeline,
   owner and next action follow the selection.
4. As the assigned salesperson, open a visit for that customer from Home
   or Sales visits. Follow the customer link and verify that the inquiry
   and appointment match the visit you opened. Repeat from Production jobs
   as a Production Manager and check the selected job and service address.

## Reviewing a return visit and Production intake

The complete test suite uses a 1 GB PHPUnit process allowance. Both database
jobs exhausted the previous 512 MB allowance when rendering expected error
responses late in the run. The application runtime and test coverage are
configured separately.

1. As the assigned sample salesperson, open a first visit, present its two
   options and mark the decision pending. Choose today's callback date and
   **Book a return visit after saving this report**. Change several fields
   in quick succession. Reopen the draft, check the entries and save.
   The return booking form should be open for that customer with the rep
   selected. Choose and confirm a time later today.
2. From Home, find one entry for the customer with the visit action first
   and the promised callback available from the same entry. The callback
   should open its estimate follow-up. Open the visit presentation and
   check the return appointment and both prices. On a same-day return whose
   scheduled end has passed, use **Resume visit** from Home and sign one
   sample option. Return to Home after signing and after saving the report.
   Check that the next action changes to the report, then the handoff, then
   disappears after submission. Leave the deposit outstanding.
3. As a Production Manager at that location, open **Review signed scope**
   from Home. Find the homeowner's signed option, included work and
   exclusions. On a sample where Sales carried the signed crew preparation
   into the handoff, check that the instruction appears once. On a sample
   where Sales added a crew instruction, identify which words came from the
   signed scope and which came from Sales.
4. On the deposit-held sample, check the salesperson, deposit balance and
   Finance ownership. Verify that the take action is unavailable. Return to
   Home and check that reviewing the job left it unassigned. On a separate
   deposit-cleared sample, verify that **Take this job** is available.

## Reviewing a salesperson's visit and handoff

1. Sign in as a salesperson with an overdue sample visit and a priced,
   unsigned estimate. From Home, choose **Visit reports due** in the Sales
   briefing. Find the customer in **Sales visits** and open their name.
   Check that the appointment date matches the row.
2. Back in Sales visits, present the estimate from the same row. Compare
   both options and finish the presentation. Check the customer and visit
   on the report. Leave the sample unsigned and the report unsubmitted.
3. Find the same customer in the directory. Open **Estimate**, open that
   estimate and present it. Finish and verify the same visit report opens.
4. Open the **Sales handoff** stage for the unsigned inquiry. Identify
   who owns the decision, handoff, deposit and first Production call.
   On a separate sold sample, check who finishes the report, which work
   is waiting on Sales or Finance, and who calls after assignment.

## Reviewing everyday navigation

1. Sign in on a desktop. From Home, find Sales Center in the left menu and
   open **Sales visits**. A salesperson sees their own visits. A manager can
   switch to team visits.
2. Open a booked visit and the customer's estimate. Use **Present the
   estimate** to compare the two options. Return to staff mode and follow
   the customer link back to the same inquiry.
3. From Production, open a job from the schedule. Use its return link to
   check the location and week. Repeat from Finance and Receivables.
4. On a phone, use **Menu** to move between Home and a Center. On a desktop,
   check that the selected Center, current page and working location are
   recognizable without opening a selector.

In the local browser walkthrough, Sales visits appeared directly in the left
menu from Sales performance. At 390 pixels wide, Menu opened the same links
without horizontal scrolling. Keyboard focus moved to Close menu on open
and returned to Menu on Escape.

## Reviewing the customer timeline and sales visit

**Guided work review.** Give a new employee one scenario at sign-in. Time
them from sign-in to completion of their role's task. The proposed standard
is two minutes to find the correct customer and first action, fifteen minutes
to finish without coaching, and an accurate account of who acts next and
what the homeowner has been told.

- Intake: find a returning homeowner, confirm their second service address
  and book at the correct branch.
- Sales: present two options on a booked visit. The homeowner wants to talk
  on Friday. Return to staff mode, save a callback, and verify who owns it.
  Interrupt the report once and check that it resumes.
- Production: open a released job, find the signed scope and exclusions,
  and record the welcome call. Record dates offered and identify whether
  the homeowner has actually been contacted.
- Finance: open a branch receivable, review the next payment action, and
  return to the same branch's list. Use a sample job with no real recipient.

The selected inquiry or job stays attached to stage links and notes.
The salesperson can prepare the homeowner's scope, show priced options,
and continue to the report and handoff. A reference to a local project,
review or warranty requires an approved public page supplied by staff.

1. Open **Sales > Today** as a sales consultant with a booked visit. Choose
   **Start visit** or **Resume visit**. Open the same customer through the
   customer directory and check which stage is marked current.
2. Select **Appointment**, then **Estimate**. Open an estimate, add a
   homeowner recap, and start the presentation. With two priced options,
   compare them, select one, and review the signing screen on a tablet.
3. Use a customer with two inquiries or jobs. Switch between them. Confirm
   the property, contact, notes and current stage belong to the selected work.
4. On a sold job, open **Sales handoff**. Check the deposit status and open
   **Production**. Once released and handed off, a production manager can
   contact the customer, record the welcome call and advance the work.
   Open **Completion** for the walkthrough and signoff after work finishes.

An isolated Chrome check used fictitious records at 1024 by 768 and 390 by
844. Switching stages kept the current-stage marker in place, the comparison
changed price and scope with the selected option, the internal note stayed
private, and both pages fit the phone width. A team member's first uncoached
visit remains the test of how much instruction the workflow needs.

For the guided work change, a manager opened **Find a customer or start an
inquiry** from Home and selected a sample customer. Above the six stages,
**Next step · Estimate** named the Sales manager as owner. **Present the
estimate** opened the homeowner's three priced options, preparation and
exclusions in one click from that record.

## Backups

**Staging's are dropped (decision 216):** paused, not deleted. **Production's
run hourly and keep 720;** 81 were kept on 2026-11-02, all successful, so the
setting holds more than the old 31. Putting one back is written down
([../recovery-procedure.md](../recovery-procedure.md)) but not yet proved.

## Next

**The buildout run is done (decision 222),** each step tested, checked on
GitHub and merged to staging:

- **37b, setting up a Location:** Settings > Locations > **Set up**. A new
  Location starts switched off and is switched on from its checklist.
- **32b, Sales > Reports > Sales figures;** **32c, Marketing > Reports;**
  **32d, Finance > Reports.** Slice 32 is complete.
- **Settings' side menu,** only the pages built.

To look at them on staging, signed in as the Owner:

1. Settings: the menu is on the left; Company, Service Areas, Services and
   Products and Templates are gone.
2. Company > Locations > **Add location**, give a name: it opens on its
   checklist, marked Being set up. Add a ZIP code in step 2; **Switch on**
   stays off until a manager and a salesperson have access there.
3. Sales > Reports > **Sales figures**, Days: Last 12 months: the totals,
   by salesperson, month by month, sold revenue by month, lost reasons.
4. Marketing > Reports: by Lead Source, then **Marketing Source**; speed to
   lead at the bottom.
5. Finance > Reports: profit and loss by Location (empty until QuickBooks is
   connected), AR aging, cash collected, job costing, pay owed.

**Decision 224, on staging and production (decision 225):** Settings > **Subcontractor
Insurance** holds the insurance deduction, off Company > Locations; a new
Location's time zone is chosen when it is added; Integrations lists a
Location being set up; "Company > Locations" wording; the top bar fits a
phone.

**Decision 226, on staging and production (decision 227):** a Location's
checklist invites its people (or gives someone already in Backoffice a role
there), sets its salespeople's first pay plans, its scorecard owner and
targets, and connects its QuickBooks company, without leaving the page.

**Slice 38, estimates, tax and payment through QuickBooks, is approved
(decision 230).** 38a's test on Intuit's test company is done; its last check, the tax
worked out in Albuquerque's real QuickBooks (decision 231), waits for
Jacob to connect Albuquerque's QuickBooks company on production
([../slice-38-quickbooks-tax-plan.md](../slice-38-quickbooks-tax-plan.md),
"38a results"). Until it is built, Four Corners' towns go in the
estimate's tax list, from the state's July 2026 rate schedule.

**Then first use (30c-5),** on production: ABQ's PaintScout file (saved from
Jacob's PaintScout with his OK for the download, then uploaded in Settings >
Pricing Settings), Albuquerque through its checklist, people invited.

**Each later area needs its own plan and something from Jacob first:** the
Inbox (Messenger and text accounts, and what the AI may answer), Campaigns
and the ad platform connections (built last, decision 183), Color Studio,
and what Production and Company Reports hold.

**Slice 38b, an estimate's tax from QuickBooks, is on staging** (not
production): where a Location has QuickBooks connected, the estimate's tax
box shows QuickBooks' rate in place of the town list. Staging's Intuit test
company has no automated sales tax, so it answers "no tax" there; Four
Corners' real company answered 8.1875% (decision 234).

**Slice 38c is on staging too** (not production): the deposit chosen on
the estimate (percent, flat or none, before tax); a sale recorded at its
price before tax; the commission advance only for a deposit of 25% or more;
and at signing the deposit invoice made and emailed by QuickBooks. **For
Jacob to know:** sales with tax were being recorded with the tax in the
sold price; that is corrected from now on, and earlier sales are unchanged.

**Slice 38d is on staging too** (not production), so slice 38 is complete
(decision 236): payments made in QuickBooks are read onto the job every
fifteen minutes; a payment taken another way and recorded in Backoffice goes
to QuickBooks once it counts; **Make the final invoice** on a Project's
Payments has QuickBooks make it, work out all the tax and email it; a lost
lead's QuickBooks estimates are marked rejected. **Not yet run end to end
against a real QuickBooks company:** the first Four Corners estimate after a
production deploy is that test, and needs Jacob's word.

**Slice 39, production from the accepted estimate, is on staging** (not
production; decision 237,
[../slice-39-production-from-estimate-plan.md](../slice-39-production-from-estimate-plan.md)):
a sold job is held out of Production's lists until its deposit is paid or
waived; the first work package starts from the signed estimate; a window's
last day fills in from its working days; the Brand Ambassador package is
carried over; the job's page shows **Where this job is**. To look at it on
staging, as the Owner: open any job (Production > Workspace): the line of
steps is at the top, and **Next** jumps down the page.

**Slice 40, the estimate and its presentation, is on staging** (not
production; decision 238,
[../slice-40-estimate-and-presentation-plan.md](../slice-40-estimate-and-presentation-plan.md)):
each room's price on the presentation; on the estimate, **Add work** has
**Add it to other rooms too**, and removing work offers every room that has
it; the customer agreement has **I have read and agree to the terms below**
at the top. **To look at on a tablet:** that top button, on a real signing,
ticks the box by the signature and scrolls down to it.

**Slice 41, the handoff, is on staging** (not production; decision 239,
[../slice-41-handoff-plan.md](../slice-41-handoff-plan.md)): the answers are
saved as they are typed until the handoff is complete, and question 10 asks
for the job's Company Cam link, shown on the job's page. **For Jacob to
confirm:** that the link is required, as "completed" was read.

**Production is at ec30707 (2026-11-30, decision 240):** slices 38b to 41
are live, with the Company Cam link optional. **Next for Jacob:** one real
Four Corners estimate end to end: the tax comes back from QuickBooks, the
customer signs, the deposit invoice arrives by email from QuickBooks.

**Step 40b, closets, is on staging** (decision 240): a room or line item
marked as a closet, and an option's closets taken out and put back in one
go.

**Slice 42, goals, is on staging** (decision 241,
[../slice-42-goals-plan.md](../slice-42-goals-plan.md)): Settings >
Locations > **Sales goal this month** > **Change** sets a year month by
month; the Executive Board shows the quarter and the year against them.

**Slice 44, colors, is on staging** (decision 242,
[../slice-44-colors-plan.md](../slice-44-colors-plan.md)): adding a color on
a job ticks the rooms of the signed estimate (**The whole job** for all),
and chooses the manufacturer and product from the price book's paints.

**Slice 43a, the calendar's Month view, is on staging** (decision 243).
**Waiting for Jacob:** Google's side and four answers for connecting Google
Calendar ([../slice-43-calendar-plan.md](../slice-43-calendar-plan.md));
four answers for slice 45 (45a's three, and 45b's third)
([../slice-45-production-edge-cases-plan.md](../slice-45-production-edge-cases-plan.md));
which terms and figures want a hover explanation; whether each salesperson
has goals of their own (slice 42).

**Step 45b, the signed walkthrough sheet, is on staging** (decision 244,
merged 2026-12-03,
[../slice-45-production-edge-cases-plan.md](../slice-45-production-edge-cases-plan.md),
"The photo as built"). To look at it, as a job's Production Manager or a
manager, on a job whose walkthrough is recorded and punch list is done:
Completion > **Customer signoff**. With **In person**, Record without a file
is refused; add a photo and Record, and the sheet is on the signoff, opens,
and is in the job's history. With **By phone**, it records without one.

**Plan check after 45b (decision 122),** against product-architecture.md 6.8
(Closeout), 7.9 (Overrun / failure) and 13 (My Banana customer portal):

- **In the plan, not built:** the customer signing the final walkthrough
  themselves (13, "sign proposals/change orders/final walkthroughs"; 45b's
  question 3); the PCA checklist as a form in the app (6.8, added
  2026-10-13); and the completion package for a replaced subcontractor
  (7.9, 45a).
- **Out of date in the plan:** 6.8's "Not built yet" line still lists
  financial close and photos, which slice 19 (decision 170) and slice 16
  built. Left as it is for Jacob's word on correcting old lines.
- **Built, not in the plan's words:** the sheet is required only in person,
  may be a PDF, and is not asked for when the customer is not fully
  satisfied (decision 244).
- **The next step from the plan** is 45a, the completion package (7.9). It
  waits for Jacob's three answers in the slice 45 plan.

**The first walkthrough on production (decision 233)** is sorted in
[../walkthrough-2026-11-23.md](../walkthrough-2026-11-23.md): one bug fixed,
the rest proposed as slices 39 to 45, waiting for Jacob's answers there.

## Also waiting for Jacob

- PaintScout's eight test contacts ("Backoffice Test 01" to "08", at ABQ)
  can only be deleted, which cannot be undone, so they are his to delete.
- Whether the presentation lists each room's work in the customer wording
  the rates already carry ("Bedroom: Paint Walls, Paint Doors").
- Connecting each Location's QuickBooks company in Settings > Integrations,
  once the Location exists (live keys are set up, decision 223).
- On staging: the three browser steps for slice 36 (sign an agreement on a
  sample lead, **Email a copy**, the Audit Log entry).
