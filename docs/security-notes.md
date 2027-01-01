# Security Notes

This document keeps the findings of security reviews so that nothing is lost between
checkpoints. Each open item says when it has to be dealt with.

## Local owner sign-in

Automatic sign-in defaults off. Only the private development environment
sets `BACKOFFICE_LOCAL_OWNER_EMAIL`. Clear it and refresh configuration
to disable new automatic sign-ins. Sign out to end an existing session.

Only use this on a private, single-user workstation. Anyone able to use
its local site can open the configured owner account. Never expose the
site through a tunnel or shared proxy. The shortcut requires the local
environment, the exact HTTPS Herd origin, a direct loopback connection,
SQLite, and a browser page visit to login or a verified staff page.
It rejects forwarding headers, cross-site navigation, background requests,
accounts with two-factor credentials, mandatory two-factor mode and pending
challenges. Existing sessions keep their identity. Explicit logout suppresses
automatic sign-in for that session. No password confirmation is recorded.

## Painter deposits (2027-01-01)

Keep live sending off pending activation. Use separate restricted Twilio
messaging credentials, an approved sender per location and the correct
QuickBooks company. Verify registration, consent and opt-out handling
with the existing operator before enabling outbound messages. Review
retention with the provider. Never log the hosted invoice link.
Outside production, QuickBooks must use a sandbox company and real SMS
is disabled. No production routing changes are part of this work.

For phone payments, verify recording, transcription, coaching and screen
capture controls before accepting spoken details. Setter attestation
does not disable any recorder. Use a link if privacy is uncertain.
Card entry belongs in Intuit's payment form. Never record card information
in Backoffice. Test processor receipt fields and reconciliation with the
merchant before rollout. Holds expire locally. QuickBooks may still accept
payment on an open invoice. Reconcile or void that invoice in QuickBooks
before rebooking. Never treat an uncertain response as a decline.

## Read-only Twilio check (2026-12-29)

Keep credentials and the six approved number-to-SID pairs in server
configuration. Use a separate restricted subaccount API key with read
access only to active numbers, Messaging Services and their phone numbers.
These permissions cover resource types across the shared account. The
server maps limit requests to the approved individual records. Review
both maps against Monumental OS before configuring each environment.
The check never lists the account, reads conversations or follows
redirects. It returns masked labels and fixed messages. It writes no
provider state and grants no permission to call or text.

## The repository is public (added 2026-10-13, decision 140)

Jacob made the GitHub repository public on 2026-10-13 so that its checks run
without the monthly limit on a private one. It stays public (decision 215).

- **Everything in this document can be read by anyone,** the open items
  included. Treat each as known to an outsider when deciding how soon to close
  it.
- **The address of the staging site is public,** with the code that guards it.
  Staging holds only fictitious data and must keep doing so.
- **Nothing secret was in the history when it was opened:** every commit on
  every branch was searched for passwords, keys, tokens, customer information,
  database dumps and `.env` files, and none was found.
- **A mistake is now published at once.** A credential or a customer's details
  pushed by accident must be treated as taken: the credential replaced, and
  the customer's information handled as disclosed. Removing the commit does
  not undo it.
- **Decided on 2026-10-31 (decision 215):** it stays public, including once
  production holds real customer data, none of which is ever in the repository.

## Review of Checkpoint A (2026-10-04)

The whole `checkpoint-a` branch was reviewed against `main` before merging: once by
the author and separately by two independent reviewers who were given the code and
the rules, not the author's conclusions. Each finding below was reproduced with a
test unless it says otherwise.

### What held up

- Access never leaked between locations. A single-location grant was never treated
  as company-wide, and a tampered or missing session value never became "all
  locations".
- Every center, section and settings page refuses unauthorized requests made by
  typing the address, and every Livewire action re-checks permission on each call.
- No way was found to raise one's own access. Roles, active status and scope
  cannot be set from any form.
- Invitation links are hashed, single-use, expire, are tied to the email address,
  and are rejected on the password reset form and for deactivated accounts.

### Fixed before merge

