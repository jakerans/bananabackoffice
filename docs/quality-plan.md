# Banana Backoffice quality plan

**Prepared 2026-12-18 against `e417f3c`. Product direction for the four-phase
sequence is LOCKED. Jacob authorized all four phases.** The
[current scorecard](#phase-4-scorecard) distinguishes tested results from
outstanding acceptance. Unsettled targets remain PENDING. Q01–Q14 are review labels,
separate from feature checkpoint and slice numbers.

## What counts as a 10

An employee can finish the right job at the right location without coaching,
the next person knows what they own, and the numbers still agree after a
failure. A maintainer can change one workflow and prove the others still work.
If the system goes down, Banana can recover within agreed limits.

Grade the workflows already built against [the product goals](product-architecture.md)
sections 26 and 27. Deferred products, new integrations and unresolved business
rules stay on their existing tracks. Keep Laravel, Livewire, Flux, Tailwind,
one shared set of records and the current location boundaries. Keep the
[design system](design-system.md) and [permission model](permission-model.md).

For each category record its baseline, target, result, tested version,
environment, date, evidence and remaining risks. Use **unverified** when
evidence is missing. A 10 requires the listed evidence, successful checks
after the last relevant change, and Jacob's acceptance. No average can
compensate for an incorrect balance, unauthorized access or an unproven restore.
Reopen a rating after a regression or a change that invalidates its evidence.

| Category | Starting score | Evidence required for 10/10 | Checkpoints |
| --- | ---: | --- | --- |
| Business logic and product design | 8.5 | Every critical transition has an owner, recovery path and tested result. Independent financial examples reconcile to the cent. | Q02, Q05, Q07, Q12 |
| User experience | 7 | Staff complete the task trials below unaided, understand the next action and recover from mistakes. | Q01, Q10–Q14 |
| Visual design and branding | 8 | All built page types pass a consistent hierarchy, typography, state and brand review, including printed and customer-facing output. | Q10–Q13 |
| Mobile experience and accessibility | 6.5 | All in-scope journeys pass the device, keyboard, assistive technology and WCAG 2.2 AA checks below. | Q10–Q13 |
| Technical foundation | 8.5 | Important rules have one authoritative implementation. Both database engines support existing data and fresh installs. Failure and recovery paths are explicit. | Q01, Q05–Q09 |
| Code quality and maintainability | 7 | Critical logic is independently testable and statically checked. Each remaining exception has a reason and review date. | Q07–Q09 |
| Permissions and accountability | 8.5 | The role and location matrix passes on reads, changes and exports. Every sensitive change is attributable. | Q05–Q07, Q13 |
| Performance and scalability | 6 | Query growth, latency, responsiveness and background processing stay within budget under representative load. | Q01, Q08, Q14 |
| Integration reliability | 6.5 | Replays and interruptions preserve one intended financial result. Ambiguous outcomes are reconciled before another send. | Q05, Q07, Q14 |
| Automated testing | 9 | Critical paths and failure cases run reliably on supported platforms, with explicit coverage for browser-only behavior. | Q01–Q09, Q13 |
| Security and dependency management | 5.5 | No unresolved reachable critical or high findings, no unreviewed advisories, recurring checks and a documented independent review. | Q01, Q03, Q06, Q14 |
| Production resilience and recovery | 5.5 | An isolated restore meets agreed loss and downtime limits. Missing backups, stalled work and failed integrations trigger actionable alerts. | Q04, Q14 |
| Documentation | 7 | Current instructions match verified behavior. A second operator can follow setup, incident and recovery instructions without undocumented knowledge. | Q01, every change, Q14 |

## How to run the work

Follow [the collaboration agreement](collaboration.md). Jacob reviews each
phase as a unit. Lettered steps organize the work inside it. Record new
decisions with the change that uses them.

- Before each step, state the behavior being protected, the evidence to
  collect and how to reverse or contain a failed change. Use fictitious
  fixtures, fake external services and isolated test databases. Keep personal
  information, secrets, real documents and raw operational logs out of Git.
- For implementation, run focused tests, format changed PHP, build changed
  assets, run `composer test`, push the approved branch and confirm SQLite
  and MySQL 8.4 for that commit. Check both fresh migrations and upgrades
  from a representative prior schema for schema changes. Keep an explicit
  recovery path for any data conversion.
- Review on staging where appropriate. Record results, architectural choices,
  deviations, remaining risks, exact browser steps and decisions needed.
  Compare merged work to the product architecture and stop. Keep production
  releases, real external sends and restores under Jacob's explicit control.
- Assess urgent active risks immediately. A waiting vendor, environment or
  owner decision should be reported with its impact and the next independent
  step within the approved phase. Never mark the blocked step complete.

**How to use the order.** Start with Q01a. If the inventory confirms the
money defect or an exposed dependency on a deployed version, bring the
corresponding Q02 or Q03 fix forward immediately. Use the isolated tests
and normal release checks even for an urgent fix. Finish Q01b before
relying on local browser results. Collect Q01c measurements before changing
the relevant screens. Record any fixes already applied to that baseline.
While the restore drill awaits an isolated destination, Q05 can proceed.
Q04 stays open until proved.

## Phase 1 — Protect the business

### Q01 — Establish a reliable baseline and triage immediate risks

**Why first.** The local database was nine migrations behind. Home failed on
a missing crew updates table. The normal test command hit a 128 MB PHPStan
limit. The audit also found a money parsing error and dependency advisories.

1. **Q01a — Inventory and triage.** Record the actual local, staging and
   production revisions where access permits. Compare migration status and
   dependency locks. Refresh the PHP and npm audits, separate runtime from
   build exposure and flag any urgent containment action to Jacob immediately.
   Until Q02, advise staff to use a period for cents and check the displayed
   dollar amount before saving. Flag the contradictory restore claim in the
   [documentation index](README.md) against [decision 217](decisions.md)
   and the [untested procedure](recovery-procedure.md). Report only.
   No changes to files, services, databases or deployments in Q01a.
2. **Q01b — Reproducible development.** Bring a separate disposable database
   through the outstanding migrations. Preserve the existing local records.
   Verify a fresh install and an upgrade. Fix the project-level analysis
   memory setting and the Windows Node lookup in the queue formatter test.
   Keep analysis at least at level 7 and document intentional fixture skips.
   Correct the index's restore status when updating the setup instructions.
3. **Q01c — Capture the starting measurements.** On the same synthetic data,
   measure the task trials below, query counts and response times. Record
   role, location, device, data volume and commit. Get a baseline for Home
   with daily updates, blockers, outstanding billing and an unassigned task.
   Arrange staff observations early. Do not delay urgent fixes for scheduling.

**Pass when** the environment differences and risks are explicit, Home opens
for each role on the current test schema, the standard suite runs without a
manual memory override, and every baseline has a measurement or named gap.

#### Q01 evidence — 2026-12-18

**Release inventory.** At inspection, Forge reported production at
`ec307073` (November 30) and staging at `e417f3c2` (December 14), the
same revision as GitHub main. The difference was 46 commits and ten
migration files. These are release comparisons. No direct production
database migration check or dependency inspection was performed. Review
all intervening changes before a separately authorized production release.

**Local environment.** The Phase 1 working tree started at `e417f3c`.
The existing Herd SQLite database had 123 of 132 migrations. Nine changes
from December 2–14 were pending, including the daily update and blocker
tables needed by Home. Its migration, lead and project counts were unchanged
after the checks. The existing Herd browser session still needs a current
schema for a full walkthrough. Verify deployed revisions and migration
status separately before attributing a local failure to another environment.

**Repeat the isolated checks.** Use a temporary testing environment, with
SQLite, a separate configuration cache, no database URL override, array
mail, session and cache drivers, and no external services. Check
`php artisan config:show database.connections.sqlite.database --no-interaction`
against the intended temporary file before each migration run. Stop on a
mismatch. Keep the working database out of both exercises.

1. Start with an empty temporary database. Run
   `php artisan migrate --no-interaction`, check
   `php artisan migrate:status --no-interaction` and run
   `php artisan db:seed --class=LocalDemoSeeder --no-interaction`.
2. In another empty file, pass one `--path` per migration through
   `2026_11_30_185004_add_closets_to_estimates` to the migration command.
   Run the same demo seeder before applying the remaining migrations.
   Check the pending count before the upgrade and compare final counts with
   `php artisan db:show --counts --no-interaction`.
3. Both paths finished with 132 migrations, three locations, seven staff
   and eight grants. The upgrade applied all nine pending migrations.
   The disposable files were removed. This sample covered existing staff
   and access data. A production-sized historical upgrade remains unmeasured.

**Runner.** Use `composer test`. PHPStan now gets 1 GB at level 7 independently
of PHP's 128 MB CLI default. Install Node on the test runner's PATH. The
device-time formatter ran on Windows with Node 24.19.0 and passed five
assertions. The two private PaintScout comparisons can skip when their local
fixtures are absent. Never put those fixtures in Git.

**Home baseline.** Windows, PHP 8.4.26, Laravel 13.46.0, Pest, in-memory
SQLite, single requests. After one warm-up run, four separate PHP runs
produced identical query counts. Times below are the median elapsed from
route matching to the handled response, rounded to whole milliseconds.
Temporary test instrumentation counted database queries within that interval.
Setup, network transfer and browser rendering are excluded.

| Screen and synthetic fixture | Queries | Median ms |
| --- | ---: | ---: |
| Home, Owner, one location without jobs | 49 | 61 |
| Home, Leadership, same setup | 44 | 54 |
| Home, Finance, same setup | 27 | 41 |
| Home, Location Manager, same setup | 48 | 54 |
| Home, Call Center Agent, same setup | 23 | 39 |
| Home, Sales Consultant, same setup | 34 | 51 |
| Home, Production Manager, same setup | 36 | 50 |
| Production Home, daily updates for one job and two packages | 58 | 106 |
| Production Home, one package with three unresolved blockers | 56 | 59 |
| Production Home, unclaimed handoffs among six jobs across two locations | 60 | 67 |
| Finance Home, one signed-off job awaiting billing among three jobs | 32 | 26 |
| Finance Receivables, one job with an outstanding final balance | 18 | 33 |

All seven roles opened Home successfully on the current test schema.
Repeat the scenarios in [DashboardTest](../tests/Feature/DashboardTest.php),
[HomeCrewBlockersTest](../tests/Feature/Attention/HomeCrewBlockersTest.php)
and [ReceivablesTest](../tests/Feature/Projects/ReceivablesTest.php).
For each populated case compare the first authorized request by the named
role. Outstanding evidence includes employee task trials, field phones
and tablets, browser timings, representative MySQL load and peak concurrency.
Capture those baselines before changing the screens under comparison.

### Q02 — Prevent financial entry errors

**Depends on Q01a.** Keep this fix narrow. If an active security exposure
requires immediate action, move the affected Q03 fix ahead of Q02.

1. **Q02a — Define and test accepted amounts.** Inventory callers of
   [Money::toCents](../app/Support/Money.php) and other amount parsers.
   Recommend US dollars with optional correctly grouped thousands and a
   period for cents. Reject ambiguous punctuation and embedded spaces with
   a specific correction. Preserve each workflow's rules for zero, refunds,
   maximums and rounding. Confirm the input convention before changing it.
2. **Q02b — Apply it end to end.** Cover costs, payments, deposits, payouts,
   credits, change orders and warranty expenses. Keep failed input editable.
   Prove invalid entries cannot change a balance, make a ledger entry or send
   an external request. Review any suspected historical discrepancies through
   an owner-approved reconciliation, with no automatic historical rewrite.

**Pass when** `12.50` yields 1,250 cents, `1,250.00` yields 125,000 cents,
and `12,50`, `1 2.50` and invalid groupings cannot silently become different
amounts. An independent reviewer can trace the saved amount to the ledger.

**Phase 1 implementation.** The shared parser validates the complete amount
before stripping thousands separators. It supports a leading dollar sign and
one or two fractional digits. Existing limits, signed change orders and
permitted zero amounts remain workflow-specific. Focused coverage includes
pricing, estimates and project finance. No historical values were rewritten.
Until deployed, use a period for cents and confirm displayed amounts.
For suspected past errors, flag them for Finance and obtain approval before
reconciliation. If a regression appears, pause affected entry until corrected.

### Q03 — Close dependency risks and prevent recurrence

**Depends on Q01a.** The review found 114 PHP advisories excluding development
packages, 26 rated high, and two npm packages flagged. Recount on the target
revision. A package match alone does not establish production exposure.

1. **Q03a — Resolve findings.** Document affected versions, environment,
   reachability, fixed versions and temporary mitigations. Prioritize exposed
   runtime paths and exposed build tools. Bring Jacob the smallest compatible
   update groups, tradeoffs and rollback plan for dependency approval.
2. **Q03b — Upgrade in tested groups.** Check login, two-factor authentication,
   Livewire actions, signed links, attachments, PDF output and asset builds.
   Retain lockfiles, compare behavior before and after and rerun both audits.
3. **Q03c — Automate review.** Extend the existing GitHub Actions dependency
   coverage to Composer and npm. Run audits on changes and on a schedule.
   Flag new high or critical findings before merge. Track any verified
   non-applicable finding with evidence, owner and expiry. Never suppress
   an entire class of warnings.

**Pass when** both audits have an accountable disposition for every finding,
no applicable high or critical risk remains, and a test finding reaches
the designated reviewer. Recheck the deployed build separately.

See [security notes](security-notes.md) for the dependency groups, audited
versions, rollback approach and remaining notification checks.

### Q04 — Prove recovery before relying on it

**Depends on Q01a and Jacob's authorization for the drill.** Preserve the
existing production recovery roles in [the procedure](recovery-procedure.md).

1. **Q04a — Agree on the failure limits.** Propose at most one hour of data
   loss on total server loss and restoration of critical work within four
   hours. Confirm the acceptable window separately for a bad write, a lost
   file and a lost bucket. Verify backup age, retention, log availability and
   access. Estimate isolated infrastructure costs before committing to them.
2. **Q04b — Rehearse in isolation.** Jacob controls access and restore actions.
   Use an isolated destination with outbound traffic, email, scheduled work
   and accounting writes disabled. Confirm destination identity before any
   restore. Restore to a chosen point, recover a deleted file and prove the
   application can read the secondary file copy. Never overwrite production.
3. **Q04c — Verify and monitor.** Reconcile counts, balances, audit sequence,
   signed agreements and private files with the known recovery point. Record
   elapsed time, data gap, failures and cleanup. Test an alert for a missing
   backup as well as a failed backup. Include stale scheduler and sync alerts.

**Pass when** the measured drill meets the agreed limits, a second operator
can follow the corrected procedure under Jacob's supervision, and missed
backups trigger the agreed response. Retest after material infrastructure
changes and at the agreed interval.

### Q05 — Make QuickBooks retries safe

**Depends on Q02 and a reliable test environment.** Start with
[final invoices](../app/Actions/QuickBooks/MakeFinalInvoiceInQuickBooks.php).
The remote invoice can exist before its local ID is saved. A lost response
is a risk identified in code, not an observed duplicate.

1. **Q05a — Define operation identity.** For each invoice, payment, reversal,
   estimate and delivery operation, document what counts as the same intent,
   how to detect success and who resolves uncertainty. Verify current provider
   support per endpoint. Propose durable operation records and stable
   [Intuit request IDs](https://static.developer.intuit.com/output_html/qbo/docs/learn/learn-basic-field-definitions.html)
   for supported writes. Review schema and retention tradeoffs with Jacob.
2. **Q05b — Prove the final invoice path.** Reserve one operation under a
   short transaction, recheck authorization and state, then call the provider
   outside long-held database locks. Reconcile the remote ID and local audit
   atomically. Preserve one operation across retries of the same intent.
   Test two tabs, a timeout after provider acceptance, a crash before local
   save and a lost database commit. Distinguish a genuinely new invoice.
3. **Q05c — Extend by operation.** Apply the proven approach separately to
   deposits, estimates, payments, reversals and delivery. An uncertain email
   must show a named owner and a verification path before another send.
   Preserve Finance fallback when a sender loses access. Verify delayed sync,
   token renewal, reconnection and corrections without double counting.

**Pass when** every simulated interruption yields one reconciled result or
an explicit unresolved item that prevents blind replay. Verify using fakes
and an approved sandbox. Keep any live verification separately authorized.

**Phase 1 implementation.** Accounting writes carry a 48-character request
ID derived from the QuickBooks company, endpoint, operation and intent.
The invoice intent includes the job, deposit or final kind and previous
invoice ID. A replacement after a void starts a new intent. Payments use
the local payment ID, customers the lead ID and estimate creates the option
and replaced remote ID. Updates, deletions and voids include the submitted
values and remote version. A renewed connection to the same company retains
the same request ID for an unchanged write.

Manual and remote issuance share a per-job cache lock. Brief database locks
protect state checks and the final save with its audit entry. The network
call runs between them. Returned customers and pre-tax amounts must agree
with the request. If they disagree, stop and compare both records in Finance.
Do not create a replacement to bypass an uncertain result. A provider fake
exercises duplicate requests and lost replies. Provider retention and actual
endpoint behavior still need an authorized sandbox check. If a regression
appears, suspend affected writes and reconcile outstanding attempts before
rolling back code that sends request IDs.

**Operation receipts and email review.** Migration 133 stores permanent
receipts and a nullable reference on the invoice. The app records IDs,
hashes, timestamps and outcomes. Accounting retries reject changed payloads
under the same intent, excluding a recalculated invoice due date. A known
invoice ID is read back after an interrupted local save. A previously
unknown response still depends on provider duplicate protection.

Email uses a separate receipt per attempt. Only a successful response for
the same invoice with `EmailSent` clears the attempt automatically. This
confirms a send by QuickBooks. It cannot prove inbox arrival or customer
readership. **Check invoice email** on Home leads to a human check of
QuickBooks history. Location Finance handles both types. The job's current
authorized salesperson can also handle its deposit. A retry verifies the
company and address against the receipt. If the address or application
signing key changed, leave the retry blocked for investigation. A confirmed
send clears the task without an additional email. Earlier attempts without
receipts have no reconstructed history.

Isolated SQLite exercises covered fresh setup and 132 → 133 → 132 → 133
with foreign keys checked and the seeded staff, grants and locations intact.
Rollback was exercised only on empty receipt data. On a populated system,
preserve the table and invoice references, suspend sends and use a forward
fix. Never drop the history to roll back application code.

## Phase 2 — Prove the rules and make growth safe

Jacob authorized Q06–Q09 on 2026-12-19. The starting revision is
`07e99e5`. Plan for ten staff using Backoffice at the same time and test
with fifteen to allow 50% growth. Separate synthetic lab results from
field acceptance. Phase 1 recovery, sandbox and device checks stay open.

### Q06 — Verify access and accountability

**Depends on Q01b.** Include the new recovery and integration actions as
they become available. Preserve the existing separation of permission,
location and assignment.

1. **Q06a — Map the boundaries.** Build a test matrix for a single location,
   several locations with different roles, explicit company access, no grants,
   disabled accounts and impersonation. Include a customer with jobs in two
   locations. Cover staff screens, customer presentations, printed crew
   copies, file downloads, search, notifications, reports and exports.
2. **Q06b — Exercise changes in access.** Test switching locations, removal
   of the original sender's access, stale tabs, concurrent role changes and
   the last active Owner rule. Verify the required two-factor policy, server
   checks for every sensitive change and the effects of deactivation.
   Review existing grant constraints before proposing schema changes.
3. **Q06c — Trace the change.** Verify actor, impersonator, location, subject,
   reason and permissible before/after values. Prove rollback removes both
   the change and its audit entry. Check that logs and customer-facing
   content exclude private data and internal financial figures.

**Pass when** all allowed and denied cases behave as intended, access loss
takes effect on the next protected request, and an independent defensive
review against the applicable [OWASP ASVS controls](https://owasp.org/www-project-application-security-verification-standard/)
has no unresolved high-impact findings.

### Q07 — Prove the complete business lifecycle

**Depends on Q02, Q05 and Q06.** Use one fictitious household, two jobs,
two locations, multiple estimate options and independently calculated
expected results. Retain each numbered record throughout the trial.

1. **Q07a — Intake through sale.** Race two setters for one lead, cancel and
   rebook, capture a no-show and a return visit, exercise Pending and Rehash,
   then select and sign one option. Verify assignment, time zones, pricing,
   discounts, tax, deposit and the immutable signed snapshot after a price
   book change. Include a branch where the sale is lost.
2. **Q07b — Sale through signoff.** Verify deposit hold and approved waiver,
   interrupted Sales handoff, claim by Production, scope and color review,
   crew acceptance, revised work order, schedule change, daily blocker,
   inspection, punch verification and signoff. Preserve the requirement that
   an open punch item prevents signoff. Defer unresolved crew replacement rules.
3. **Q07c — Signoff through reconciliation.** Test outstanding receipts,
   final billing and margin approval in either order, split payments, credit,
   reversal, write-off, financial close, warranty impact and compensation.
   Compare the job, Receivables, Finance reports, payroll figures, scorecards
   and provider records against independent examples. Include month-end and
   two locations. Document intended differences in timing and definitions.

**Pass when** every handoff identifies who acts next, every amount reconciles
to the applicable approved formula, and interruptions cannot lose work or
silently advance the wrong job. Preserve separate states for payment,
production and scheduling. Bring unsettled policy to Jacob before changing it.

### Q08 — Remove bottlenecks and prove capacity

**Depends on Q01c and Q07's reference results.** Measure before optimizing.

1. **Q08a — Establish repeatable load profiles.** Use synthetic data at
   100, 1,000 and 10,000 invoiced projects, including paid history, mixed
   locations, multiple contacts and open balances. Record machine, database,
   concurrent staff, dataset, warm/cold cache, query count, time and memory.
   Select the acceptance load from peak staffing and an agreed growth margin.
2. **Q08b — Fix Receivables first.** [Receivables](../resources/views/pages/finance/⚡receivables.blade.php)
   currently calls [Payments::for](../app/Support/Projects/Payments.php)
   for each matching job before removing settled balances. Batch the reads,
   aggregate where appropriate and bound displayed rows. Keep totals across
   all eligible records. Prove credits, voids, partial payments, age buckets
   and location boundaries still match the reference results.
3. **Q08c — Repeat for Home and other hot paths.** Start with invoice follow-ups
   in [MyWorkToday](../app/Support/Attention/MyWorkToday.php), then measure
   Leads, Calendar, the queue, customer timeline and reports. Review query
   plans before adding indexes. Include peak queue claims and scheduled sync
   while employees work.

**Proposed pass criteria.** For a fixed result page, multiplying paid history
by ten adds no per-project queries. Add query-count regression tests. At
agreed peak load, routine server requests finish within 500 ms at the 95th
percentile. Measure provider calls and large exports separately. The queue
continues ticking every minute and the fifteen-minute sync keeps up without a
growing backlog. For staff pages, target the [Core Web Vitals](https://web.dev/articles/vitals)
75th percentile by device class of LCP ≤ 2.5 s, INP ≤ 200 ms and CLS ≤ 0.1.
Label lab measurements separately until representative field data exists.

### Q09 — Make changes safer and easier to review

**Depends on Q06–Q08 for behavior and performance comparisons.** Preserve
the framework and existing application structure. Avoid a wholesale rewrite.

1. **Q09a — Map the responsibilities.** Start with Lead details, Project work,
   Customer details, Appointments and Estimate builder. Identify duplicated
   decisions, data access, critical calculations and state shared between
   components. Protect current behavior with tests before moving it.
2. **Q09b — Pilot one extraction.** Move a coherent responsibility from the
   2,431-line Lead page into the existing action or support structure, leaving
   presentation and transient UI state in Livewire. Compare queries and
   rendered behavior, including validation, back navigation and focus.
   Roll back the extraction if it introduces new coupling or slower requests.
3. **Q09c — Extend only proven changes.** Repeat one responsibility at a time.
   Address the PHPStan gap in [page components](../phpstan.neon) by moving
   business rules into analyzed PHP and evaluating supported analysis of the
   remaining page code. Add architecture checks where they prevent recurrence.
   Keep a list of remaining unanalyzed critical paths and resolve each.

**Pass when** a developer can locate each critical rule in one authoritative
place, change it under focused tests, and get useful static analysis on it.
No new broad ignores, duplicated rules, access changes or performance regressions.
Line count is a review signal, never the acceptance test.

### Phase 2 evidence — 2026-12-19

**Q06.** The matrix below maps controls to executable examples under
[tests/Feature](../tests/Feature). Revoking access and disabling staff now
share one locked continuity check. Two processes cannot both remove the
last two usable Owners. See [security notes](security-notes.md), item 16.
Existing unique grant constraints suffice. Two-factor enforcement remains
configurable under decision 221. No deployment setting changed.

| Scenario | Checks and expected boundary |
| --- | --- |
| Single, mixed, company-wide and zero grants | AccessGrantTest, CurrentLocationTest, ReceivablesPerformanceTest and FinanceReportsTest. Selection narrows current rights. An unauthorized location contributes zero and losing the final Finance grant blocks the next request. |
| Deactivated, unverified, impersonated or stale | DeactivatedStaffTest, RequiredTwoFactorTest, ImpersonationTest, OwnerContinuityTest and StaffAuditEventsTest. Check the actor, actual Owner eligibility, old tabs and simultaneous changes. |
| Shared customer, search and files | CustomerVisibilityTest, CustomerListTest, CustomerJourneyTest, HouseholdLifecycleTest and AttachmentsTest. Customer access alone grants no access to private jobs, notes or files at the other location. |
| Presentation, print, notices and reports | EstimatePresentationTest, WorkOrderTest, AttentionSweepTest, Sales/ReportsTest and FinanceReportsTest. Limit presentation and crew information, notices and exports to the intended audience. |
| History, role removal and accounting retries | RecordAuditEventTest, AuditAtomicityTest, StaffAuditEventsTest and EstimateTaxFromQuickBooksTest. Preserve actor, impersonator, subject, scope, reason and approved fields. Roll back both writes on failure. Recheck current Finance scope or deposit assignment before retry. |

NeedsAttentionTest also checks access changes after a notice was saved.
The current owner, permissions and location govern access to the record,
including in counts and feedback actions. An unresolvable legacy notice
keeps its date and read status but falls back to a generic dashboard link.

This is a code and regression review. Independent assessment against
[ASVS](https://asvs.owasp.org/) and confirmation of deployed two-factor
settings remain open. No certification is claimed.

**Q07.** [HouseholdLifecycleTest](../tests/Feature/Projects/HouseholdLifecycleTest.php)
keeps the same household and two locations from qualified leads through
financial close. Each location uses final invoice F-1. The test includes
missed and rebooked appointments, Pending, Rehash, a separate lost lead,
multiple options, a price change after signing, an interrupted handoff,
deposit hold and waiver, revised work, blockers, punch, receipts and both
orders of billing and margin approval. Production signoff never settles a
balance. A credit changes revenue. A write-off clears debt separately.

| Independent reference | Expected outcome |
| --- | --- |
| First job | $10,000 less 10% plus $495 tax gives $9,495. A $100 credit, $4,500 deposit, $2,000 ACH and $2,895 card settle it. The reversed $200 contributes zero. |
| Cost and pay | $8,900 revenue less $3,900 crew and $400 materials leaves $4,600. Commission is $690 split into $337.50 and $352.50. A later $90 warranty cost affects lifetime profit. |
| Second job | $2,000 with a waived deposit. $1,850 collected and $150 written off. Gross profit is $1,200. |
| Both locations | Cash received totals $4,500 in October, $6,745 in November and zero in December. No open balance remains. |

QueueConcurrencyTest separately races two setters for the last lead.
EstimateTaxFromQuickBooksTest uses a provider fake for delayed collection
and reversal. $352 plus $28.82 tax less $176 at month end and $100 on the
next day leaves $104.82. Removing that payment restores $204.82. This
exposed a last-day omission when SQLite stored midnight with a date.
Finance reports and performance now use the same counted payments from
the first date up to, but excluding, the day after the end. No historical
rows were changed. A controlled clock also reproduced a redundant estimate
sync when saving a response crossed a second. The locked edit now precedes
the response and all sent options record the same estimate timestamp.
Real provider reconciliation remains a sandbox check.

**Q08.** Reproduce the single-user lab by setting `BACKOFFICE_PROFILE=1`
for `php vendor/bin/pest tests/Feature/Projects/ReceivablesPerformanceTest.php`.
Windows, PHP 8.4.26, SQLite 3.53.4 in memory, two locations, separate
customers and contacts, two partial balances, the remainder paid. The
second request at each size is shown. Home measures MyWorkToday tasks
alone. Each cell gives SQL statements and elapsed milliseconds, before
and after batching. Single samples are directional.

| Paid and partial jobs | Receivables before → after | Home tasks before → after |
| ---: | --- | --- |
| 100 | 513 / 125.3 → 19 / 24.5 | 519 / 118.7 → 21 / 11.1 |
| 1,000 | 5,013 / 1,042.6 → 19 / 27.5 | 5,073 / 1,142.3 → 21 / 16.2 |
| 10,000 | 50,013 / 10,406.5 → 19 / 65.4 | 50,613 / 10,997.6 → 21 / 67.4 |

Peak PHP memory fell from 210 to 66 MiB. Separate indexed sums avoid
multiplying invoices by payments. The database still examines history.
Detailed ledgers load together for the 25 visible rows per section.
Totals include every matching row. The same net calculation serves the
ledger and summary. The standard suite compares 10 with 100 jobs and
checks paging, return links, switching locations, approvals, reversals,
refunds, credits, write-offs and voids. No new indexes were required.

The payment poller also used to open every historical ledger. It now
compares each active provider invoice with counted payments against that
same invoice and job. Unsent payments and reversals remain eligible.
Add `tests/Feature/Performance/StaffReadTest.php` to the profile command.
At 100 / 1,000 / 10,000 linked invoices it used 621 / 6,021 / 60,021 queries
before and 20 at every size after. The 10,000 example went from 13,158.8
to 13.7 ms with two open invoices and local HTTP fakes.

**Concurrent lab.** Set only `BACKOFFICE_STAFF_READS=15` and run
`php vendor/bin/pest tests/Feature/Performance/StaffReadTest.php`.
Windows, PHP 8.4.26, 20 logical CPUs, 64 GB RAM. Fifteen PHP processes
share a disposable SQLite file with 10,000 invoices and a six-page mix.
Each has a separate initially empty view cache. A sixteenth process runs
the queue heartbeat and simulated QuickBooks payment sync. The clock
advances one minute each round. Each row reports warm server request times
in milliseconds and the largest per-process memory allocation in MiB.

| Page | Staff | Samples | Median | 95th | Max SQL | Peak MiB |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Leads | 3 | 93 | 88.1 | 103.6 | 24 | 66 |
| Finance reports | 2 | 62 | 161.9 | 187.7 | 33 | 66 |
| Receivables | 3 | 93 | 131.9 | 168.4 | 20 | 66 |
| Calendar | 2 | 62 | 88.7 | 103.1 | 35 | 66 |
| Queue | 3 | 93 | 85.8 | 102.2 | 45 | 68 |
| Customer journey | 2 | 62 | 106.9 | 131.5 | 50 | 70 |
| All | 15 | 465 | 98.2 | 176.8 | 50 | 70 |

Warm requests met the proposed 500 ms target. Median first request was
5,200.2 ms with every worker compiling its own views. In an earlier
single-worker diagnostic, six GETs on a small fixture took 9,970 ms
combined with empty caches and about 320 ms with precompiled views.
Verify cache warming and first requests on deployment infrastructure.
The first read-only trial had Finance reports at 820.7 ms p95 before
grouping cash in SQL and 153.3 ms after. The table is the later mixed run.

In the final round three setters requested the same last lead and only
one received it. All 31 queue checks succeeded in at most 998.6 ms.
Three scheduled polls completed in at most 74.1 ms with six faked invoice
reads. This accelerated check cannot prove sustained throughput, real
provider latency, MySQL load, exports or device Web Vitals. Thousands of
simultaneously unpaid jobs are unmeasured. Home and boards can load all
open ledgers. A concurrent payment between total and detail reads can
require refreshing the display. Writes recheck the live ledger.

**Q09.** Lead details owns dialog state, notes and contact attempts.
LeadAssignmentChoices supplies eligible staff and visible workloads.
LeadRoutingChoices limits suggestions to permitted destinations.
LeadRoutingTest covers three locations, out-of-scope ZIP suggestions and
missing reasons. On the same local routing interaction, one warmup and
four samples gave 101 → 98 queries and median 255.7 → 249.7 ms. This
small timing difference is within normal variation.

| Remaining responsibility | Boundary to preserve |
| --- | --- |
| Project work | Readiness, schedule, crew, daily records and payout remain distinct. Queue return state travels with the job. |
| Customer details | Account links, notes and the journey honor independent lead and project visibility. |
| Appointments | Visit history, gaps, cancellation and closeout follow the current visit. Calendar and Sales Workspace share local-day grouping through AppointmentDays. |
| Estimate builder | UI owns option and form state. EstimatePricing owns prices and discounts. The signed version survives edits to the book. |

PHPStan level 7 now covers the PHP in all 83 Livewire page files. The
test-only extension recognizes public, nonstatic, zero-argument computed
getters as read-only properties with their declared return types. The old
unused-trait exception is gone. Blade expressions, Alpine, keyboard focus
and browser history still require interaction checks. Further extraction
requires a concrete rule or repeated query and a measured comparison.

## Phase 3 — Make everyday work easier

### Q10 — Fix shared accessibility and interaction problems

**Depends on Q01b and Q01c.** Small isolated fixes can be brought forward
for separate approval. Verify unchanged behavior before wider page redesign.

1. **Q10a — Repair forms.** On New lead, present a focused, linked
   [error summary](https://design-system.service.gov.uk/components/error-summary/)
   with matching field errors. Explain the actual minimum contact details,
   including the existing email-only option. Preserve entered values, keep
   focused controls clear of sticky footers and prevent repeated submissions.
   Extend the tested pattern to the highest-risk forms first.
2. **Q10b — Repair the shared shell.** Fit the account and location controls,
   notices and Menu at 320 CSS pixels. Preserve accessible names, skip link,
   correct current page and visible keyboard focus. Test long location names
   and a user with multiple roles. Keep genuine two-dimensional grids inside
   their own clearly usable scroll region.
3. **Q10c — Verify confirmations.** Apply the shared styled Flux pattern to
   every application-owned confirmation. Focus Cancel, contain focus, support
   Escape and Cancel, return focus to the trigger and reauthorize the locked
   target on confirmation. Test a record changed by another employee while
   the dialog is open. Preserve browser and operating-system permission flows.

**Browser acceptance.** At 390 × 844, open Leads → New lead. Press Save lead
with missing fields. See the summary without scrolling, follow each error,
correct it and confirm earlier entries remain. At 320 pixels, open the account
menu without horizontal page scrolling. On a linked sample lead, open Remove
link, press Tab and Shift+Tab, then Escape. Verify the link remains and focus
returns to Remove link. Repeat with Cancel.

### Q11 — Standardize visual hierarchy across page types

**Depends on Q10.** Keep the existing yellow, cream, ink and teal palette,
typography and restrained branding. Start with representative pages.

1. **Q11a — Define the states.** Inventory Home, record details, queues,
   lists, forms, calendars, reports, presentations, agreements and print/PDF
   output. Review normal, loading, empty, blocked, error, success and long
   content states. Check headings, spacing, number alignment, meaningful
   labels, contrast and color-independent status cues.
2. **Q11b — Pilot the patterns.** In Call Queue give one recommended action
   emphasis while keeping all permitted queues available. Jacob chose
   Next lead first, cancelled appointments second, then Rehash when due.
   In Receivables, show one
   clear all-clear state when nothing is owed. Preserve pending approvals
   and meaningful zero totals. Keep issue date distinct from email status.
3. **Q11c — Apply the approved patterns.** Reuse shared components in small
   groups by Center. Review each page type at desktop, tablet and phone sizes.
   Check homeowner and crew output separately for legibility and privacy.

**Browser acceptance.** Open Call Queue with all three queues due, then
with none due and a stale timer. Identify what to do and why without relying
on color. Open Finance → Receivables for an empty location, one with a pending
approval and one with overdue balances. Verify every actionable item, amount
and owner remains visible. Compare totals to Q07.

### Q12 — Shorten the workflows employees repeat most

**Depends on Q07, Q10 and Q11.** Prioritize by frequency, time lost and
cost of an error from Q01c. Each role gets a separate before/after review.

1. **Q12a — Contact Center.** Make the required lead details easy to complete
   first. Keep optional attribution available. Make returning-customer search,
   duplicate handling and the next call clear. Keep history and status visible
   while reducing the distance to Record attempt and Book appointment.
2. **Q12b — Sales.** Put Calendar view controls near the heading. Show closeout
   counts and a direct route to pending work without burying the schedule.
   Preserve urgent prompts. On Lead and Customer pages, keep the selected
   job, current stage and next eligible action visible. Let staff reach
   discovery, estimates, signed documents and history directly.
3. **Q12c — Production.** Start at My work today. Lead the manager to the
   exact customer, job and package for scope review, crew start, blocker,
   punch verification or cost submission. Preserve the return path to Home.
   Make interrupted handoffs recoverable and show who owns the next step.
4. **Q12d — Finance and leadership.** Keep the paired billing and margin
   actions together until each finishes. Make unemailed invoices, delegated
   requests and overdue balances distinguishable. From a board exception,
   make the responsible location, period, definition and permitted follow-up
   clear without broadening financial visibility.

**Browser acceptance.** With at least ten pending closeouts, open Calendar
at 390 × 844. Reach List and Month in the first viewport and open a pending
item directly. On a customer with two jobs, follow each role's Home action,
verify the job number at every step, return, refresh and resume. Confirm the
other job is unchanged. Repeat with only the permissions for that role.

### Phase 3 evidence — 2026-12-19

**Q10.** New lead and New customer share a linked error summary that
receives focus on a failed save. Field errors remain in place. The compact
header preserves accessible names. Wide tables get a keyboard stop when
they overflow. Confirmations use the shared Flux dialog or the same safe
Cancel pattern for forms with extra input. Estimate removal checks the
reviewed rooms again under the estimate lock. A new matching room blocks
the bulk removal until the employee reviews the change. Passkey, price
book and compliance changes also recheck their targets. Browser permission
prompts and permission boundaries are unchanged.

**Q11 state inventory.** These are the representative states and recovery
paths used for review. Some output is read-only. A blank or blocked state
there belongs at the source action. The table describes the checks to keep,
including cases covered by feature tests rather than viewport samples.

| Page type | Normal and long content | Waiting or empty | Blocked or error | Success |
| --- | --- | --- | --- | --- |
| Home | Group work by role with job, package and owner. Wrap long actions. | Keep work lists available between tasks. | Surface blockers and incomplete handoffs. | Resume a draft or see the next task. |
| Record | Identify the selected job and stage before its history. | Offer the permitted record choices. | Recheck visibility and stale actions. | Link to the matching agreement or next step. |
| Queue | Keep counts, instructions and all three controls. | Disable competing claims while waiting. Show calling hours or refresh interval when empty. | Show a stale timer to managers and explain a lost hold. | Show the claimed card and earlier attempts. |
| List | Show full totals, accessible scrolling and numbered links. | Distinguish zero owed from work awaiting approval. | Distinguish no authorized location from a clear location. | Open the exact payment or invoice. |
| Form | Put required details first and keep optional attribution. | Guard both submit actions during save. | Link each error and keep previous values. | Continue to the lead or capture another. |
| Calendar | Keep List and Month near the title with the oldest pending visit. | Keep the schedule available without pending reports. | Preserve urgent prompts and visit permissions. | Return to the schedule after closeout. |
| Report | Align numbers and identify location, period and current exceptions. | Separate missing targets from zeros. | Label missed targets in text. Restrict financial links. | Open the permitted location follow-up. |
| Presentation | Show homeowner options, scope and prices. | Keep unavailable options out of acceptance. | Restrict acceptance to permitted staff. | Carry the selected option into signing. |
| Agreement | Keep price, terms and signature legible at phone width. | Keep tax checks and retry visible where required. | Report missing consent, name or signature. | Display the signed snapshot. |
| Print and PDF | Keep job, package, revision and crew instructions together. | Wait for photos before printing. | Limit downloads to permitted packages. Flag unaccepted revisions. | Use the crew sheet without staff navigation. |

**Q12 role comparison.** These are changes in how staff reach work. No
employee completion time or ease score has been inferred.

| Role | Previous obstacle | New path |
| --- | --- | --- |
| Contact Center | Required details, next call and activity were easy to miss. | Quick capture explains that email alone works. Search returning customers, follow linked errors and jump to attempts or booking where allowed. One due queue is recommended in Jacob's order. |
| Sales | A backlog pushed Calendar controls down the page. Job choice could bury the current stage. | Switch views, open the first pending visit and expand the list as needed. Calendar includes visits in progress while the header counts overdue reports. Jump to discovery, estimates, history or the signed agreement on the authorized record. |
| Production | A handoff could lose its Home context. Related packages needed another lookup. | Home shows draft progress and package context. Continue the selected job, review scope, return to Home and reach the first outstanding repair. Crew start, blocker and cost gates stay in force. |
| Finance | One job could hide an independent task. Issue and email status were easy to confuse. | Track billing and margin separately. Keep approvals visible, distinguish delegated email and follow the numbered invoice. |
| Leadership | Monthly performance and current exceptions could look interchangeable. | Read the period, location and exception label, then follow the scoped link when authorized. |

**Browser evidence.** The local Herd endpoint was unavailable. A disposable
copy rendered synthetic Laravel responses with built assets in offline
headless Chrome. All 19 states at 320, 390, 768 and 1280 CSS pixels wide
and 844 high fit the page after fixing the agreement button and Home
shortcut. Samples included Home with two roles and a long location, Leads,
New lead, a linked lead, customer journey, both Calendar views, Call Queue
with all three due and with a stale timer and none due, Finance reports,
empty, pending and overdue Receivables, presentation, signing, the signed
agreement and crew work order. Month scrolls inside its own region.

At 390 pixels the view switch finished at y=229 and the first pending link
at y=422 in List with ten overdue visits. Offline Livewire response replay
focused the blank form summary at y=96. All four links focused their
fields. With a name entered it remained intact. Remove link initially
focused Cancel, wrapped simulated Tab both ways and restored focus on
Cancel and a browser close request. The account popover stayed within
320 pixels. This exercise did not test a live network session, physical
Escape, assistive technology, paper output or field devices. Use the
[walkthrough](review/current.md) for the live checks.

No dependency, schema, authorization policy or financial calculation changed.
If a regression blocks work, revert the affected views, supporting code and
assets together and rerun the role and stale-record checks. Retain all
history and existing access safeguards.

## Phase 4 — Verify the results and keep them

### Q13 — Run employee trials and browser regression checks

**Depends on Q10–Q12 for the final comparison.** Use the same tasks at Q01c
and after each relevant change. Use realistic fictitious records and equivalent
variants to reduce memorization. Give participants a goal without telling
them which buttons to press. Run the following with employees in their roles.

| Role | Task starting from Home | What the observer verifies |
| --- | --- | --- |
| Setter | Find a returning caller, capture a new inquiry and book the visit. | Correct household, location and time, no duplicate, clear next owner. |
| Sales | Find tomorrow's visit, handle a return, compare options, simulate acceptance and resume a handoff. | Correct option, deposit, preserved answers and named Production owner. |
| Production Manager | Open the right job, locate a crew blocker, verify a repair and submit costs. | Correct package, blocked premature signoff, complete transfer to Finance. |
| Finance | Find a requested invoice, verify recipient, simulate delivery, reconcile and close. | One intended delivery, correct amounts, audit trail and no work lost if billing finishes first. |
| Location manager | Find an overdue item and explain who acts next. | Correct location scope and a usable path to the permitted record. |
| Owner | Compare two locations, explain a variance and trace an approved adjustment. | Correct period, definition, totals and attribution. |

1. **Q13a — Observe and measure.** Recruit at least three representatives
   per frequently used role where staffing allows. Use every available person
   for small roles. Record successful attempts over total attempts, elapsed
   time, errors, backtracking, requests for help and a 1–5 ease rating. Avoid
   personal data in reports. Show sample sizes and repeat the trial after fixes.
2. **Q13b — Check accessibility.** Test 320, 390, 768 and 1280 CSS pixel
   widths plus real field phones and signing tablets, portrait and landscape.
   Verify keyboard-only use, visible and unobscured focus, zoom and reflow,
   labels, errors, status announcements, target sizes, contrast, touch and
   screen-reader operation. Review each applicable
   [WCAG 2.2 AA criterion](https://www.w3.org/TR/WCAG22/) on the scoped pages
   and complete processes. Record failures, fix them and retest.
3. **Q13c — Preserve the results.** Keep Pest for business rules and endpoint
   coverage. Automate browser-only regressions for navigation, focus, forms,
   responsive layouts and critical handoffs with approved tooling. Obtain
   approval before adding dependencies. Use the repeatable manual walkthroughs
   until automation is available. Track unexpected skips and flaky tests.

**Proposed pass criteria.** Every participant completes the critical financial,
identity and handoff tasks unaided, with zero wrong-record, duplicate-send,
privacy or balance errors. For each role, at least 95% of routine attempts
succeed unaided across two rounds and median ease is at least 4/5. For tasks
identified as slow at baseline, reduce median time by at least 20% or meet a
role-specific target agreed before the trial. Keep approval and audit steps.
Report raw counts for small teams. Do not generalize a small pilot into a
site-wide accessibility or usability claim.

### Q14 — Verify operational readiness and re-score all 13 areas

**Depends on the evidence from Q01–Q13.** Close each gap against its original
acceptance criteria. Reopen the affected checkpoint when evidence falls short.

1. **Q14a — Rehearse the release.** On staging, verify the upgrade, rollback
   or forward recovery, role access, queue heartbeat, job monitoring, private
   documents, reports and simulated provider outages. Confirm rollback cannot
   replay completed sends or transactions. Include expected and actual results.
2. **Q14b — Reconcile the operating record.** Verify the roadmap, decisions,
   navigation, permissions, security notes, recovery procedure and environment
   status agree. Preserve historical decisions and label superseded instructions.
   Have a second operator use only the current instructions to set up an
   isolated environment, diagnose a missed sync and explain escalation.
3. **Q14c — Make the acceptance decision.** Present a scorecard with a link
   to each result, confidence limits and every open exception. Jacob decides
   on release separately. After any authorized release, verify the actual
   deployed revision and observe a proposed 30-day period including a financial
   close. Check field latency, failed jobs, reconciliation, incident response
   and staff feedback. Leave production-dependent ratings unverified until
   that evidence exists. A staging pass alone cannot earn those ratings.

**Proposed ongoing schedule**

| When | Check and accountable role |
| --- | --- |
| Every change | Implementation engineer checks affected rules, tests, static analysis, both database jobs, docs and relevant browser paths. |
| Daily | Designated operator checks backup freshness, scheduler, failed syncs and unresolved deliveries. Finance checks discrepancies. |
| Weekly | Implementation engineer reviews dependency alerts, slow queries, test skips and recurring staff friction. |
| Monthly | Finance reconciles the close. Jacob and role leads review the scorecard, usability and outstanding risks. |
| Quarterly and after material changes | Jacob coordinates an isolated restore rehearsal, access review and a repeat of critical device and workflow checks. |

### Q13 trial sheet

**Status on 2026-12-19.** Zero employee attempts have been observed.
No employee success rate, median ease or measured time saving is available.
Q01 server times cannot stand in for time spent by a person. The goals
above are proposed for evaluation. Sample size depends on actual staffing.

1. Use a disposable environment with mail and external writes disabled.
   Staging can send real mail. Use synthetic names, locations, invoices,
   prices and files. Test the correct role without an Owner's extra access.
   Give each worker an anonymous code. Never record customer details.
2. Prepare two comparable versions of the six tasks in the table above.
   For example, give each returning customer two similar jobs with different
   packages. Vary the target and location on the second round. Keep a private
   answer sheet with the intended record, amount and next owner. Include
   a second job that must remain unchanged. Give only the goal to the worker.
3. Start on Home. Start timing at the end of the prompt. Stop when the
   person declares completion or stops trying. Log role, round, task, device,
   elapsed seconds, completion, errors, backtracking, help and ease from 1
   (very hard) to 5 (very easy). Verify the outcome before moving on.
   Stop an unsafe action before it reaches a real service. Treat a wrong
   identity, send, balance, privacy or handoff error as a blocking exception.
4. Keep incomplete and assisted attempts in the denominator. Report raw
   counts per role and round alongside the combined unaided rate. Report
   median ease and elapsed time with sample sizes. Compare time only between
   equivalent successful tasks. Without a real pre-change measurement,
   round one is a reference for future changes. Record every fix and retest
   with an equivalent second task. Leave a missing round unverified.

### Q13 accessibility and regression checks

**Observed in the Phase 4 working tree on 2026-12-19.** The
[rendered-page tests](../tests/Feature/RenderedPagesTest.php) use
[Chrome headless](https://developer.chrome.com/docs/chromium/headless)
and the built assets, with fictitious staff and in-memory test responses.
Run `npm run build`, then
`php vendor/bin/pest tests/Feature/RenderedPagesTest.php`. No application
server, live account, new package or network submission is needed.
The temporary browser profile and pages are removed after each test.

- All three pages fit at 320, 390, 768 and 1280 CSS pixels wide by 844 high.
  Checks include the account button, mobile drawer, error links, address
  mode focus, service selection, Cancel and close-request behavior and the
  saved Sales handoff with its job number and route back to Home.
- The [renderer](../tests/Support/rendered-page.mjs) uses simulated key
  events for Tab boundaries, replays individual Livewire responses and uses
  a timer for the service picker's animation frame. It measures layout and
  interaction outcomes only. It cannot measure paint times, authenticate
  against staging, replicate a physical Escape key or certify screen readers.
- The [shared palette](../resources/css/app.css) raises the calculated
  placeholder contrast on white from 2.52 to 4.80 and the input boundary
  from 1.26 to 4.80. Selected pills have a checkmark. The primary service
  options share a radio group. Address feedback now has a persistent status
  and a failure alert. Verify announcements with assistive technology.

**WCAG 2.2 review register.** Use the linked
[A and AA requirements](https://www.w3.org/TR/WCAG22/) for every complete
role journey, including errors, interruption and return. Groups below are
review coverage and outstanding work. None certifies an entire process.
Record the criterion, device, browser, state, expected and observed outcome,
reproduction steps, fix and retest against the exact build. Document the
reason for each inapplicable criterion.

| Criteria | Evidence and next check |
| --- | --- |
| 1.1.1 and 1.2.1–5 | Check alternatives for photos, charts, signatures and documents. No audio or video player appeared in the scoped templates. Recheck any linked walkthrough with media. |
| 1.3.1–5 | Labels, groups and the selected job are exposed in sampled markup. Verify reading order, purpose, orientation and instructions on phones and tablets. |
| 1.4.1–5 and 1.4.10–13 | Choice marks and color contrast improved. Width tests cover reflow in the sample. Check actual zoom, text spacing, hover and focus content, images of text and audio where present. |
| 2.1.1, 2.1.2, 2.1.4 | Drawer and confirmation boundaries exercised. Use physical keys through every action, shortcut, radio group and exit. Check alternatives to pointer-only operations. |
| 2.2.1–2 and 2.3.1 | Review call holds, refreshing lists, timeouts, preservation of work and moving or flashing feedback. Repeat while reading slowly. |
| 2.4.1–7 and 2.4.11 | Sampled skip link, headings, errors and focus return. Check real Tab order, link purpose, alternate navigation, titles and focus visibility behind the virtual keyboard. |
| 2.5.1–4, 2.5.7–8 | Check labels, cancellation, target spacing, gestures, dragging and motion on field devices. Include signing and its essential drawing constraints. |
| 3.1.1–2 and 3.2.1–4, 3.2.6 | Review page and passage language, consistent help, navigation and changes on focus or input, including lookups. |
| 3.3.1–4, 3.3.7–8 | Blank intake, retained draft and safe dismissal sampled. Verify correction, review of financial commitments, redundant entry, password manager support and accessible sign-in across methods. |
| 4.1.2–3 | Names, radio grouping, alerts and status markup reviewed. Listen to the actual reading of error, loading, saved and unavailable states. |

### Q14 operating evidence

**Staging before the change.** On 2026-12-20 UTC (December 19 Eastern)
Forge showed `658be96` on staging and `ec3070731c` in production. The
staging release was 51 commits and 11 migration files ahead of the deployed
production source. These counts compare Git revisions. No direct inspection
of the production database was made. Phase 4 changes no schema or provider
write contract. Recheck the entire intervening release before production.

| Exercise | Expected | Observed and remaining limits |
| --- | --- | --- |
| Staging schema | All migrations applied | Forge ran `php artisan migrate:status --no-interaction --no-ansi`. 133 ran and zero were pending. |
| Isolated upgrade | Preserve seeded staff and grants and allow a safe repeat | Applied the first 122 migrations through `2026_11_24_042040` to an empty SQLite file and seeded it. All 11 later migrations applied. A second migrate found nothing pending. Three locations, seven staff and eight grants remained at all three checks. This used the current source at the earlier schema boundary without production data. |
| Access and private files | A signed-out request must not retrieve protected data | Home, Call Queue, Calendar, handoff, Receivables, reports, attachment and crew PDF redirected to login. The three record paths used ID zero. Signed-in staff checks with real browser sessions remain open. |
| Scheduler and monitoring | A recent queue tick and an error for missing backup evidence | Forge showed an installed minutely schedule. At the check, `php artisan backoffice:health-check --no-interaction --no-ansi` returned nonzero with only the expected missing backup observation. Staging has no regular backup under decision 216. An unconfigured payment provider skips its heartbeat. No alert delivery or live provider health inferred. |
| Production backup inventory | Successful recent backup, hourly schedule | Read-only Forge check at 02:29 UTC found three successful completions, latest at 02:00:15 UTC. Retention was 720 and failure notification configured. No restore or notification test was performed. |
| Payment interruption | No second blind send or duplicate settlement | [Receipt tests](../tests/Feature/QuickBooks/OperationReceiptTest.php) and [invoice tests](../tests/Feature/QuickBooks/EstimateTaxFromQuickBooksTest.php) simulate interruption, audit failure, inconsistent replay and recovery. Provider sandbox and staged outage rehearsal remain open. |
| Performance at the agreed peak | Warm 95th percentile under 500 ms and a single winner for the last call | The [15-reader exercise](../tests/Feature/Performance/StaffReadTest.php) repeated Q08 on SQLite with 10,000 invoices. Across 465 warm reads the median was 96.9 ms, p95 173.5 ms and peak 70 MiB. The cold median was 5,682.2 ms. One setter won. The 31 ticks took at most 991.0 ms and three simulated syncs at most 90.7 ms. Production responsiveness and sustained MySQL load remain unverified. |

**Containment.** For a Phase 4 UI regression, retain the database and
receipts. Revert the affected templates, JS and styles together in a
reviewed change and rebuild before retesting. For a suspected accounting
failure, suspend affected writes, reconcile by job and company, then apply
a compatible forward fix. Never run a payment sync to check availability.
No staging rollback, production restore or external invoice send was run.
The [operator exercise](recovery-procedure.md#second-operator-exercise)
and [review](review/current.md) give the remaining steps.

**Setup rehearsal.** A separate implementation agent followed the written
exercise from 02:32 to 02:37 UTC on December 20 in a disposable checkout.
Locked installs used offline caches with PHP 8.4.26, Composer 2.10.2 and
Node 24.19.0 because Node 22 was unavailable locally. Build and fresh
install passed. The expected missing heartbeat and backup warning occurred.
All 15 [monitor tests](../tests/Feature/Console/Commands/HealthCheckTest.php)
passed with 44 assertions. The payment check detected a 1,801-second gap.
A partial failure preserved the prior heartbeat until the next fully
successful poll. Both temporary databases and the checkout were removed.
This dry run leaves independent human execution and alert delivery open.

### Phase 4 scorecard

**Provisional engineering assessment, 2026-12-19.** Starting scores are
from `e417f3c`. Current estimates apply to the Phase 4 changes based on
`658be96`, using local PHP 8.4, SQLite, headless Chrome and the separately
identified Forge observations above. Confidence describes the coverage
behind the estimate. Every listed gap remains unverified. Scores are
judgments against the original rubric, not measured percentages.

| Area | Start | Now / 10 | Confidence, evidence and exception |
| --- | ---: | ---: | --- |
| Business logic and product design | 8.5 | 9 | High for the [two-location lifecycle](../tests/Feature/Projects/HouseholdLifecycleTest.php). Reconcile live exceptions and a full close independently. |
| User experience | 7 | 8 | Limited. [Shorter paths](#phase-3-evidence--2026-12-19) and [returning household booking](../tests/Feature/Leads/NewLeadForCustomerTest.php) are exercised. Both employee rounds are missing. |
| Visual design and branding | 8 | 8.5 | Moderate. [Page inventory](#phase-3-evidence--2026-12-19) and [crew output](../tests/Feature/Projects/WorkOrderTest.php) cover samples. Review printed and exceptional states across the remaining pages. |
| Mobile experience and accessibility | 6.5 | 7.5 | Limited. [Keyboard and reflow results](#q13-accessibility-and-regression-checks) cover selected pages. Complete field-device and assistive-technology review. |
| Technical foundation | 8.5 | 9 | Moderate. [Schema and integration checks](#q14-operating-evidence) support two database engines. Rehearse forward recovery with representative MySQL history. |
| Code quality and maintainability | 7 | 8.5 | Moderate. [PHPStan](../phpstan.neon) covers page PHP at level 7. Complex Blade and Alpine flows still depend on focused interaction checks. Review on each affected change and monthly. |
| Permissions and accountability | 8.5 | 9 | High in fixtures. [Access matrix](#phase-2-evidence--2026-12-19), [manager follow-up](../tests/Feature/Attention/AttentionSweepTest.php) and [Owner audit trail](../tests/Feature/Projects/CreditsAndRefundsTest.php) passed. Repeat signed-in staging roles and independent review. |
| Performance and scalability | 6 | 8 | Moderate. [Load results](#q14-operating-evidence) meet the warm target. Cold startup, sustained MySQL, exports and field timings remain open. |
| Integration reliability | 6.5 | 8 | Moderate. [Retry protections](../tests/Feature/QuickBooks/EstimateTaxFromQuickBooksTest.php) work against fakes. Verify outages, reconciliation and delayed delivery in a provider sandbox. |
| Automated testing | 9 | 9.5 | High for [feature coverage](../tests/Feature) and [offline interactions](../tests/Feature/RenderedPagesTest.php). Live navigation, physical inputs and the private fixture gap remain. |
| Security and dependency management | 5.5 | 7.5 | Moderate. [Audit checks](../.github/workflows/dependency-audits.yml) and [security controls](security-notes.md) improved. Confirm deployed dependencies, independent review, two-factor settings, notification delivery and access scope. |
| Production resilience and recovery | 5.5 | 6 | Limited. [Monitor tests](../tests/Feature/Console/Commands/HealthCheckTest.php) and recent backups are evidence of detection and backup creation. Prove alert delivery, recovery point and recovery time in an approved drill. |
| Documentation | 7 | 8 | Moderate. [Operating instructions](recovery-procedure.md#second-operator-exercise) reconcile release, storage and monitoring rules. A human operator still needs to complete the exercise unaided. |

**Acceptance remains open.** The changes support the role ownership,
follow-up and financial accountability goals in [architecture sections
26–27](product-architecture.md). They add test coverage and operating
guidance without adding a product workflow. Employee outcomes, field
performance, independent review and recovery are distinct gates. Jacob
decides each category and any release separately. Keep production results
open through the proposed observation period including a financial close.

## Decisions and stopping points

| When needed | Recommendation for Jacob | Tradeoff |
| --- | --- | --- |
| Phase 1 | Approved through Q05, including strict US amounts and compatible security updates. | Use phase-level review and preserve independent verification. |
| Q04 | Set recovery limits, approve the isolated destination and name the operator. | Faster recovery may require additional infrastructure and rehearsal time. |
| Q05 | Approved permanent receipts and human checks by location Finance, also by the job's salesperson for deposits. | An uncertain send requires a manual check in QuickBooks. |
| Q08 | Approved ten simultaneous staff plus 50% headroom. Test with fifteen. | Synthetic results need comparison with real workloads. |
| Q13 | Confirm employee trial goals, devices and any new tooling. | More representative trials need staff time and may require a tool decision. |
| Q11 and Q12 | Approved Next lead first, cancelled appointments second, then Rehash. | Preserve separate counts and choices, overdue work and exceptions. |
| Q14 | Accept the evidence category by category and make a separate release decision. | Unverified areas stay open even if every automated check passes. |

Existing open decisions, including Calendar integration and mid-job crew
replacement, stay in their own plans. This sequence does not add product
scope or change the standing staging agreement.