| # | Finding | Fix |
| --- | --- | --- |
| 1 | An email saved with a capital letter could not sign in, and inviting or creating an Owner with a capitalised duplicate crashed. | Every email is stored and compared in lowercase. See decisions.md, 16. |
| 2 | The "always one Owner" rule counted Owners who could not sign in, such as an unaccepted invitation. | The rule now counts only usable Owners. See decisions.md, 17. |
| 3 | Deactivating someone left their remembered login intact, so reactivating revived it. | Deactivation ends stored sessions and replaces the remember-me token. See decisions.md, 18. |
| 4 | An invitation email the mailer refused crashed the page and left an account behind. | Inviting is all or nothing, for any mail failure. See decisions.md, 19. |
| 5 | Signing in no longer upgraded an outdated password hash. | Restored, after the deactivated-account check. |
| 6 | The demo seeder could create known-password accounts if run by name on a server. | The seeder itself refuses to run outside local development. |
| 7 | The database could not stop two identical all-locations grants. | A database-calculated column and unique index now do. See decisions.md, 20. |
| 10 | Someone invited who used "forgot password" stayed marked "Invited" with a live invitation link. | Resetting a password now accepts the invitation and retires its link. |

### Resolved before Checkpoint B (2026-10-04)

Findings 8 and 9 are **resolved**: fixed, approved by the owner, merged into `main`
and deployed to staging. Both were found in the review above and deferred at the
time. Each fix has tests that were also run against the old code to confirm they
fail without it.

**8. Resolved. "Forgot password" revealed whether an email address has an account,
and was not rate-limited per visitor.**
An unknown address got "We can't find a user with that email address"; a known one
got "We have emailed your password reset link".
Fixed: every well-formed request now gets the same answer, including when a link
was sent moments ago and when the email fails to send. The work happens after the
answer has been sent, so the time taken does not give it away either. Requests are
limited to 6 a minute per visitor. See decisions.md, 24.
Checked on staging after deployment:

- An existing account and a made-up address got the same redirect, the same
  message and the same page (the pages matched in full apart from per-visit
  values).
- A reset link was created for the existing account only, nothing was recorded
  for the made-up addresses, and no email error was logged, so Resend accepted
  the email.
- Response times showed no meaningful difference. Over 12 paired requests the
  server took about 380 to 545 ms for the existing account and about 400 to 450 ms
  for made-up addresses, and the requests that really sent an email were no slower
  than the rest. The slowest request was whichever came first after a pause,
  whatever address it used. Without the fix, a request that sends an email would
  take several hundred milliseconds longer. No further timing defence was added.
- The seventh request inside a minute was refused for both kinds of address.
- The limit is counted against the visitor's own network address, not the proxy
  in front of the site: the server is set up to pass the real address through.

Not checked by the developer: the reset email arriving in the inbox, which only
the account's owner can see.

**9. Resolved. A deactivated person could complete a passkey sign-in, or a
two-factor step that was already in progress.**
They received a signed-in session and were signed out on their very next request.
Fixed: a deactivated account is now refused before it is signed in, at the
two-factor challenge (code or recovery code) and at passkey sign-in. No session is
created, no "signed in" event is recorded, and a recovery code is not used up. The
check at ordinary sign-in and the check on every request both remain.
Verified by automated tests only. It was not exercised by hand on staging, because
that would mean deactivating the only account there. The passkey tests replace the
passkey's own cryptographic check with one that accepts it, and test everything
the application decides after that.

### Owner impersonation (added 2026-10-05)

An Owner can view Backoffice as another staff member. The points that matter for
security:

- The session never stops being the Owner's; it only remembers a choice, which is
  re-checked on every request. Signing out ends everything.
- The request is served as the staff member alone. The Owner's permissions are
  not combined with theirs, on page loads, Livewire updates or already-open pages.
- The staff member's password, email, two-factor codes, passkeys and "remember
  me" sign-ins are never read, changed or reset, and the pages and addresses that
  manage them are refused while impersonating.
- Staff accounts and access cannot be changed while impersonating.
- The session ID changes on entering and leaving, and a recent password
  confirmation is not carried across.
- Every audit event made while impersonating names the real Owner as well as the
  staff identity. Starting and stopping are audit events.
- Tests send real requests for these checks, because Livewire's test helper skips
  middleware and impersonation is applied by middleware.

To decide at the production-readiness checkpoint: whether impersonation should be
restricted or announced in production.

### Matching a lead to a customer the viewer cannot see (added 2026-10-06)

Customers are shared between locations, and a lead may be from a customer only
another location has dealt with. Staff are told so without being shown who.

- A hidden customer is suggested only on an exact normalized phone or email match
  with one of its Contacts. Never on an address or a business name.
- Only the kind of customer, which detail matched and a masked value are shown.
- Nothing is shown if it would reveal that a visible Contact has other customers,
  or how many hidden customers match.
- The hidden customer's ID is never sent to the browser. Confirming re-runs the
  match on the server.
- **What remains possible:** someone who knows a customer's exact phone or email
  can learn that some customer has it, and by linking a lead gain sight of that
  customer's Contacts and Properties. This is the approved behaviour: it is what
  lets two locations share one customer record. It is limited to 20 masked
  matches an hour per person, and every link, and every correction of a lead's
  phone or email, is an audit event. It never exposes another location's leads.

### Lead lifecycle (added 2026-10-06; reconciled 2026-10-07, step B7)

- Every lifecycle action is authorized on the server against the Lead's own
  Location, whatever the screen offered. A Sales Consultant acts only on Leads
  assigned to them.
- **Naming the original of a duplicate never reveals a Lead.** Only Leads the
  person can already see are offered, and any other ID is refused as not found.
  When a Lead points at an original its viewer cannot open, the page says only
  "a lead you cannot open".
- **Nonresponse closure is retired.** Unable to Contact is unavailable for new
  closure or newly selected corrections, regardless of role or elapsed time.
  Historical reasons, notes and audit entries remain; a historical note can be
  corrected and the Lead can be reopened. No action accepts a waiver.
- A change, its lifecycle revision, assignment, status-history row and audit
  events are saved in one transaction: all or none. An atomic revision claim
  rejects stale lifecycle saves even when the status or second has not changed;
  the claim also checks Location and assignee against the authorization context.
- The status history refuses to be edited or deleted in code. Like audit events,
  this is not yet enforced by the database itself.
- Through impersonation, the Lead and its history name the staff identity; the
  audit event names the Owner as well. The Owner's own permissions are not added:
  viewing as a Sales Consultant cannot reopen a Lead.

### Appointments (added 2026-10-10, slice 6 step 6a)

- **Location is still the boundary.** Booking, "booked in error" and every
  appointment shown are decided at the Lead's own Location. A Sales
  Consultant's right to book comes from a policy, for their own Lead and for
  themselves, not from a permission.
- **The server decides who can be booked.** The page offers only people with
  Sales Consultant access at the Lead's Location and accepts only someone it
  offered; the action checks again with that person's row and access read
  under a lock.
- **No customer details leave the Lead.** The salesperson's email and the
  notice in the app carry the appointment's time and a link. A refused
  double booking names the time that is taken, never the other customer.
- **Notices are per person.** The bell reads only the signed-in person's own
  notices, and an Owner viewing Backoffice as someone does not mark that
  person's notices seen.
- **Nothing is half-saved.** The appointment, the assignment, the status, the
  issue, the queue exit, the audit event and the notice are one transaction.
  The email is sent after it and cannot undo it.
- **Kept for good.** Appointments and issues cannot be deleted. An issue can
  only be marked voided.
- **Open:** an appointment whose time has passed has no outcome and its Lead
  stays Appointment Booked until the after-action report exists. The email is
  sent while the person waits, like invitation emails.

### Changing and cancelling appointments (added 2026-10-10, slice 6 step 6b)

- **No new permission.** Reschedule and cancel are policy rules on top of the
  two permissions 6a added; move, send back and taking an issue away stay with
  `appointments.manage`. Every dialog's opener and its save check again, and
  each action checks once more on the Lead as it is at that moment.
- **Taking an issue away is manager-only and recorded.** "It should never have
  been booked" voids the Lead's issue with who and when, is written into the
  audit event (`counts_as_issued`), and is refused for anyone else whatever
  the browser sends. It is checked at the Location the Lead is leaving.
- **The page decides who can be chosen.** Move offers only Sales Consultants
  at the Lead's Location; booking a Lead with Sales again offers a
  non-manager only its own salesperson. The actions check again.
- **History is kept for good.** A cancelled appointment keeps its row; a
  reschedule or a move writes a row to `appointment_changes` that can be
  neither edited nor deleted.
- **Nothing new leaves the Lead.** The new notices and the two new emails say
  what happened and when, with a link, and nothing about the customer. The
  "came back from Sales" notice is shown only where the Lead is already shown.
- **Nothing is half-saved.** Each change, its history, its audit event and its
  notice are one transaction; a cancellation that also disqualifies the Lead
  is one transaction too.
- **Release and take back (step 6c, 2026-10-10).** The two call queues are
  kept apart in the query that finds a Lead, not only on the screen. Take back
  is refused for everyone but the salesperson the timer released the Lead
  from, and for a Lead a manager sent back; the page's opener, its save and the
  action each check. The release is done by the timer with no person recorded.
  The number of days is validated on the server from 1 to 180 whatever the
  browser sends. **If the timer stops, no Lead is released**: the Call Queue
  page already warns managers when the timer has not run lately.
- **Run or no-show (slice 7 step 7a, 2026-10-12).** The answer feeds the Sales
  figures, so who gives it is checked three times (the card's opener, its
  save, the action) and a correction is manager-only with a required note and
  its own audit event. The browser cannot send any answer but run or no-show.
  An appointment has no result field at all: Sold, Pending and Lost will exist
  only on proposals (decision 124).
- **The handoff and the Production Manager (slice 8 step 8b, 2026-10-13).** No
  new permission. The property of a proposal is read on the server from that
  customer's own, unarchived properties, so the browser cannot attach another
  customer's address to a sale. The handoff gate is in the policy and the
  action, not only on the screens: a Project with no handoff cannot be taken
  or assigned by a request sent by hand. Taking locks the Project's row, so
  two Production Managers cannot both get it. The Workspace finds a Project
  only at the Location shown, and the Location shown only among those the
  person may see. The handoff answers hold access details such as gate codes;
  they are shown only on the Project page, to people with `projects.view`
  there, and are kept in the audit record when changed. Notices and the
  reminder email carry no customer, no address and no Project title; a test
  reads every kind of notice for both.
- **Projects (slice 8 step 8a, 2026-10-13).** Two new permissions, approved in
  decision 130. A Project is authorized by its own Location, never by the
  Location in the header and never by whose it is. Nobody creates or cancels
  one directly: it is made inside the save of a sale and cancelled inside the
  save of a manager's correction, so it cannot exist without a sold proposal
  or outlive a corrected one unmarked. The database refuses a second Project
  for a proposal. The Project page shows the contact's phone and email and
  the property's address to everyone with `projects.view` there, which now
  includes Production Managers and Finance: they need them and could not see
  them before. The customer page lists a Project only to someone who may see
  Projects at its Location or the Lead it came from. Nothing is deleted.
- **Sales figures (slice 7 step 7d, 2026-10-13).** The Location, the
  salesperson and the month in the address are requests, not instructions:
  each is checked against what the signed-in person may see, and anything else
  falls back to their own. A Sales Consultant cannot be shown a colleague's
  figures or another Location's, and tests ask for both by hand. The figures
  are totals; no customer is named on the page. Nothing is stored, so there is
  no second copy to fall out of step with the records.
- **Results and the report (slice 7 step 7c, 2026-10-13).** Each result,
  correction and lost mark is checked at the opener, the save and the action.
  A result is given once; changing one is manager-only, needs a note, and keeps
  what it was in the audit record. The report is one transaction that runs the
  same rules as the buttons, so it cannot do anything the buttons cannot, and a
  refusal saves nothing at all. The report page is refused to anyone who may
  not answer that appointment, and an appointment of another Lead is not
  found. Loss reasons and objections are read from the lists on the server;
  one that is no longer offered is refused. Nothing is deleted: "added in
  error" keeps the row.
- **Proposals (slice 7 step 7b, 2026-10-12).** Who may add is checked three
  times (the card's opener, its save, the action). The appointments a proposal
  is tied to are read on the server from this Lead's run appointments only, so
  the browser cannot tie one to another Lead's appointment. A price is read by
  one strict rule and refused if it is not plainly an amount; nothing is
  rounded. A proposal and its ties cannot be deleted. The price is visible to
  everyone who may see the Lead, the Contact Center included, as the plan says
  (11.4).
- **Close out first, and the reminder (decision 126, 2026-10-12).** The block
  is in the five actions, not only on the screens, so a request sent by hand
  is refused the same way. The prompt reads only the signed-in person's own
  appointments. The reminder email and notice carry the appointment's time and
  a link, never the customer; a test reads the whole email for the customer's
  name and phone. The reminder is sent by the timer with no person recorded,
  once for each appointment, and only to a salesperson who is still active.
  **If the timer stops, no reminder is sent**; the prompt and the block do not
  depend on it.
- **A reminder from this step:** SQLite does not enforce a text column's
  length and MySQL does. A new status, reason or event name must fit every
  column that stores a copy of it; only the MySQL job shows when it does not.
- **Open:** a salesperson who cannot make an appointment has no way inside
  Backoffice to ask a manager to move it (decision 111). A Lead that came back
  and is booked again can carry two counted issues until Sales Leadership
  decides which salesperson each counts for.

### Call queue screen (added 2026-10-09, slice 4 step 4c)

- **The held Lead is never named by the browser.** The page keeps the cadence ID
  and hold token as locked Livewire state; every action (Next lead, poll, log,
  skip, disqualify, Put back) authorizes `leads.work_queue` again and re-reads
  the Lead and the person on the server. Logging uses `LeadPolicy::update` plus
  the queue's eligibility rule, disqualify uses `changeStatus` and the existing
  reasons and lifecycle-version check, Put back uses `returnToQueue`.
- **A hold grants nothing** and the page never reads or changes the assignee.
- **The gone-hold notice gives a reason only,** never anything about a Lead the
  person may no longer see. The poll only reads.
- **The summary, the held list, the cadence-finished list and the queue history
  are shown only where the person may assign Leads,** and cover only those
  Locations. Since decision 85 (built 2026-10-09) a Call Center Agent also
  needs their manager-view switch, which only Owner and Leadership can change.
  It is checked on the server every time: by the two policies, by the
  summary's scope and again inside Put back in queue, so switching it off
  takes effect on the agent's next request, including a save from a dialog
  that was already open. The settings page finds the person again from the ID
  it is sent and refuses anyone who is not a Call Center Agent.
- **The device timezone is display only:** formatted in the browser from a
  server-rendered ISO timestamp, never sent to or read by the server.
- A busy database on the page's own saves is answered with "try again"; the
  MySQL lock-order follow-up from 4b was fixed on 2026-10-09 (decision 87): the
  actions that also end a hold or a cadence now run again from the start on a
  deadlock, with their records read again first, so a retry cannot act on what
  a rolled-back try left in memory.
- Every dialog is the shared Flux confirmation pattern; no native dialog.

### Call queue engine (added 2026-10-09, slice 4 step 4b)

- **Who may be given a Lead is decided in one place,** on rows read through
  locks at the moment of the claim: the person is active, holds
  `leads.work_queue` for the Lead's own Location (an all-locations grant for an
  unrouted Lead) and passes the existing "work this Lead" rule. Nothing sent by
  a browser and nothing worked out earlier in the request is trusted. Through
  impersonation only the staff member's access counts.
- **A hold grants nothing.** It is not assignment and gives no access the person
  did not already have. Skipping and Put back in queue re-read the Lead and
  authorize again on current rows.
- **The database, not only the code, refuses the two worst mistakes:** a second
  cadence for one Lead and a second held Lead for one person (unique indexes),
  and a cadence step used twice (unique index on `contact_attempts`).
- **Queue history is append-only in the application, not in the database,** like
  audit events and the status history: `lead_queue_events` and the two cadence
  columns on `contact_attempts` refuse update and delete in code. A row changed
  by hand in the database would not be stopped.
- Put back in queue saves its change, its history entry and its audit event
  (`lead.returned_to_queue`) in one transaction. Taking, skipping, expiring and
  counting are operational history, not audit events, by design.
- The timer's failure log carries only the part that failed, a cadence ID and
  the exception class: no name, number or message text.
- The concurrency tests start separate PHP processes through a script under
  `tests/` that refuses to run outside the testing environment. It is not an
  application command or route.

### Security and recovery controls reviewed 2026-12-19

**Two-factor sign-in.** The default requires it for Owner, Leadership and
Finance. Decision 221 made it optional on production. A password alone can
therefore protect a privileged account. The production check continues to
flag that risk. Verify each environment separately against the
[permission model](permission-model.md#two-factor-sign-in-step-30a-decision-193).

**Database backups.** Decision 216 ended daily staging backups. Treat
staging as unbacked and use fictitious records. Production's hourly backup
schedule and 720-backup retention were observed on December 18. Decision
217 deferred the restore drill. Successful backups alone leave recovery
unproved. See the [recovery procedure](recovery-procedure.md) for monitoring,
escalation and the isolated rehearsal requiring Jacob's approval.

**QuickBooks.** The application retains minimal operation receipts with
identifiers, hashes, timestamps and outcomes. Keep customer data, email
contents, provider responses and credentials out of incident reports.
Preserve receipts and invoice references across upgrades and recovery.
Use the [invoice review rules](permission-model.md#checking-an-uncertain-invoice-email-2026-12-18)
for an interrupted send. A recorded send cannot establish inbox delivery.

**Private file storage (decision 156, step 16a).** The design uses two
versioned private buckets in `us-east-1`, `backoffice-staging` and
`banana-backoffice`. Each application key should reach only its own bucket.
Keep keys in Jacob's password manager and each server's environment.
Verify effective key scope and versioning before relying on recovery.

**Database backups do NOT cover uploaded files.**
A database backup contains the database only. Uploaded files live in the
bucket, and their backup is the bucket's versioning (step 16a):

- Files are stored under random names and never overwritten, so the only
  earlier version a file ever has is the one kept when it is deleted.
- The application's key can store, read and delete files, but cannot list,
  read or delete earlier versions. A stolen key can delete files; it cannot
  destroy their backup.
- A removed file is hidden at once and deleted from the bucket 30 days later
  by the nightly purge. Its earlier version is then the backup for 30 more
  days, until the bucket's own lifecycle rule ("permanently delete
  noncurrent versions", 30 days) deletes it. That rule is set by Jacob in
  Wasabi, on Backoffice's two buckets only.
- Check lifecycle rules and key scope on both buckets. Decision 195 covers
  a second-region copy for production. The purge uses separate delete-only
  credentials for the copy when configured. Verify that configuration,
  deletion and recovery independently. A successful staging file check
  cannot establish production recovery.

**Restoring a file.** The bucket keeps an earlier version of every deleted
file for 30 days. To bring one back:

1. Sign in to the Wasabi console with the account's own sign-in, not the
   application's key (that key cannot see earlier versions, on purpose).
2. Open the bucket, and turn on showing deleted files or versions.
3. Find the file by its stored name. The stored name is in the
   attachment's record (`attachments.path`); it is never the name the file
   was uploaded with.
4. Delete the file's "delete marker". The earlier version becomes the file
   again. (Or download the earlier version and upload it again under the
   same name.)
5. If the file had been removed in Backoffice, it is still hidden there:
   attach it again from the downloaded copy, with a note of why.

**The restore drill.** On a server with the keys in place, run
`php artisan backoffice:files-check`. It stores a test file, reads it back,
makes a short-lived link and deletes it, and prints the test file's stored
name. Restore that file by the steps above, then run
`php artisan backoffice:files-check --restored=<name>`, which checks it came
back whole and deletes it again. **Passed on staging on 2026-10-15:**
Jacob set the staging key, deployed, ran the check against
`backoffice-staging`, restored the test file in the Wasabi console by
deleting its delete marker, and the second run confirmed it whole. Run it
again only under Jacob's approved recovery plan. The command writes to
storage. It is unsuitable for routine health monitoring.

**Database account scope needs verification.** The original staging review
found a shared MySQL account with access to another database. Verify current
grants separately on each server. Production should use an account limited
to its own Backoffice database.

**Session invalidation depends on database sessions.**
Ending a deactivated person's sessions works by deleting their rows from the
`sessions` table, which requires `SESSION_DRIVER=database` (the configured
default). With any other session store, their remember-me login is still
destroyed, and any session that makes a request is ended, but a session that stays
idle could survive until it expires on its own (two hours by default). Keep
database sessions in production, or revisit this.

### Open: low priority

**11. A signed-in person without access can tell which staff ID numbers exist.**
`/settings/users/{id}` answers "forbidden" for an ID that exists and "not found"
for one that does not. Staff IDs are not secret, so this is minor.

**12. A malformed browser header on the location switch shows an error page.**
The switch itself has already been saved by then. It cannot be triggered by normal
use and does nothing harmful.

**13. Removing a role from the code while grants still use it breaks those accounts.**
A stored grant with a role the code no longer knows causes an error on every page
for that person. Before ever deleting a role, move or remove its grants first.

**14. Location names are compared exactly.**
"Northside" and "northside" can both exist. Unlike email addresses this causes no
lockout, only confusion.

**15. An Owner can open the "All Locations" view before any location exists.**
Only by sending the request by hand; the selector is not offered. Harmless, because
there is nothing to see and the Owner has access everywhere anyway.

**16. Competing removals of the last usable Owner — addressed in Q06.**
Revocation and deactivation now lock the staff and Owner rows before
rechecking current grants and sign-in eligibility in the same transaction.
The first write serializes SQLite writers. MySQL locks the matching rows.
The existing queue retry and cleanup rules still apply. Separate processes
race two revocations and a revocation against deactivation in
[OwnerContinuityTest](../tests/Feature/Actions/Staff/OwnerContinuityTest.php).
Exactly one change must succeed and one usable Owner must remain. Stale
submissions, repeated removals and a failure after the audit insert are
covered by [StaffAuditEventsTest](../tests/Feature/Audit/StaffAuditEventsTest.php).

**Rules about a grant's scope live in application code.**
The database now prevents duplicate grants, but "a location grant must name a
location" and "Owner is always company-wide" are still enforced only when a grant
is saved through the application. A row inserted by hand could break them.

**A double-submitted grant relies on the database to refuse it.**
The friendly "already has that access" message for that case is written but has no
automated test, because the timing cannot be reproduced reliably in a test.

## npm dependency audit (2026-10-08)

**Historical.** The [Q03 review](#q03-dependency-review-2026-12-18)
supersedes this audit. The October `tinypool` decision is closed. The
current lock includes `tinypool` 2.2.0, `oxfmt` 0.76.0 and `shell-quote` 1.12.0.

Jacob approved fixing the critical `npm audit` warnings with non-breaking updates
only. See decisions.md, 64. The audit was run before anything changed and again
afterwards, with npm 10.9.9 on Node 22.

### Before and after

| Severity | Before | After |
| --- | --- | --- |
| Critical | 5 | 3 |
| High | 0 | 0 |
| Moderate | 0 | 0 |
| Low | 0 | 0 |
| Info | 0 | 0 |

`npm audit` counts every affected package, so the 5 warnings came from two
underlying problems: one in `shell-quote` (2 packages) and one in `tinypool`
(3 packages).

### Fixed

| Package | From | To | Why it was flagged |
| --- | --- | --- | --- |
| `shell-quote` | 1.9.0 | 1.12.0 | Command injection in `quote()` (GHSA-pqg4-j6r4-53mv). |
| `concurrently` | 10.0.5 | 10.0.6 | Flagged only because it required the affected `shell-quote`. |

Both are patch or minor updates inside the range `package.json` already allowed
(`concurrently` `^10.0.3`), so `package.json` did not change. `concurrently` is
used only by the local `composer dev` command. Nothing else in the lockfile
changed, and the built assets are byte-for-byte the same as before the update.

### Remaining at the time of the October audit

**Three critical warnings remain, all from one cause: `tinypool` 2.1.0.**

| Package | Installed | Why it is flagged | Fix |
| --- | --- | --- | --- |
| `tinypool` | 2.1.0 | Prototype pollution that can lead to code execution (GHSA-5gmw-xhrv-c9v3, GHSA-85c8-ppgw-ccpr). | Fixed in 2.1.2. |
| `oxfmt` | 0.64.0 | Requires exactly `tinypool` 2.1.0. | Fixed from 0.67.0. |
| `vite-plus` | 0.3.0 | Requires exactly `oxfmt` 0.64.0. | Fixed in 0.3.3. |

Each package pins the next one to an exact version, so the only fix is to move
`vite-plus` from 0.3.0 to 0.3.3. `package.json` pins `vite-plus` to exactly
0.3.0, so npm offers this only through `npm audit fix --force`, which decision 64
does not allow. It was not run and the pin was not loosened.

`tinypool` arrives through the code formatter bundled inside the `vite-plus`
build tool. It is installed on development machines, in CI and wherever the
assets are built. It is not part of the application code served to staff, and
Backoffice's own scripts (`vp build`, `vp dev`) do not call the formatter. How
exposed that leaves a build machine was not investigated further.

The October proposal was to raise the `vite-plus` pin to 0.3.3 as its own
approved dependency change, with a full build and test check.

## Staging password length (2026-12-02)

The staging minimum is eight characters for invitations, password resets and
changes. The application identifies the staging deployment by its configured
application URL because both Forge sites run in production mode. Production
and other production-mode deployments use twelve characters. Each form shows
the appropriate password requirements.

## Q03 dependency review (2026-12-18)

**Local evidence.** The baseline at `e417f3c` matched the installed PHP
versions. Composer flagged 118 advisories across 20 packages, including 114
across 17 runtime packages (26 high, 71 medium, 17 low). npm flagged two
packages (one critical, one high) across four advisories. After the updates,
`composer audit --locked` with and without `--no-dev` and
`npm audit --package-lock-only` each reported zero advisories. Composer
validation, platform checks, a clean npm install and the asset build passed.

| Exposure and package | Baseline | Updated |
| --- | --- | --- |
| Web requests and actions — Laravel framework, Livewire | 13.34.0, 4.4.7 | 13.46.0, 4.4.13 |
| Symfony error-handler, http-foundation, http-kernel, routing, serializer | 8.1.8 | 8.1.15 |
| Symfony filesystem, mailer and mime | 8.1.9, 8.1.7, 8.1.7 | 8.1.15 each |
| Passkeys — webauthn-lib, cbor-php, pki-framework | 5.3.9, 3.4.2, 1.6.3 | 5.3.19, 3.4.3, 1.6.4 |
| Guzzle, CommonMark, Carbon, phpdotenv | 8.2.0, 2.10.3, 3.14.2, 5.7.0 | 8.8.1, 2.10.15, 3.16.0, 5.8.1 |
| Development — Laravel MCP, Pint, Symfony YAML | 1.0.1, 1.32.1, 8.1.8 | 1.2.1, 1.32.4, 8.1.15 |
| Build and test — Vite Plus and its core alias, ws via Vitest browser | 1.4.0, 8.22.0 | 1.5.1, 8.23.4 |

**Exposure.** Laravel and Livewire handle staff requests. The production
revision last documented as `ec30707` locked the same 17 affected PHP
versions. Confirm the actual deployed revision, packages and applicable
features separately. A version match alone cannot prove exploitability or
compromise. The [critical Vite finding](https://github.com/advisories/GHSA-p4f5-76q4-ffq7)
concerns a network-exposed development server. Keep development servers
private. The build and test tools run on developer and CI machines.

**Change and recovery.** Same-major updates kept the application stack and
Symfony 8.1 line. New command input types required stricter handling in four
Artisan commands. Their focused tests and level 7 analysis passed. For a
regression, halt rollout and prefer a compatible forward fix. If rollback
is necessary, restore the last verified release with its matching manifests,
locks and assets, isolate any renewed exposure and rerun both audits and
database test jobs. Production changes require Jacob's approval.

**Recurring checks.** The [audit workflow](../.github/workflows/dependency-audits.yml)
checks pull requests, pushes to `main` and `checkpoint-*`, and the default
branch daily at 11:23 UTC. Composer checks all advisories. npm reports all
and fails at high or critical. [Dependabot](../.github/dependabot.yml)
checks Composer, npm and GitHub Actions weekly. The implementation engineer
reviews results weekly and flags urgent exposure to Jacob immediately.
Record any exception with evidence, an owner and an expiry. A
[scheduled run on December 19](https://github.com/jakerans/bananabackoffice/actions/runs/50507828420)
completed successfully on `07e99e5`. Both lockfile scans reported zero
findings. Verify required check settings, delivery of a test finding to
the designated reviewer and the deployed audit before closing Q03.

## Estimating branch dependency review (2026-12-23)

The [branch audit](https://github.com/jakerans/bananabackoffice/actions/runs/51213789684)
reported four Composer advisories and one npm advisory. The lockfiles now
select Fortify 1.45.0, its required PHP Passkeys dependency 0.3.1,
CommonMark 2.11.1, JMESPath 2.9.4 and es-toolkit 1.54.0. Existing manifest
constraints and audit thresholds are unchanged. No advisory was ignored.

Local Composer audits with and without development packages and the npm
lockfile audit reported zero findings. Composer validation, PHP runtime
requirements, a clean npm install and the frontend build passed. Verify
both database jobs and both audits on the pushed revision before merging.
Production deployment requires separate approval.

The [Banana release audit](https://github.com/jakerans/bananabackoffice/actions/runs/51430635913)
subsequently flagged [GHSA-p4fv-3wh4-fgcj](https://github.com/Spomky-Labs/pki-framework/security/advisories/GHSA-p4fv-3wh4-fgcj).
Under the [estimating release approval](decisions.md#estimating-dependency-fixes-and-staging-release-2026-12-23),
the lockfile moves only spomky-labs/pki-framework from 1.6.4 to 1.6.5.
The WebAuthn constraints and audit policy stay in place. Both local
Composer lockfile scans and the npm audit passed after the patch.

## Livewire pagination (2026-12-29)

The [history branch audit](https://github.com/jakerans/bananabackoffice/actions/runs/52444767629)
flagged a critical [runtime advisory](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p).
The working tree used 4.4.13 and production reported 4.4.7 before release.
Both fall within the affected versions. The production workspace, Audit Log
and history queue use pagination. This finding establishes affected versions
without determining whether any incident occurred.

The [approved patch](decisions.md#historical-import-release-2026-12-29)
changes only Livewire to 4.4.14 within the existing constraints.
Composer validation, platform checks, both locked Composer audits and
the npm audit passed locally. Retain the previous lock in Git for comparison.
If a regression requires withdrawing the release, restrict access while
preparing a corrected build with the patch. Avoid reverting a public
deployment to a vulnerable version.

## Monthly close dependency review (2026-12-28)

The [branch audit](https://github.com/jakerans/bananabackoffice/actions/runs/52431299298)
flagged ten advisories, including four high-severity findings. All five
affected packages were already in the runtime lockfile. Laravel uses the
email validator and Carbon, and work orders and estimates use Dompdf's
HTML parser. The audit identifies affected versions. It does not prove
production exposure to each advisory.

Under the [monthly close approval](decisions.md#monthly-close-dependency-approval-2026-12-28)
the lockfile updates only egulias/email-validator 4.0.4 → 4.0.7,
league/commonmark 2.11.1 → 2.12.0, masterminds/html5 2.13.0 → 2.15.1,
nesbot/carbon 3.16.0 → 3.17.0 and nette/utils 4.1.5 → 4.1.7.
The existing dependency constraints and audit thresholds remain unchanged.
Composer validation and platform checks passed. Local locked Composer
audits with and without development packages and npm audit returned zero
findings. If a regression is found, hold release and reproduce it with
the prior lockfile at 0b70769 in isolation. Keep production separate.
