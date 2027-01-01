# Architectural Decisions

Each entry records a decision, why it was made, and what it rules out. Entries are
added, not rewritten. A reversed decision gets a new entry that refers to the old one.

Status of entries 1–10: **Approved** (2026-10-04).

## 1. Keep the installed stack

Laravel 13, Livewire 4 single-file components, Flux free, Fortify, Tailwind 4, Pest.
No new packages are needed for Checkpoint A.

Why: everything Checkpoint A needs is already installed and tested.

## 2. No `companies` table and no `company_id` columns

Banana Painting is one company. A company table with one row, and a company ID on
every record, is the structure of software sold to many companies. It adds a
filter that must never be forgotten and buys nothing here.

Company-level details (name, branding) live in configuration until the Settings >
Company page is built.

Rules out: treating locations as tenants or as separate copies of the system.

## 3. Roles and permissions in code, grants in the database

Permissions and roles are PHP enums. Which person holds which role, and where, is
stored in the `access_grants` table.

Why: the list of roles changes rarely and should be reviewed and tested when it
does. Who holds a role changes often and belongs to an administrator.

Considered: the `spatie/laravel-permission` package. Not chosen because it would
add a dependency, and its location scoping does not express "explicitly
company-wide" as cleanly as a stated scope column.

## 4. What and where are stored together on each grant

A grant is person + role + scope + location. They are not two separate lists (a
person's roles, and a person's locations).

Why: with two separate lists, a salesperson at one location who also works the
call center across all locations would silently receive sales access everywhere.
Storing them together makes that impossible.

## 5. "All locations" is always an explicit value

A grant's scope is either `location` or `all_locations`. A missing location never
means everywhere, and a location-scoped grant without a location cannot be saved.
The same applies to the current-location selector: nothing remembered
means "pick an authorized location", never "all".

## 6. The current location is a view, not a permission

It is kept in the session and re-validated on every request. Access to a record is
always decided by the record's own location against the person's grants.

Why: a session value can be stale or tampered with, and a person may have two
browser tabs open on different locations.

Considered: putting the location in every URL. Not chosen for now because
Livewire's follow-up requests do not carry the page URL, so the check must exist
independently of the URL either way.

## 7. The `users` table is staff only

Homeowners get their own account table and their own sign-in when the portal is
built. No "user type" column is added to `users`.

Why: one mistake in a shared table could expose staff screens to a homeowner.
Separate tables and sign-ins fail closed.

## 8. Staff accounts: no registration, command-line first owner, deactivate not delete

- Public registration stays off (already the case in the installed starter kit).
- The first Owner is created with `php artisan backoffice:create-owner`, which
  prompts for the details. No default password exists in the code or the seeders.
- Other staff are invited from Settings > Users and Access.
- The starter kit's "delete my account" feature is removed. Accounts are
  deactivated so past activity stays attributable.

## 9. Reference material stays out of version control and out of the web root

`docs/reference/` is listed in `.gitignore`. It sits outside `public/`, so it is
not web-accessible, and because Forge deploys from git it will not be deployed.

Why: the screenshots contain another company's staff names, photos, figures and
some unredacted customer names.

## 10. One navigation registry with stable IDs

All navigation is defined in one place with stable IDs, permission requirements
and a built / coming-soon state. Unbuilt features get no routes, tables, buttons
or invented numbers.

Why: the shell can show the whole intended system honestly, and a feature moves
from "coming soon" to "live" by changing one entry.

## 11. Invitations use Laravel's password-reset machinery with their own table

Made while building Checkpoint A (2026-10-04).

Staff invitations use a second "password broker" named `invitations`, backed by its
own `staff_invitation_tokens` table, with a 72-hour lifetime.

Why: Laravel's broker already provides hashed, single-use, expiring tokens, so no
new security code had to be written. A separate table means an invitation link can
never be used on the ordinary password reset form, and a "forgot password" request
never cancels a pending invitation.

Considered: signed links. Not chosen because a signed link stays valid until it
expires, where a broker token is destroyed the moment it is used.

## 12. Deactivated staff are stopped in two places

Made while building Checkpoint A (2026-10-04).

Sign-in refuses a deactivated account, and a check on every web request signs out
anyone who is deactivated while signed in. The second check also covers passkey
sign-in and "remember me", which do not pass through the password check.

The "this account is deactivated" message appears only after the correct password
is given, so it cannot be used to discover which accounts exist.

## 13. Application code beyond Laravel's standard folders lives in `app/Support`

Made while building Checkpoint A (2026-10-04).

`app/Support/Access` holds the current-location resolver and `app/Support/Navigation`
holds the navigation registry. Staff operations are action classes in
`app/Actions/Staff`, next to the starter kit's `app/Actions/Fortify`.

Why: these are neither models, controllers nor Livewire pages, and Laravel has no
standard home for them. One clearly named folder is easier to find than several.

## 14. Personal account pages stay at `/settings/profile` and `/settings/security`

Made while building Checkpoint A (2026-10-04).

The starter kit's profile, password, two-factor and passkey pages were left where
they were and relabelled "My account". The company Settings center shares the
`/settings` address prefix.

Why: moving them would have touched working sign-in security code for a cosmetic
gain. Route names hide the addresses, so they can be moved later in one place.

## 15. A center has no page of its own

Made after the owner's visual review (2026-10-04). Replaces the center landing
pages built in step A4.

Choosing a center opens its primary section directly. The second row lists only
that center's sections. There is no "Overview" page or item, and "Coming soon" is
a state of an individual section, never a navigation item.

Why: a landing page put an extra level between choosing a center and working in
it. Three levels are enough: header, sections of the center, the section's page.

Consequence: a center's primary section must have a page even before it is built,
or the center would have nowhere to open. That page says the section is not built
and shows nothing else. Every other unbuilt section still has no route at all.

Each center's address (for example `/sales`) is kept as a shortcut that checks
authorization and then forwards to the primary section, so links and bookmarks to
a center keep working as sections are built.

## 16. Email addresses are stored and compared in lowercase

Made after the security review of Checkpoint A (2026-10-04).

Every email address is trimmed and lowercased when it is saved, whatever saves it,
and is lowercased before any uniqueness check. Sign-in, password reset and
invitation acceptance already lowercase what is typed.

Why: sign-in lowercases the address it is given. On a database that compares text
exactly, an address saved with a capital letter could then never be matched, which
locked the account out, and two addresses differing only by capitals could coexist.

Where: the `User` model normalizes on save, so no caller can forget. The profile
page, the invitation form and the create-owner command normalize before validating
so that "already taken" is reported correctly.

## 17. "Always one Owner" means an Owner who can actually sign in

Made after the security review of Checkpoint A (2026-10-04).

The safeguard counts only usable Owners. A usable Owner holds the Owner role and:

- is active,
- has a confirmed email address, because the management pages require one, and
- has a password they chose themselves, so an unaccepted invitation does not count.

The last usable Owner cannot lose the Owner role or be deactivated. The
create-owner command uses the same test, so it works without `--force` when the
only Owner on record cannot sign in.

Why: counting any active Owner row let the only person able to sign in hand the
system to an invitation that might never be accepted.

Consequence: an Owner who changes their email address is not counted until they
confirm the new one. During that time the other Owners cannot remove themselves.

## 18. Deactivating someone ends every sign-in they have

Made after the security review of Checkpoint A (2026-10-04).

Deactivation deletes the person's stored sessions and replaces their remember-me
token. Reactivation restores their access grants but never an old sign-in: they
must sign in again.

Why: without this, a remembered login on a lost laptop came back to life when the
account was reactivated.

How: both are Laravel's own mechanisms. Replacing the remember-me token is what
Laravel does on sign-out. Deleting session rows is how Laravel's own starter kits
sign out other devices, and it requires sessions to be stored in the database,
which is this project's configured default. See security-notes.md for the limit
this places on other session stores.

Considered: resetting the password on deactivation. Not chosen, because
reactivating should give someone back the account they had.

## 19. Inviting someone is all or nothing

Made after the security review of Checkpoint A (2026-10-04). Changes decision 11's
behaviour on failure.

If the invitation email cannot be sent for any reason, no account is created.
Resending works the same way: if it fails, nothing changes and an earlier link
keeps working.

Why: the first version kept the account when the mail server was unreachable, but
crashed, leaving an account behind, when the mailer refused the address. An
address the mailer refuses can never be invited, so keeping that account was
pointless and there is no screen to correct its email.

Also: if someone invited sets their password through "forgot password" instead of
the invitation, that counts as accepting it. The reset link went to the same
inbox, so it proves the same thing. The invitation is marked accepted, the email
address confirmed, and the unused invitation link retired. Merely requesting a
reset still leaves the invitation alone, as decision 11 says; completing one is
what accepts it.

## 20. The database itself prevents duplicate access grants

Made after the security review of Checkpoint A (2026-10-04).

`access_grants.location_key` is calculated by the database: the location's ID, or
0 for an all-locations grant. A unique index on person, role and `location_key`
replaces the original index.

Why: the original index included `location_id`, which is empty for an
all-locations grant, and databases never treat two empty values as equal. Two
identical all-locations grants could therefore be stored.

A person can still hold a role once per location and once company-wide; those
remain separate grants. The permission model is unchanged.

Considered: an index that applies only to all-locations rows. Not chosen because
not every database engine supports it, and the production engine is not yet chosen.

## 21. Every foreign key gets an index of its own; schema changes are checked on MySQL

Made after the first staging deployment failed on MySQL 8.4 (2026-10-04).

What happened: MySQL requires each foreign key to be backed by an index that
starts with the key's column. `access_grants` was created with a unique index
beginning with `user_id`, so MySQL used that index for the `user_id` foreign key
and kept no separate one. Replacing the unique index (decision 20) then failed
with MySQL error 1553, "needed in a foreign key constraint". SQLite, which local
development and the tests use, has no such rule, so nothing caught it.

Decision:

- A foreign key column is given an explicit index of its own, so that no
  uniqueness rule is ever the only index holding a foreign key in place.
  `access_grants.user_id` now has one.
- A migration that swaps one rule for another adds the new rule before removing
  the old, and checks before each step whether it is still needed. MySQL cannot
  undo a half-finished schema change, so a migration must be safe to run again.
- Production runs MySQL 8.4. A schema change is not finished until it has been
  run on MySQL, not only on SQLite.

How it was verified: on a temporary MySQL 8.4.6 server the original failure was
reproduced exactly, then the corrected migrations were run from the state staging
was in, on an empty database, rolled back and re-applied, and resumed from two
half-finished states. The whole test suite was also run on MySQL and passed.

Still open: the automated checks on GitHub run on SQLite only. Adding a MySQL 8.4
run there would catch this class of problem before a deployment does. See roadmap.md.

Update (2026-10-04): done. The checks on GitHub now include a job that applies
every migration to an empty MySQL 8.4 database and then runs every test against
it, alongside the existing SQLite job. See roadmap.md, "Automated checks on GitHub".

## 22. Resend sends application email, from a domain used only for sending

Decided by the owner (2026-10-04).

Backoffice sends its transactional email through Resend, using Laravel's built-in
Resend mail transport and Resend's official PHP library. Transactional email means
messages a person triggers and expects: staff invitations, email verification,
password resets and account or security notices.

- **Sending domain:** `mail.bananapainting.com`, verified in Resend. It is a
  subdomain kept for application email, so its reputation is separate from the
  company's main domain and from any marketing email added later.
- **Sender:** "Banana Backoffice" at `backoffice@mail.bananapainting.com`. No
  email is sent under a generic or framework name.
- **Replies:** the sending domain receives no mail. A monitored inbox can be set
  as the reply-to address (`MAIL_REPLY_TO_ADDRESS`); until then no reply-to is added.
  Staging currently uses `admin@bananapainting.com`, an interim choice by the
  owner (2026-10-04).
- **Keys:** one Resend API key per environment, each limited to sending and to
  this domain. A key is entered only into that server's environment settings. It
  is never committed, never put in documentation, and not needed on a developer's
  machine.
- **Local development** does not use Resend. It writes emails to a log or a local
  mail catcher, so nothing real is sent while developing.
- **Not set up:** broadcasts, newsletters, marketing contacts, automations,
  webhooks and inbound email. Customer and marketing email will be designed
  separately, on its own sending domain.

Why Resend's API transport and not SMTP: it needs one key and no mail server
settings, and Laravel supports it natively.

## 23. Database backups use Forge's built-in backups, to a bucket of their own

Decided by the owner (2026-10-04). Configured on staging, with a first successful
backup, on 2026-10-05 UTC. Current state is in roadmap.md, "Backups".

- **Method:** Forge's native database backups, which Forge schedules, prunes and
  can restore from its dashboard. A Forge restore writes directly over the database
  the backup came from; it cannot restore into a separate one. So Forge Restore has
  deliberately not been run against active staging, and a full restore drill is
  required before production holds meaningful real data (roadmap.md, "Restoring").
- **Staging:** the `banana_backoffice` database, daily at 08:00 UTC, keeping the 7
  most recent, with failure notifications on.
- **Destination:** DigitalOcean Spaces, in a bucket used only for Backoffice
  staging backups (`banana-backoffice-staging`), reached with an access key that
  can use only that bucket. The organization's existing Spaces destination belongs
  to another system and is not reused.
- **Production** will have a separate configuration, bucket and access key, with
  more frequent backups and longer retention.

Why a bucket and key of its own: backups hold everything the database holds. A key
shared with another system would let a problem in either one reach the other's
backups.

What this does not cover: uploaded files. A database backup contains the database
only. Storage and backup of uploaded customer and project files is a separate
decision that must be made before any are stored. See roadmap.md, "Backups".

## 24. "Forgot password" answers the same way for every email address

Decided 2026-10-04, closing security finding 8.

- **One answer.** Any well-formed request gets "If that email address belongs to
  an account, we have emailed a password reset link." Nothing differs for an unknown
  address, for an address that was sent a link moments ago, or when the email fails.
- **The work happens after the answer.** Looking up the account, creating the link
  and sending the email all run once the response has been sent. Otherwise the
  extra time those steps take would give the answer away.
- **A failed email is reported, not shown.** It goes to the application log. The
  person sees the same answer and can ask again.
- **Limited per visitor,** 6 requests a minute, counted by network address and never
  by email address. The existing wait between links for one account (60 seconds)
  still applies, silently.
- **Our own route replaces Fortify's.** Fortify's version cannot be made to answer
  uniformly, so `routes/web.php` declares the same address and takes its place. The
  form page is still Fortify's.

The cost: someone who mistypes their address is no longer told so. That is the
unavoidable price of not revealing which addresses have accounts.

## Checkpoint B decisions (25 to 37)

Decided by the owner on 2026-10-05, before any of Checkpoint B was built. The full
model is in [checkpoint-b.md](checkpoint-b.md); these entries record what was
chosen, why, and what it rules out.

## 25. The customer record is an Account with many Contacts

"Account" in the code and data; "Customers" wherever staff see it. An Account is
Residential or Commercial. A Contact is a person and may be connected to several
Accounts, each connection carrying a role. An Account has no Location.

Why: real customers are a homeowner and a spouse, an owner and a property manager,
a business and its manager. A record limited to one name, email and phone would
have to be rebuilt.

Rules out: a single name, email and phone on the customer; homeowner-only
assumptions; copying a person once per Account they deal with.

## 26. A Lead is one inquiry and is never a Project

A Lead is its own record with its own lifecycle. It preserves the inquiry as
received, may be linked later to an Account, Contact, Property and Location, and
may remain unrouted for a time. A Project always has a Location; "not yet
assigned" lives on the Lead.

Why: someone may inquire and never book, inquire again later, have several
properties, or never become work. A placeholder project at first contact would
misrepresent all of those and pollute sales figures.

Rules out: treating a Lead as an unassigned Project; a Project without a Location.
This supersedes the first proposal for Checkpoint B and refines the brief's "a
project belongs to a location once assigned".

## 27. A Lead becomes a Project when a real scope of work is identified

A Qualified Lead may produce one or more Projects. A Project may also be created
directly, with no Lead, for legitimate repeat-customer work.

Rules out: a single universal conversion point such as "estimate scheduled";
requiring every Project to have a Lead.

## 28. Disqualifying a Lead and losing a sale are different things

A Lead is New, Working, Qualified or Disqualified. A Project's sales outcome is
Open, Won or Lost. Each has its own list of reasons. "Not ready yet" is not a
disqualification.

Why: disqualified Leads must never drag down the Sales close rate, and reasons for
not pursuing an inquiry answer a different question from reasons for losing a
qualified opportunity.

Rules out: one "closed" status; one combined reason list; one status field
covering sales, production and finance.

## 29. Attribution is three separate facts, recorded on each Lead

Marketing Source (how they first heard of us), Lead Source (where this inquiry
entered), Lead Channel (how they communicated). Each belongs to the Lead, not the
Account, and each is reportable on its own. Unknown is recorded as unknown.

Why: the three answer different spending questions, and the same customer can
arrive differently each time.

Rules out: one "source" field; storing attribution on the customer; guessing.

## 30. The lists staff choose from are managed data, not fixed in code

Marketing Sources, Lead Sources, Lead Channels, Disqualification Reasons and Sales
Loss Reasons can be added to, renamed, reordered, and activated or deactivated by
Owner and Leadership. A used value is never deleted, and old records keep it.

Why: these lists change with the business, and changing them should not need a
developer. Statuses and roles are different: they carry behavior, so they stay in
code.

Rules out: a general "configure your CRM" framework.

## 31. Location is the authorization boundary; assignment is not

Leads and Projects are governed by their Location. Accounts, Contacts and
Properties have none: a person sees them through a Lead or Project they are
authorized for, and that never reveals another location's work. A Property's
address decides nothing. Being assigned to a record grants nothing.

Why: assignment changes constantly and is about who is responsible. If it were the
security boundary, covering for a colleague would mean changing access.

Rules out: per-person record ownership as security; access by geography.

## 32. Records with history are archived, and duplicates are never merged silently

Accounts, Contacts, Properties and Projects are archived and restored, not
deleted. Leads have their lifecycle instead. Possible duplicates are suggested
from normalized phone and email, and a person decides.

Why: deleting a customer destroys the history of the work, and an automatic merge
that is wrong is very hard to undo.

## 33. One attachment model, in private storage of its own

A general attachment record, though Checkpoint B shows only project photos. Files
live in a private DigitalOcean Space used for nothing else, separate from the
backup Space, one per environment, each with a key limited to it. Access is by
permission check followed by a short-lived link. A removed file is hidden at once,
kept 30 days, then eligible for purge. Laravel's standard S3-compatible storage
driver is approved for this.

Rules out: a photos-only table; public file addresses; sharing the backup bucket.

## 34. Notes, audit events and the timeline are three things with one event store

A note is what a person wrote. An audit event is the system's append-only record
of an important change. The timeline is what staff read: notes plus selected audit
events. Audit events also cover Checkpoint A's staff and access changes.

Why: "customer prefers Tuesday" and "the location was changed from A to B" are
different kinds of fact, but keeping two parallel histories invites them to
disagree.

Rules out: a compliance product; logging who viewed or searched what.

## 35. Leads and Projects are each one shared page, shown in more than one center

Decided by the owner at the final review (2026-10-05). Leads is one page shown in
Marketing and in Sales. Projects is one page shown in Sales and in Production.
Each is opened by its own permission, not by access to a center. Future
center-specific screens are different views of the same records.

Why: Sales Consultants work Leads but cannot open the Marketing Center, and a
Project passes from Sales to Production without becoming a different thing.

Rules out: Marketing Leads and Sales Leads, or Sales Projects and Production
Projects, as separate data or separate behavior.

## 36. Sold Amount is typed in when a Project is Won, until proposals exist

Marking a Project Won records its Sold Amount, so revenue is in the system from
the first day. Owner and Leadership may correct it, and every correction is
audited. When estimates and proposals are built, the accepted proposal becomes the
authoritative source and the amount is no longer entered by hand.

Why: the business launches before estimating is built. Without this, nothing would
record what the first jobs sold for.

## 37. Launch on B1 to B9, and prepare production before they are finished

The operational target for launch is steps B1 to B9. Attachments, the timeline and
the wrap-up may follow. Work stops around B7 or B8 for a production-readiness
checkpoint. Production is a separate environment, never staging reused, and real
customer data is never entered into staging. Leadership manages the Lead & Sales
Lists page through a permission that opens no other Settings page.

Why: leaving production to the end would put the first real customer data into an
environment nobody had time to check. Authorization, data integrity, tests and
auditability are not traded for the date.

## 38. How audit events are recorded (step B1)

Built in step B1 (2026-10-05).

- **Saved together with the change.** The change and its audit event are written in
  one database transaction. If either cannot be saved, neither is. Tests make the
  audit event fail on purpose and check the change is not kept.
- **Explicit, not automatic.** Each action that makes an important change asks for
  its event to be recorded. Nothing is recorded behind the scenes whenever a row
  changes, so the list of what is audited is the list in checkpoint-b.md, and a
  change that did nothing (renaming to the same name, deactivating someone already
  inactive) records nothing.
- **Who acted.** The signed-in person, unless another is named. Accepting an
  invitation is recorded as done by the person accepting. A change from the command
  line, such as creating the first Owner, has no actor.
- **Readable later.** The actor's name is copied onto the event, and so is a
  location's name inside the values, because both can change afterwards.
- **Before and after are stored separately,** each holding only the fields that
  matter for that change. MySQL does not keep the order the fields were stored in,
  so nothing may depend on that order. (The first run of the checks on MySQL 8.4
  caught four tests that did; SQLite had hidden it.)
- **Append-only in the application.** An event refuses to be changed or deleted
  through the application. Someone with direct access to the database could still
  alter it; preventing that is part of giving production a least-privilege
  database account.
- **Records are named, not addressed by class.** An event points at "user 5" or
  "location 2", using a short fixed name for each kind of record. Every kind of
  record that can be pointed at must be given a name first; an unnamed one is
  refused. This also applies to Livewire pages that hold a record.
- **Resending an invitation is recorded** (added at the owner's review): it cancels
  the earlier link and issues a new one, so it is an account-access action. The
  event holds who resent it, for whom and when, and never the link or its token.
- **Recorded before an email goes out.** Where a change sends an email, the audit
  event is written first, because an email cannot be taken back if something later
  fails.
- **Not recorded, deliberately:** profile and password changes, sign-ins, and
  anything viewed or searched. These stay outside this business audit history.

Also in B1: the GitHub checks now run on `checkpoint-` branches as well as `main`,
so each step's database changes are run on MySQL 8.4 before review, not only when
merged.

## 39. How the managed lists are built (step B2)

Built in step B2 (2026-10-05).

- **Five small tables, one per list,** not one shared table with a "which list"
  column. Each record that later uses a list can then point at exactly the right
  kind of option, and the database itself refuses a lead whose "marketing source"
  is really a sales loss reason. The five share their behavior in code.
- **The five lists are fixed in code.** There is no way to create a sixth list or
  to add fields from the page. That is what keeps this from becoming a general
  "configure your CRM" tool.
- **The starting values are created with the tables,** in the same database change,
  not by a separate seeding step. Every environment, including a brand new
  production database and the test runs, has them without anyone remembering to
  load them.
- **No delete, even for an unused option.** One rule with no exceptions is easier
  to trust than "deleted if unused". Deactivating does everything deleting would.
- **At least one active option per list,** enforced when deactivating.
- **Order is a simple position,** renumbered 1, 2, 3 each time something moves.
- **"A note is required" and "ask which competitor" are stored on the option,** not
  tied to its name, so renaming "Other" does not switch the behavior off. They are
  not yet changeable from the page.
- **Leadership's access is a permission of its own.** The Settings center opens
  for anyone holding it, but the unbuilt Settings pages do not borrow it, so
  Leadership sees exactly one page there.
- **One list's page cannot touch another's options.** An option is always looked up
  inside the list being shown, never by its number alone.

## 40. How lead capture is built (step B3)

Built in step B3 (2026-10-05). The behavior was approved by the owner beforehand;
these are the choices made while building it.

- **A Lead is authorized by its own location, never the selected one.** Opening,
  correcting and working a Lead check the Lead's location against the person's
  grants. The list starts from "what this person may see" and only then narrows to
  the location they are working in. An unrouted Lead has no location, so only its
  own company-wide permission reaches it.
- **Capturing for a location and leaving a Lead unrouted are checked on the
  server every time.** The location on the form comes from the browser and is not
  trusted.
- **Times are stored in UTC and shown in one company timezone.** It is a setting
  (`APP_DISPLAY_TIMEZONE`), defaulting to US Eastern. It is one value for the whole
  company until locations in different timezones need their own. The owner
  confirmed `America/New_York` on 2026-10-05.
- **Phone numbers are stored twice:** as typed, and in international notation for
  matching. Recognition is tuned for U.S. numbers but the stored form is not
  U.S.-only, so it can be improved later without changing the data.
- **The "unknown" source is identified by a marker, not its name,** so renaming it
  cannot break the default. The marker also stops it being deactivated.
- **Pressing Save twice records one Lead.** Each filling-in of the form carries an
  identifier that can be used once.
- **A shared page is drawn inside a center the person may open,** the one they
  were last in when there is a choice. That is remembered in the session and only
  chooses which menu surrounds the page. It grants nothing.
- **The third menu row now exists,** for sections with pages of their own. Call
  Center is the first.
- **`marketing.call_center.leads` was retired** in favor of `shared.leads`, the one
  entry used in both menus. It had never been built, so nothing referred to it.
- **Not built in B3:** correcting the received time after saving, and showing a
  Lead's earlier inquiries on its own page.

Known limit: a Lead at a location that is later deactivated cannot be seen by
anyone, because a deactivated location is covered by no grant (permission model,
rule 3). Step B4 adds re-routing, which is the way to move such Leads; whether
deactivating a location with open Leads should be refused is for that step.

## 41. Services and Project Size on a Lead (B3, after the owner's browser review)

Decided by the owner on 2026-10-05 and built the same day.

- **Services are a managed list;** a Lead may have several, one primary. They are
  stored as rows linking a Lead to a Service, so reporting and later routing can
  ask "all Leads for Cabinet Painting" or "primary Service only" directly. The
  database refuses a second primary on one Lead.
- **Project Size is Small, Medium or Large, and required at intake.** It is the
  intake person's informed classification, not an estimate, and is stored apart
  from any estimate or sold amount so the two can be compared later.
- **The value each size covers is data and can change. The three sizes cannot.**
  They are fixed because behavior and reporting will depend on them, and because
  the staff-facing choice should stay simple.
- **A Lead copies the range its size covered when it was classified.** Changing
  the ranges later therefore never rewrites history, and nothing has to be
  redesigned when the average job changes.
- **The ranges are edited as two numbers** (where Medium starts, where Large
  starts), not three independent ranges, so they can never overlap or leave a gap.
- **Staff must choose a size; the data allows none.** That is for Leads recorded
  before sizes existed and for inquiries that will one day arrive automatically.
- **No salesperson routing is built.** Location, primary and additional Services
  and Project Size are captured from the first Lead so a later recommendation has
  the history it needs.
- **At least one Service is required** (decided by the owner on 2026-10-05, after
  it was first built as optional). With several, the person must name the primary;
  it is never taken from list order, because the Primary Service is meant to be
  the dominant opportunity and a silent default would not be.

## 42. Address lookup provider: Mapbox

Status: **Approved by the owner (2026-10-05) and built.** What follows is the
evaluation that led to the choice; decision 43 records how it was built.

The owner wants real address autocomplete that keeps a structured address, with
latitude and longitude, for Property records, duplicate detection, mapping,
service-area routing, distance and geographic reporting.

**The finding that decides it:** Google Places, the leading candidate, publishes
terms that do not allow keeping what it returns. Its policy says Places content
must not be pre-fetched, cached or stored, with one exception: the place ID may be
stored indefinitely. Latitude and longitude may be cached for up to 30 days. Read
plainly, that rules out keeping coordinates and address parts for the uses above.
This is a reading of Google's published terms on 2026-10-05, not legal advice.

| | Google Places (New) | Mapbox | Smarty |
| --- | --- | --- | --- |
| Finds addresses | Best, including many new builds | Good for US addresses | Good; US only; postal-service based |
| May we keep the result? | Place ID only; coordinates 30 days | **Yes, with "permanent" results** | Yes |
| Coordinates | Yes | Yes | A separate product |
| Cost at our size | Likely free (10,000 a month free, then about $5 per 1,000) | Suggestions within a free allowance; about $5 per 1,000 addresses kept | From about $21 a month; every keystroke counts |

**Recommendation: Mapbox,** using its "permanent" results for the address that is
saved, because it is the option whose terms plainly allow what the owner asked
for. Google remains the better matcher; choosing it would mean either accepting
its storage limits or getting advice that our use is permitted.

How it would be built, whichever provider is chosen:

- **Through our own server, not from the browser.** The page asks Backoffice,
  Backoffice asks the provider. The provider's key never reaches the browser, the
  number of requests per person is limited, and it can be tested without the
  provider. No new package is needed; Laravel's built-in HTTP client is enough.
- **Credentials:** one secret access token, entered by the owner directly in each
  server's environment settings, as the Resend key was. A separate token for
  staging and production.
- **What leaves Backoffice:** only the address text being typed. No names, phone
  numbers or anything else about the Lead.
- **If the provider is slow or down,** the form falls back to typing the address.

## 43. How address lookup and service areas are built

Built on 2026-10-05, after the owner approved Mapbox and ZIP-code service areas.

- **Two kinds of request.** Suggestions while typing are Mapbox "temporary"
  results: shown, never stored. The address a person selects is requested again
  as a "permanent" result, which Mapbox allows to be stored indefinitely. That is
  one paid request per address kept, and it is why coordinates may be kept.
- **Server-side only.** Backoffice calls Mapbox from the server with Laravel's
  built-in HTTP client. No package was added. The token is read from the server's
  environment (`MAPBOX_ACCESS_TOKEN`) and is never sent to a browser.
- **Lookup is behind one boundary.** The rest of Backoffice asks for suggestions
  and for a structured address, and does not know that Mapbox answers. With no
  token set, lookup is simply off and addresses are typed.
- **Lookup can never block a Lead.** No suggestion, a refused token, a timeout or
  a nonsense answer all end the same way: the address is typed by hand. Failures
  are reported to the log without the token in the message.
- **Requests are limited:** five characters before the first request, a short
  pause after typing, and 60 lookups a minute per person.
- **Coordinates come only from the provider.** The selected address is held where
  the browser cannot alter it, and a hand-typed address never has coordinates.
- **A service area is a list of ZIP codes per Location,** managed with the
  Location. A Location is suggested only when exactly one active Location lists
  the address's ZIP code. Distance is never used.
- **One question, answered behind a boundary:** "which Location serves this
  address?" Territories drawn on a map can answer it later without changing Leads,
  which store only the Location they were given.
- **A suggestion grants nothing.** It pre-selects a Location only where the person
  may capture a Lead, and the saved Location is authorized on the server as before.
- **Tests never reach an outside service.** The test suite refuses any real
  outgoing request, and the lookup tests use a stand-in for Mapbox.

## 44. Lead routing and assignment (step B4)

Approved by the owner on 2026-10-05 and built the same day.

- **Routing and assignment are separate.** Routing answers "which Location owns
  this Lead?"; assignment answers "who is responsible for working it?". They are
  separate actions and separate data, even if automation later does both at once.
- **One assignee, plus a history.** A Lead has one current assignee. Every
  assignment is also kept as a row with its start, end and the reason it ended, so
  workload, response times, performance and fair distribution can be measured
  later. No report was built.
- **A change of Location always clears the assignee,** even when that person also
  works at the destination. A transfer is an operational handoff.
- **Sales Consultants do not claim Leads.** Distribution stays with management and
  the Call Center, because future routing will weigh Service, Project Size,
  performance and workload. There is no way for a Sales Consultant to take an
  unassigned Lead: not by assigning, not by starting work, and they have no
  Unassigned queue.
- **A Sales Consultant who records a Lead at their own Location is assigned it.**
  That covers a referral, a repeat customer or a field-generated opportunity
  coming to them directly. Anyone else's capture is left unassigned.
- **A Location Manager may move a Lead between two Locations they both manage.**
  Otherwise they may only return it to central. Authorization is checked at both
  ends.
- **Correcting the Received time needs a reason,** because it changes response
  times. Anyone who may correct the Lead may do it. Future times are refused.
- **A Location with active Leads cannot be deactivated.** Refusal only, with the
  count; no override and no bulk action. Active Projects will block it too (B8).
- **Role-appropriate starting view:** Unrouted for company-wide Call Center,
  Assigned to me for Sales Consultants, Unassigned for Location Managers, All
  leads for Owner and Leadership.
- **No recommendation engine.** The Assign dialog shows eligible people and their
  open-Lead count. A recommendation can later be added as a marker in that same
  dialog, with management still choosing.
- **Projects will carry their own Services and Project Size (B8),** copied from
  the Lead when there is one.

Choices made while building, for the owner to confirm:

- **Only people who may assign can leave a Lead unassigned.** A Sales Consultant
  cannot release their own Lead; they ask a manager. This follows the decision
  that distribution is controlled by management.
- **A Sales Consultant still sees unassigned Leads in "All leads",** and may still
  correct the details of any Lead at their Location, because Location is the
  security boundary and assignment is not. They cannot take or start one.
- **The open-Lead count in the Assign dialog counts only Leads the viewer may
  see,** so a Location Manager does not learn about work at other Locations.
- **An unrouted Lead can be assigned only to company-wide lead staff,** since
  nobody else can open it.
- **A new permission, `leads.transfer`,** carries the Location Manager's direct
  move. `leads.route` stays company-wide and covers routing and any move.
- **Received time is corrected from its own small dialog on the Lead page,** not
  inside "Correct details", so the required reason is only asked for when the
  time is what is being changed.
- **The test run's memory limit was raised to 512 MB** in `phpunit.xml`. The
  suite outgrew PHP's 128 MB default on a development machine. Nothing in the
  application changed.

## 45. B4 approved; Received Time cannot break the order of events

The owner approved B4 on 2026-10-05 and confirmed the choices listed under 44:
Sales Consultants cannot release their own Leads; they may see unassigned Leads
at their Locations and correct ordinary Lead details there, but may not claim,
assign, start, release or reassign unless another role they hold allows it; no
"Take it" button; `leads.transfer` with its both-ends check; authorization-scoped
open-Lead counts; Received Time in its own dialog; the multi-role
auto-assignment.

One correction was required and is built:

- **A Received Time correction may not create an impossible order of events.**
  It may not be later than when the Lead was first routed, first assigned
  (including to someone who no longer has it), or first worked. Any of those
  would produce a negative response time.
- **Nothing downstream is rewritten.** A correction that does not fit is refused
  with a message naming the earliest of those moments and its time.
- **When the Lead's record was created is not a limit.** The first build also
  refused a Received Time later than the record's creation time. The owner
  removed that on review: the creation time is a database-record timestamp, not
  business chronology, and a legitimate corrected Received Time can be later.
- The required reason and the audit event are unchanged.

With that correction, B4 is approved.

## 46. Owner impersonation

Requested by the owner on 2026-10-05, to review and troubleshoot each role's
experience during development and for support afterwards. Built the same day.

**What it is.** An Owner can view Backoffice exactly as another active staff
member sees it, from Settings > Users and Access > the staff member >
Impersonate.

**How it works**

- **The session stays the Owner's.** It only remembers who is being viewed as.
  On every request that choice is checked again, and the request is then served
  as the staff member and nobody else. Every permission, policy, location and
  menu is worked out for the staff member alone; none of the Owner's access is
  added. The Owner's identity is put back when the response is ready.
- **Nothing of the staff member's sign-in is involved.** Their password is not
  asked for, shown, changed or reset, and their "remember me" sign-ins on their
  own devices are untouched.
- **It is applied by middleware on every web request,** including Livewire
  updates and pages that were already open. A page the Owner opened as
  themselves cannot be used with the Owner's permissions once impersonating.
- **The session gets a new ID on entering and on leaving.** A recent password
  confirmation, and the location and center last worked in, are not carried from
  one identity to the other.

**Who and whom**

- Only the Owner role may start it. It is not a permission another role could be
  given. Someone holding Owner alongside other roles may.
- Not as yourself, not as a deactivated person, and not as someone who has not
  yet accepted their invitation (they have never signed in, and every page would
  send them to email verification).
- Another Owner may be impersonated.
- It cannot be started while already impersonating.

**While impersonating**

- A red bar stays at the top of every signed-in page: "Viewing Backoffice as
  [Name]", with a "Return to [Owner]" button. It stays in view when the page
  scrolls and is also shown on "Not authorized" pages.
- **Account and security settings are closed:** name and email, password,
  two-factor codes and recovery codes, passkeys, password confirmation and email
  verification. This covers the Backoffice pages, pages that were already open,
  and the sign-in packages' own addresses.
- **Staff accounts and access are closed,** even when impersonating another
  Owner: inviting, granting, revoking, deactivating, reactivating and resending
  invitations. An Owner manages staff as themselves, so such a change is always
  made, and recorded, in their own name.
- Everything else behaves exactly as it does for the staff member.

**Ending**

- "Return to [Owner]" restores the Owner at once and goes back to the staff
  member's page.
- Signing out ends the whole session. No Owner session is left behind.
- If the staff member is deactivated, impersonation ends on the next request and
  the Owner is back as themselves with a notice. A Livewire action in flight is
  not carried out as the Owner; its page is reloaded.
- If the staff member's access changes, the next request simply reflects it.
- If the Owner is deactivated, the session is signed out. If they are no longer
  an Owner, impersonation ends and they continue with their own reduced access.

**Audit**

- Starting and stopping are audit events in the Owner's own name, about the
  staff member. A stop records why: returned, signed out, the staff member became
  unavailable, or the Owner was no longer authorized.
- **A change made while impersonating records both people.** The actor is the
  staff identity the change was made as. The event also carries the real Owner
  (`impersonator_id` and a copy of their name). The audit recorder adds this
  itself for every event, so no caller can leave it out.
- It reads as "Jacob Ransom, impersonating Roseanne Smith". Ordinary screens do
  not show this; the audit history will, when it is built (B11).

**Known limits**

- A record created while impersonating belongs to the staff identity, exactly as
  if they had made it: a Lead they record shows them as the person who recorded
  it and is assigned to them. Only the audit event names the Owner.
- If the session simply expires while impersonating, no "stopped" event is
  recorded, because nothing runs at that moment.
- Impersonation is available wherever the code is deployed, including production
  later. Whether production should restrict or announce it is a question for the
  production-readiness checkpoint.

## 47. Lead notes (step B5)

Built on 2026-10-05, limited to notes on a Lead. The timeline and History view
remain step B11.

- **One `notes` table for every kind of record,** pointing at the record the note
  is about. Only Leads use it today.
- **A note has no location of its own.** Reading, adding and removing are decided
  by the record it is about, so a note can never be seen by someone who cannot
  see its Lead.
- **Adding a note is not an audit event.** The note is the record. Removing one
  is an audit event about the Lead, which names the note, its author and when it
  was written, and does not copy what it said.
- **Notes are never edited or deleted.** Both are refused by the application, not
  only left out of the screens.

Choices made while building, for the owner to confirm:

- **A new permission, `notes.remove`,** for removing anyone's note: Owner,
  Leadership and Location Manager. The plan said "its author or a manager"
  without naming who a manager is. Everyone else removes only their own.
- **An author can remove their own note only while they can still write notes
  where the Lead is.** After a Lead moves away, or their access changes, they can
  no longer reach it.
- **No reason is asked for when removing a note.** Who and when are recorded.
- **A removed note is hidden from everyone,** managers included, until the History
  view is built in B11. Nothing on the Lead page says a note was removed.
- **A note written while impersonating is shown as the staff member's.** The
  first build added a line on the note naming the Owner. The owner removed it on
  review: impersonation is not exposed in ordinary screens. Instead, a note
  created while impersonating records an audit event ("note added while
  impersonating") that holds the real Owner, the staff identity, the Lead, the
  note and the time, without copying the note's text. The note and that event
  are saved together or not at all. An ordinary note still records no audit
  event. The note also keeps the Owner's ID in a column that no screen shows.

The owner approved B5 with that correction, and confirmed the other choices
above.
- **The Production Manager role holds `notes.write`,** as the approved matrix
  says, but cannot see Leads, so it has no effect until Projects exist.

## 48. Customers: the B6 decisions, and how B6a is built

The owner approved the B6 plan on 2026-10-06 with these decisions. They are set
out in full under "Customers: decisions for step B6" in
[checkpoint-b.md](checkpoint-b.md).

- B6 is built in three separately reviewed steps: B6a, B6b, B6c.
- A customer with no Lead is created by company-wide staff only.
- **A Contact may hold several roles for the same Account.** Primary Contact is a
  separate mark, not a role.
- A Residential Account needs a primary Contact; a Commercial Account may start
  without a Contact. Compound names are not split automatically.
- Location staff may link a Lead to a customer they cannot see only on an exact
  normalized phone or email match, shown masked, never on an address alone.
  Every such link is audited.
- No notes on customers.
- Archiving shared customer data is for Owner and Leadership through an
  all-locations grant. This narrows the earlier matrix, which let a Location
  Manager archive.
- A Lead needs an Account, Contact, Property and Location before it can become a
  Project (B8).
- Phone and email are matching signals, never unique identity.
- A Property never stores a Location.

Choices made while building B6a, for the owner to confirm:

- **Roles are their own table,** one row per role on a connection, rather than a
  list packed into one column. The database can then refuse a duplicate, and a
  later report can ask "who are our billing contacts?" directly.
- **A connection between a Contact and an Account is archived, not deleted,** so
  "removed from this customer" can be restored like everything else.
- **Location staff need both permissions at the same Location** to see a customer
  through a Lead: the lead permission and the customer permission. Every role
  that works Leads holds both, so this only matters for unusual mixes of grants.
- **The location filter is offered only for Locations where the person can see
  Leads,** because "a customer at a Location" means "with a Lead there". Someone
  who sees customers but not Leads (Finance, Production with an all-locations
  grant) gets no location filter and no Lead count.
- **Customers appears in the Marketing, Sales, Production and Finance menus,** the
  four places the approved navigation map already listed it.
- **Company-wide customer creation is not in any of the three steps as listed.**
  It needs the Contact form, so it is assumed to belong to B6b unless the owner
  says otherwise. Until then no screen creates a customer.

## 49. Managing customers (step B6b)

Built on 2026-10-06, after the owner approved B6a and asked for a more
identifying Properties column, Contact and Property management, and company-wide
customer creation. Described under "Managing customers, as built in step B6b" in
[checkpoint-b.md](checkpoint-b.md).

- **Two permissions.** `accounts.manage` is a location permission, applied the
  same way as seeing a customer: through an all-locations grant it covers every
  customer; through a location grant it covers customers with a Lead the person
  can see there. `accounts.archive` is a company permission held by Owner and
  Leadership, and counts only through an all-locations grant.
- **A refusal cannot leak,** because the people who can remove or archive are
  company-wide and can already see every Lead that might be in the way.
- **Every change is an audit event saved with it,** and records the real Owner
  when made while impersonating. A person's details and their roles at a customer
  are recorded as separate events, and only what actually changed is recorded.

Choices made while building, for the owner to confirm:

- **"Link existing" searches only contacts the viewer can already see.** It is a
  deliberate lookup, not an automatic suggestion. Matching a new Contact against
  existing ones, including masked matches outside the viewer's sight, stays in
  B6c as approved.
- **A customer's first Contact becomes primary, business or household.** A
  business may have no Contact; once it has one, somebody is primary.
- **Removing a person's last connection archives the person.** Restoring the
  connection restores the person with it.
- **A Contact needs at least one role.** "Other" exists for when nothing fits.
- **A Property needs a street address.** The city, state and ZIP code are
  optional when typed by hand.
- **"The same address" means the same Mapbox place, or the same street, unit and
  ZIP code** after ignoring case, punctuation and the usual abbreviations
  (Street and St, North and N, Apartment and Apt). A different unit or ZIP code
  is a different address.
- **Any company-wide holder of the manage permission may create a customer
  directly,** including a Location Manager or Sales Consultant who has been given
  an all-locations grant, not only Owner and Leadership.
- **The customer's own name and type cannot be edited yet.** Renaming a business
  or switching a household to a business was not in the B6b list. It is raised
  with the owner for B6c.

## 50. Resolving a lead into a customer (step B6c)

Built on 2026-10-06 from the approved B6 plan, with customer editing added at
the owner's request. Described under "Resolving a lead into a customer, as built
in step B6c" in [checkpoint-b.md](checkpoint-b.md).

The owner also confirmed the B6b choices (decision 49) and reworded the note on
editing a shared Contact: "Changes update this person's contact information
wherever they're used in Backoffice."

Choices made while building, for the owner to confirm:

- **Resolving has its own page,** opened from the Lead, with the customer, the
  person and the place on one screen. It is not a pop-up over the Lead.
- **A masked match is shown only when it points to exactly one hidden customer,**
  and never for a person who is also a contact of a customer the viewer can see.
  In those cases nothing is shown and staff may create a new customer. This is
  what keeps "do not reveal counts" and "never reveal hidden relationships"
  true. A company-wide person sees the real match.
- **A masked link attaches the Lead to the customer and the matching Contact
  only.** The Property is chosen afterwards, once the person can see the
  customer.
- **20 masked matches an hour per person.** Seeing the same one again does not
  count. This limits guessing phone numbers by editing a Lead. Every link and
  every correction of a Lead's phone or email is also audited.
- **Business names are matched** after ignoring case, punctuation and words such
  as "The", "Inc" and "LLC". Only ever among customers the viewer can see.
- **People are not matched by name.**
- **An archived customer is never offered as a match,** even to someone who could
  restore it. They would find it under "Show archived" on Customers.
- **Removing a link clears the customer, Contact and Property together.**
- **The new lead form shows no match hints while typing.** The approved plan
  allowed an optional subtle hint; none was added, so intake is unchanged.
- **A household that becomes a business keeps its primary Contact; a business
  that becomes a household loses its business name,** which stays in the audit
  history.
- **A customer can be archived only when it has no active Lead.** Since every
  Lead is active until B7, that means no Lead at all for now.

## 51. B1 to B6 merged and verified on staging; the rest continues on a new branch

On 2026-10-06 the owner approved B6 and asked for an integration checkpoint.

- **B1 to B6 are approved and merged into `main`,** with Owner impersonation, by
  an ordinary merge that keeps each step's commits.
- **The staging integration checkpoint is complete.** What was checked is in
  [roadmap.md](roadmap.md) under "Integration checkpoint".
- **Mapbox is the approved address provider** (decisions 42 and 43), and its
  staging integration is configured and verified with a real lookup from the
  staging server. The owner entered the staging token in Forge; it exists only
  there.
- **B7 to B12 remain unbuilt.** They are built on the
  `checkpoint-b-continuation` branch, started from the verified `main`, one
  reviewed step at a time as before.
- **The production-readiness checkpoint is still planned around B7 or B8.**
  Production does not exist yet and real customer data is still never entered
  into staging.

Why merge before Checkpoint B is finished: six approved steps had built up on one
branch, none of it yet proven on the real server and database. Merging at a point
where every step has been reviewed keeps the remaining work small and means a
problem that only appears on staging is found now, not at the end.

## 52. Qualification, disqualification and nurture (step B7)

Built on 2026-10-06 from the B7 plan as the owner approved it with 18 decisions.
Described under "Qualification, disqualification and nurture, as built in step
B7" in [checkpoint-b.md](checkpoint-b.md).

What the owner decided:

- **Qualified requires a Property** as well as a Location, an assignee, a
  customer, a Contact, a Service with a main one and a Project Size.
- **Disqualification from New is allowed** (spam never needs to be "worked").
  Nothing returns to New.
- **Disqualifying clears the assignment** and keeps it in the assignment history.
  **A reopened Lead is Working and unassigned**; the previous assignee is not
  restored.
- **"Unable to Contact"** needs a Working Lead, 3 days since work started and a
  note. Only Owner, Leadership and a Location Manager may waive the wait, and a
  waiver is audited.
- **Nurture** needs an assignee, a date and a note, has no maximum date, and
  nothing happens automatically when the date passes.
- **Reopening** needs a reason and is for Owner, Leadership, Location Manager
  and Call Center, not a Sales Consultant.
- **The reason's category is recorded as it was at the time.**
- **A duplicate names its original** where one can be identified among Leads the
  person can see; otherwise an explanation. Never merged, never deleted, no
  chains.
- **A dedicated, append-only status history,** not the audit log, carries
  lifecycle reporting.
- **Active** means every status but Disqualified, so Qualified still blocks
  archiving and deactivation until B8.
- **All leads hides Disqualified** unless that status is chosen. No Disqualified
  queue.

Choices made while building, for the owner to confirm:

- **One new permission, `leads.waive_contact_wait`,** held by Owner, Leadership
  and Location Manager. It is the only way to express "managers but not the Call
  Center" without naming roles in the code. It is a location-level permission.
- **Reopening and correcting a reason use the existing "may assign Leads here"
  rule,** which is exactly Owner, Leadership, Location Manager and Call Center.
  No new permission was needed. It also fits: a reopened Lead has to be handed
  out again.
- **The two special reasons are recognized by a marker** on the reason, set by
  the migration on the starting values "Unable to Contact" and "Duplicate Lead".
  Renaming them keeps the rule. A newly added reason never has one. The marker is
  not editable in Settings, like "note required".
- **Correcting a reason is limited to the people who may reopen,** since a
  disqualified Lead has no assignee.
- **Correcting only the note keeps the category the Lead was disqualified
  under.** Choosing a different reason takes that reason's category as it is now.
- **Possible originals for a duplicate** are other visible Leads with the same
  phone, the same email or the same customer, newest first, at most eight.
- **The follow-up note is separate from Lead notes** (B5). It says what the
  follow-up is about and is replaced when the follow-up is rescheduled; each
  version stays in the status history.
- **A Qualified Lead can be disqualified.** The plan listed it and nothing
  replaces it until Projects exist.
- **The Leads page gained a fifth view, Follow-ups,** and its Status filter now
  starts on "Open leads" in every view.
- **The Lead page does not show the status history yet.** It is recorded; showing
  it belongs to the timeline (B11).
- **Location deactivation and customer archiving needed no new rule:** they
  already refuse while "active" Leads exist, and active now includes Qualified
  and Nurture and excludes Disqualified.

**The owner confirmed all of these on 2026-10-06** and approved B7 in principle,
pending a browser review: the separate `leads.waive_contact_wait` permission and
who holds it; reopening and correcting through the existing authority to assign;
the markers on the two special reasons; "Unable to Contact" for Working Leads
only; category snapshots that never change, with a genuinely corrected reason
taking the new reason's current category; "Open leads" as the filter's default;
and no status history on the Lead page until B11.

The owner also required that **Follow-ups never loses an unassigned Nurture
Lead.** For someone who may assign Leads at the current Location, the view lists
every Nurture Lead there, assigned or not, with "Unassigned" shown. A Sales
Consultant still sees only their own. That was already how it worked for a Lead
moved between Locations. One gap was closed: a Nurture Lead **returned to
central** has no Location as well as no assignee, and was missing from the view.
It is now listed for the people who may see unrouted Leads (Owner, Leadership and
a company-wide Call Center Agent).
## 53. How work is planned, reviewed and approved

Decided by the owner on 2026-10-06. The agreement is
[collaboration.md](collaboration.md).

- Jacob is the product owner and the only source of approval. Claude Code is the
  implementation engineer. ChatGPT is Jacob's review partner: it advises him,
  cannot see the repository, and has no authority to change it.
- **The approved documents in `docs/` are the canonical record.** A conversation
  stops being the record once its decision is written into them.
- A step that needs an unrecorded decision stops at a planning report. Built work
  stops at a report. Both are handed over in one file,
  [review/current.md](review/current.md), which is temporary and is updated or
  cleared once the decisions are recorded.
- The existing discipline is unchanged: one step at a time on the checkpoint
  branch, the complete local check, both GitHub jobs, a report, and a stop.

Why: every review had been carried between tools as a long pasted prompt, and
decisions risked living only in a conversation.

How it reaches every session: the rules that must always apply are also in
`.ai/guidelines/collaboration.md`, which Laravel Boost builds into the generated
agent instructions (`AGENTS.md`) when `php artisan boost:update` runs. That file
is generated and not committed, so the committed guideline is the source.

Rules out: treating advice from any AI tool as approval; putting secrets or real
customer information in a review file; an archive of old handoffs (Git history
serves).

## 54. Projects (step B8): the plan as approved, not yet built

The owner approved the B8 plan in principle on 2026-10-06 with these decisions.
**B8 is not started.** The production-readiness checkpoint comes first.

- **Two reviewed steps. B8a:** the Project record, creating one from a Qualified
  Lead, creating one directly, the Project page, the Projects list, visibility.
  **B8b:** responsibilities, transfer, archive and restore, notes on a Project,
  the blocking rules, and clearing responsibilities when access is lost.
- **Creating from a Lead:** the Lead's assigned Sales Consultant, an Owner,
  Leadership, or a Location Manager within scope. Not the Call Center. The Project
  takes the Lead's current Location, and uses the Account, Contact and Property
  the Lead already resolved (B7).
- **First Sales Consultant responsibility:** the Lead's assignee, or the creator
  of a direct Project, when that person is eligible. Otherwise it is left unfilled.
- **Who may hold a responsibility:** Sales Consultant responsibility needs the
  Sales Consultant role at the Project's Location; Production Manager
  responsibility needs the Production Manager role there. Being able to edit
  Projects is not enough. The person assigning (Owner, Leadership, Location
  Manager) need not hold that role. A responsibility still grants no access.
- **Transfer clears every responsibility,** even for someone who also works at the
  destination, and needs a reason. What was held before stays in the history.
- **An archived Project does not reverse the Lead's history.** Once a Lead has
  produced any Project it stays Qualified for good: it cannot return to Working,
  move to Nurture, be disqualified or be reopened into an earlier stage, even if
  every Project from it is later archived. A Project created by mistake will get
  its own deliberate workflow if one is needed; archiving is not that. A Qualified
  Lead may still produce further Projects. This replaces the first proposal, in
  which archiving the only Project would have released the Lead.
- **Sales outcome is added in B8 with the single value Open** and no screen to
  change it. Won, Lost, Sold Amount and Sales Loss Reasons stay in B9.
- **A title is required,** pre-filled where possible as "Primary Service — short
  street address" (for example "Exterior Painting — 123 Oak St"). It is ordinary
  editable data and is not regenerated when the Service or Property changes. The
  description is optional.
- **Menus:** the shared Projects page appears in Sales and Production only. Call
  Center and Finance get no Projects menu yet; other authorized people reach a
  Project from the customer page.
- **Every Project carries its own Services, with exactly one primary, and its own
  Project Size with the range as it was.** Copied from the Lead when there is one;
  captured for a direct Project. Reporting on Projects never depends on a Lead's
  classification, which can change.
- **Relationships:** Property and Location required; the Account is reached
  through the Property; the originating Lead is optional; the primary Contact is
  optional and, when given, must belong to the Account.
- **No file storage in B8.** Attachments, photos and object storage are B10. No
  bucket is created and no storage driver installed before then.

## 55. B7 reconciliation only (2026-10-07)

**Approved by Jacob.** The new target product architecture supersedes conflicting
older plans, but this approval implements only these bounded B7 corrections:

- Present the existing stored `nurture` status as **Deferred Follow-up**, with a
  **Schedule follow-up** action: a deliberate manual callback requiring a date and
  note. It is not the future multichannel nurture system. Stored status/event
  identifiers and existing history stay unchanged.
- Retire **Unable to Contact** as a new disqualification or newly selected
  correction reason. Nonresponse does not become terminal merely because time
  passed. Remove the three-day rule and waiver action without replacing them with
  guessed thresholds. Existing records remain readable and their notes may be
  corrected; legitimate reason corrections and reopening remain available.
- **Qualified** means the existing qualification milestone only, not booked,
  Lead Issued, demoed, sold or Project-created. Existing qualification requirements,
  assignment and first-qualification history remain unchanged.
- Preserve legitimate disqualification, duplicates, reopening, audit/history and
  all other authorization behavior. Existing waiver grants remain legacy only;
  no lifecycle action consumes them.
- Atomically guard B7 lifecycle changes with a monotonically increasing revision,
  including same-status reschedules/corrections. Use one additive revision column
  with a zero default for existing Leads. Claim it transactionally against the
  caller's revision, status, Location and assignee; validation, assignment changes,
  history and audit share that transaction. Unchanged saves retain the revision.

This supersedes the conflicting B7 rules in decision 52. It does not approve a
new roadmap, B8/Projects, Contact Center, appointments, dialer, Inbox, AI, deployment
or any downstream feature. Decisions 53/54 and other older future plans do not
provide authorization to start them. Stop for owner review; do not merge or deploy.

## 56. B7 owner-review corrections (2026-10-07)

**Approved by Jacob.** Fix only the B7 review findings before owner re-review:

- The Follow-ups badge must count the same eligible result as the table, including
  future callbacks, the current search and all pages. Preserve existing location,
  assignment and unrouted authorization. This supersedes the due/overdue-only
  badge rule; Assigned to me and assignment workload counts keep their rules.
- Replace the native Return to working confirmation with the existing Flux modal
  pattern. Use it for Resume working too, preserve lifecycle authorization,
  assignment and history, and reject stale dialog submissions.
- Clear obsolete disqualification field errors when the selected reason changes;
  the newly selected reason must still be validated on submission.

No new architecture, B8, merge or deployment is authorized.

## 57. Accessible application confirmation dialogs (2026-10-07)

**Approved by Jacob.** Replace every application-triggered browser-native alert,
confirmation or prompt with a consistent accessible styled in-app dialog. The
current inventory contains nine native confirmations and no production alerts or
prompts: customer archive, customer-contact removal, property archive, Lead-note
removal, Lead-customer unlink, list-option deactivation, Location deactivation,
staff deactivation and access revocation.

- Use the shared Flux confirmation component. The safe Cancel action receives
  initial focus, Tab and Shift+Tab remain inside the dialog, Escape and Cancel
  dismiss without mutation, and focus returns to the trigger.
- Preserve every existing authorization, validation, audit and domain-action
  semantic. Opening a dialog resolves and authorizes the target but changes
  nothing. Confirmation resolves and authorizes the locked target again before
  calling the existing action, so stale or substituted records are not trusted.
- Keep the standard durable in `.ai/guidelines/collaboration.md` and
  `docs/design-system.md`, and enforce the native-dialog prohibition with a
  regression test.
- Browser- and operating-system-owned permission dialogs are outside this rule;
  they are not application UI and must not be bypassed.

This is a bounded owner-review extension. It does not authorize B8, new product
behavior, dependency changes, merge, deployment, or staging/production mutation.

## 58. B7 merge and next planning boundary (2026-10-07)

**Approved by Jacob.** Merge the reviewed `checkpoint-b-continuation` branch into
`main` with the ordinary merge strategy that preserves its commits. The automatic
staging deployment caused by pushing `main` is allowed for this merge. No separate
deployment action and no production deployment are authorized.

B7 is complete after the merge. Do not start B8 or another feature. The next work
is planning and documentation: reconcile [roadmap.md](roadmap.md) against the
canonical [product-architecture.md](product-architecture.md), then return the
result for the owner's approval before implementation.

## 59. Architecture-to-roadmap reconciliation proposal (2026-10-07)

This is a **documentation reconciliation proposed for owner review**, not
implementation approval. [product-architecture.md](product-architecture.md) is
the target-direction authority; `LOCKED`, `CONFIGURABLE`, `PENDING` and `DEFERRED`
describe product certainty, separately from whether implementation is proposed,
approved or built.

- Decisions 27, 28, 34 to 37 and 54 remain intact as historical Checkpoint B
  context. Their unbuilt B8-to-B12 sequence, Project-from-Qualified transition and
  B9-only Open/Won/Lost assumptions require revalidation before implementation.
  This entry does not invent the exact Project creation point or Pending ownership
  rules. Decisions 55 to 58 remain authoritative for built B7 and its merge.
- The target has five parent Centers: Marketing, Sales, Production, Finance and
  Company. Color Studio is an external surface; Settings is under Company.
  Finance includes People & Access in navigation without expanding the Finance
  role or any existing staff-management permission.
- Marketing Contact Center and Inbox are separate. Sales uses one Workspace
  instead of top-level Estimates and Proposals. Production uses one Workspace
  instead of separate Project/stage modules. Shared Customers and related records
  remain canonical shared records. None of these target surfaces is claimed built.
- Unified Notes preserve context, provenance and history. Customer Activity is a
  selected stream of major business events, not every message or audit event.
  Manual Deferred Follow-up remains the B7 callback workflow and is not silently
  converted into future automated scheduling.
- Existing authorization remains the implementation authority: related-record
  visibility never reveals unrelated records; responsibility never grants access;
  grants do not union into broader authority; sensitive financial fields require
  explicit permissions. Target navigation placement changes none of those rules.

The proposed next sequence is: (1) five-Center shell alignment after a reviewed
route/ID/access compatibility map; (2) shared Customer Activity and unified Notes;
(3) contact-attempt evidence without provider or penalty rules; (4) scheduled
work and an atomic due queue, with cadence configurable and scheduler/timezone/
retry contracts decided first; (5) an Appointment issuance and ownership-handoff
domain contract, leaving Project transition and Pending policy unresolved.

The owner must approve or revise this sequence and authorize its first bounded
slice before implementation begins.

## 60. Five-slice order and slice 1 planning (2026-10-07)

**Approved by Jacob.** Use the five-slice order proposed in decision 59. This
approval authorizes planning only for slice 1, the five-Center shell alignment.

The implementation plan must map the live registry, routes, stable IDs, gates,
location scope and active-navigation behavior to Marketing, Sales, Production,
Finance and Company. It must keep all working URLs reachable through retained
routes, aliases or redirects; keep Color Studio reachable as an external surface;
place Settings under Company without widening access; and keep Finance → People &
Access permission-filtered by the existing staff-management gate. Unbuilt
workspaces remain unbuilt.

The reviewed proposal is recorded in [navigation-map.md](navigation-map.md). No
navigation code, permission change, B8 work, merge or deployment is authorized
by this decision. Slice 1 implementation requires Jacob's next explicit approval.

## 61. Standing authority to release approved work to staging (2026-10-07)

**Approved by Jacob.** Commit and push approved work using the connected Windows
repository and existing Git credentials. Merge completed, verified work into
`main` and allow automatic staging deployment without another approval request.
This explicitly includes `docs/architecture-roadmap-reconciliation`. Verify the
remote commits and relevant CI results. The standing agreement is recorded in
[collaboration.md](collaboration.md).

This supersedes earlier requirements to ask again for each merge or staging
deployment within approved scope. It does not approve navigation implementation:
planning is approved, and the compatibility plan remains a proposal until Jacob
authorizes implementation. No force-push, production deployment, destruction of
important data or expanded feature scope is authorized.

## 62. Slice 1 five-Center navigation implementation (2026-10-07)

**Approved by Jacob.** Implement the reviewed slice 1 compatibility map only:
show Marketing, Sales, Production, Finance and Company as the five Centers; place
Settings under Company; and keep Color Studio reachable as a separately grouped
external destination. Preserve existing URLs, route names, stable IDs, gates,
location scope and shared-page active-context behavior. Finance → People & Access
must remain filtered by the existing staff-management permission and does not add
that permission to the Finance role. Unbuilt target items remain muted navigation
and gain no feature behavior.

This approval covers the navigation registry and shell, the permission-aware
`/settings` compatibility landing, related views/routes, regression tests and
handoff documentation. It does not authorize database, permission-grant, policy,
domain-feature or dependency changes, B8, slices 2–5, production action or a force
push. Under decision 61, the completed work may merge and deploy to staging only
after the required local checks, exact-commit GitHub jobs and owner browser review
are complete.

## 63. Slice 3 manual contact-attempt evidence foundation (2026-10-08)

**Approved by Jacob.** Implement only the bounded contact-attempt record and Lead
history foundation. An attempt is immutable evidence linked to its Lead and stores
the responsible rep, manual source, channel, direction, actual event time, number,
duration, factual answered/connection disposition, lifecycle result and the
location, linked customer/contact, lifecycle status and impersonation provenance
in effect when it was recorded.

Manual entries must be identified as manual and never presented as provider
verification. A sent message or voicemail alone is not a real connection. Manual
records cannot claim a recording or transcript, and recording an attempt must not
change Lead status, assignment, follow-up or Customer Activity. Every write must
recheck current Lead/location authorization, and each history row remains scoped
to its recorded location and currently visible related customer data.

This approval covers the additive schema, enums/model/action, the manual recording
form and Lead history, regression tests and handoff documentation. It does not
authorize a provider integration, outbound call or message, dialer, queue, AI,
nurture/cadence behavior, automated punishment or manager policy, B8, slice 4,
production action or a force push. The implementation returns for owner review
after local checks, rendered browser review and exact-commit GitHub checks.

## 64. npm security fixes and merge guideline correction (2026-10-08)

**Approved by Jacob.** Fix the critical npm security warnings reported by
`npm audit`, using non-breaking updates only. This is the owner approval that
[project-brief.md](project-brief.md) requires for a dependency change, and it is
limited to these security fixes: no new package, no major or otherwise breaking
upgrade, and no feature, permission or behaviour change.

A critical warning that can only be fixed by a breaking or major version change,
or that cannot be fixed at all, is not forced. It is left as it is and reported
to Jacob with a plain-English recommendation. The before and after `npm audit`
results are reported as they actually are and recorded in
[security-notes.md](security-notes.md).

The same approval corrects the merge line in `.ai/guidelines/collaboration.md`,
which still described the per-checkpoint merge approval that decision 61
superseded. It now matches decision 61 and [collaboration.md](collaboration.md).
No rule changed; the short guideline was brought back in line with the record.

## Slice 4 decisions (65 to 74)

Decided by Jacob in conversation on 2026-10-08 and recorded here by planning job
#9. The technical plan is [slice-4-plan.md](slice-4-plan.md).

## 65. Slice 4 scope, steps and implementation approval (2026-10-08)

**Approved by Jacob.** Slice 4 delivers the scheduling engine and a simple working
queue in Marketing > Contact Center: a "due now" count and a **Next lead** button
that gives the setter one Lead nobody else can get. They call on their own phone
and log the result with the existing slice 3 manual contact-attempt form. The
system schedules the next attempt.

It is built in three separately reviewed steps: **4a** settings and timezones,
**4b** the engine, **4c** the queue screen.

**Jacob's approval of this planning batch is his explicit implementation approval
for slice 4 as described in decisions 65 to 73 and in
[slice-4-plan.md](slice-4-plan.md), and for nothing beyond it.** Each step is
still built on its own, checked, reviewed and reported before the next begins.

Not included, and not authorized: a dialer, a provider integration, any outbound
call, text or email, the new-lead popup, the snooze tray, Aged Leads, AI,
penalties, new packages, paid services, slice 5, B8, Projects and any production
action.

## 66. The call cadence (2026-10-08)

**Approved by Jacob.**

- **Phone only.** One cadence for the whole company.
- **Default:** day 1 immediately, about 30 minutes later, and about 2 hours later;
  day 2 three attempts; day 3 two; days 4 and 5 two each. Twelve attempts. On
  days 2 to 5 the attempts are spread evenly through calling hours.
- **Editable** on a settings page under Company > Settings. Only Owner and
  Leadership may change it, through a new company-scope permission. A change
  applies to attempts scheduled from then on and is audited.
- **Every newly captured Lead enters the cadence.** Leads that existed before
  go-live do not enter automatically.
- **Day 1 is the day the Lead arrives,** unless it cannot be called that day (for
  example it arrives at 9 pm); then the next calling day is day 1.
- **Attempts are never skipped.** One that does not fit before closing waits for
  the next opening and the rest of the schedule shifts along, so every Lead still
  gets all twelve.

Rules out: per-Location or per-source cadences; text or email steps; dropping an
attempt because the day ran out.

## 67. Leaving the queue; a logged attempt now advances the cadence (2026-10-08)

**Approved by Jacob.** A Lead leaves the queue when:

- a real two-way connection is logged; a person then decides the next step;
- it is disqualified;
- a manual Deferred Follow-up is scheduled; that B7 callback takes over and stays
  a separate workflow, unchanged; or
- it reaches the last attempt with no connection, when it is marked **"Cadence
  finished, no contact"** so managers can find it.

A voicemail or a sent message does not end it. The marker is not a lifecycle
status: it adds and changes no B7 status.

**This changes one slice 3 rule.** Decision 63 said recording an attempt has no
follow-up side effect. From slice 4, logging an attempt advances the cadence.
Everything else in decision 63 stands: an attempt still never changes the Lead's
lifecycle status or its assignee, and is still not Customer Activity.

## 68. Each Location has its own timezone (2026-10-08)

**Approved by Jacob.** Each Location gets its own timezone, default US Eastern.

**This supersedes the part of decision 40** that said one company timezone
applies until locations in different timezones need their own.

- Calling hours are evaluated in the Lead's Location timezone.
- An unrouted Lead uses Eastern until it is routed, then its Location's time.
  Jacob accepts this as an edge case.
- In the queue, times are shown in the setter's own device timezone, with the
  Location's local time beside them.

**Known follow-up, not built in slice 4:** existing screens (Received time,
follow-up dates and the rest) keep company time for now. Switching them to
Location time is a separate later job and needs its own approval.

## 69. Calling hours and calling days (2026-10-08)

**Approved by Jacob.**

- **Hours:** 8:00 am to 9:00 pm local by default. One set of hours for the whole
  company, applied in each Location's local time.
- Owner and Leadership may **narrow** them (the team is small at first) but never
  outside 8 am to 9 pm. A **Reset to default** button restores the default.
- **Days:** tickable, all seven by default. They call on Sundays.
- No holiday calendar.

## 70. Who works the queue, holds, order and skipping (2026-10-08)

**Approved by Jacob.**

- **Who:** Owner, Leadership, Location Manager and Call Center Agent, through a
  new permission. Not Sales Consultant. People only receive Leads at Locations
  they already have access to. Unrouted Leads only go to people with company-wide
  access.
- **Claiming is a temporary hold, not assignment.** It never changes the
  assignee, and every Lead in the cadence is in the shared pool whoever it is
  assigned to.
- **A hold lasts 5 minutes by default,** adjustable on the settings page. It ends
  when the attempt is logged. If the setter walks away, the Lead returns to the
  queue when the hold expires. One held Lead per setter.
- **Order:** never-called new Leads first, newest first; then follow-up attempts,
  most overdue first. Setters get the next Lead and cannot pick from a list.
- **Skip:** a setter may put a Lead back without calling but must choose a short
  reason. It is recorded for managers, with no automatic penalty, and the Lead is
  not offered straight back to the same setter.
- **Disqualify on the card,** using the existing B7 rules, permissions and
  reasons. Jacob expects spam and test leads to be the main case.

This does not change decision 44: Sales Consultants still do not claim Leads, and
a hold is not a way to take one.

## 71. Failure rules, Put back in queue and the manager summary (2026-10-08)

**Approved by Jacob.**

- **Attempts never pile up.** A Lead has only one attempt due at a time, and the
  next is scheduled only after the current one is logged.
- **After an outage or restart the system catches up by itself,** with nothing
  lost or duplicated, and open holds expire normally.
- **If a held Lead is disqualified or routed elsewhere, or the setter loses
  access, the hold ends at once and the setter is told.**
- **Every save rechecks current authorization.**
- **Put back in queue.** People who may already assign Leads there get this
  action, with a required note, recorded in history, to correct a wrongly logged
  result or to restart a Lead marked "Cadence finished, no contact".
- **Manager summary** at the top of the queue: due now, longest wait, Leads
  currently held and the cadence-finished count, with a warning if the background
  timer has not run in the last 10 minutes. No email or text alerts.

(Changed for Call Center Agents by decision 85: they are to see the manager
summary and Put back in queue only when Leadership switches that on. Not built
yet.)

## 72. Future requirement: a confirmation text outside calling hours (2026-10-08)

**Recorded by Jacob as a future requirement. Not built and not authorized.**

Once texting exists, a Lead that arrives outside calling hours still gets a
confirmation text immediately. No provider is chosen, and a paid service needs
Jacob's separate approval. Slice 4 sends nothing to anyone.

## 73. How slice 4 is designed (2026-10-08)

The technical contracts the roadmap listed as pending are now specified in
[slice-4-plan.md](slice-4-plan.md). In short:

- **The queue is read from stored state, never driven by timer events.** Each
  Lead in the cadence stores the one attempt that is due. Nothing is generated in
  advance, so nothing can pile up, and after an outage there is nothing to replay.
- **One conditional database update decides who gets a Lead,** the same pattern
  the B7 lifecycle revision uses. It needs nothing only one database offers, and
  is proven on SQLite and MySQL 8.4, including by real simultaneous processes.
  The database itself refuses a second hold for one setter and a second use of
  one cadence step.
- **The background timer is a safety net and a heartbeat.** It runs every minute,
  tidies up and proves it is alive. The queue stays correct if it stops; the
  manager summary says so. It needs Laravel's scheduler enabled on staging and
  nothing else: no queue worker, no new package, no paid service.
- **Times are stored in UTC** and calling hours are checked live in the Lead's
  Location timezone. A scheduled time is never recalculated when a Lead moves or
  a setting changes.
- **"Cadence finished, no contact" lives on the cadence record,** not in the Lead
  lifecycle. No B7 status, history row or revision is touched.
- **Queue activity has its own append-only history;** audit events are kept for
  the settings, the timezone and Put back in queue.
- **Two new permissions:** `settings.contact_center.manage` (company scope; Owner
  and Leadership) and `leads.work_queue` (location scope; Owner, Leadership,
  Location Manager, Call Center Agent).

Choices made while planning, where Jacob's decisions left a detail open. Each is
in the plan, and each is for Jacob to confirm or change:

- **"About 2 hours later" on day 1** is read as about two hours after the Lead
  arrived, so the third attempt follows the second by 90 minutes. It is editable
  on the settings page.
- **"Spread evenly"** means the first attempt of the day at opening and the rest
  at equal gaps: 8:00 am, 12:20 pm and 4:40 pm for three; 8:00 am and 2:30 pm for
  two, with default hours.
- **What counts as an attempt:** an outbound phone call that did not connect. A
  real two-way connection on any channel ends the cadence. A text or email that
  was only sent is kept as evidence and does not use up an attempt.
- **Skip reasons** are a short fixed list: No usable phone number; Needs a
  manager to look at it; I cannot make this call right now; Other (with a note).
  It is not a sixth managed list (decision 39).
- **"Not offered straight back"** means not for one hold length (5 minutes by
  default). Other setters are offered it at once.
- **The setter's pool is every Location they have queue access at,** whichever
  Location is selected in the header, because a Lead is authorized by its own
  Location (decision 40) and setters do not pick.
- **"Managers" for Put back in queue and the summary** are the people who may
  already assign Leads there, as decision 71 says. That includes Call Center
  Agents, so in practice everyone who works the queue sees the summary.
- **Put back in queue is offered for any Lead that has left the queue** and is
  New, Working or Qualified. A disqualified Lead is reopened first and a Deferred
  Follow-up is resumed first, under the unchanged B7 rules. A finished Lead
  restarts at attempt 1; any other resumes where it stopped.
- **A Location's timezone is set by whoever may manage Locations** (the Owner
  today), on the existing Locations page, from a list of United States zones.
- **Limits on the settings page:** hours in 15-minute steps and at least one hour
  long; at least one calling day; a hold of 1 to 30 minutes; a cadence of 1 to 14
  days with 1 to 6 attempts a day.
- **Contact Center still opens on Leads.** Call Queue is added beside it.

## 74. The queue permission is added in step 4a (2026-10-08)

**Approved by Jacob** in the goal of build job #10 (step 4a): "Add the new queue
permission to Owner, Leadership, Location Manager and Call Center Agent as the
plan defines, without widening any existing access."

The plan had placed `leads.work_queue` in step 4b. This moves only the step in
which it is added to the code: the permission (`WorkLeadQueue`, location scope)
and its four role grants are added in 4a. Its name, scope, roles and rules are
exactly as decisions 70 and 73 and the plan define them.

In 4a the permission guards nothing: no route, navigation item, policy, action or
screen reads it, so holding it changes what nobody can see or do. Step 4b builds
the engine that uses it and step 4c the screen. Nothing else moves between steps.

## Slice 5 decisions (75 to 84)

Decided by Jacob in conversation on 2026-10-08 and recorded here by planning job
#13. The full rulebook is
[slice-5-appointment-rulebook.md](slice-5-appointment-rulebook.md); its rule
numbers are given in brackets. **Design only: none of these decisions authorizes
code, a table, a permission, a screen or Projects.**

## 75. Slice 5 is a design rulebook, and later appointment work must follow it (2026-10-08)

**Approved by Jacob.** Slice 5 delivers the rulebook for appointment issuance and
the handoff of ownership from Contact Center to Sales, and nothing else. Later
appointment work must follow it. Building any part needs its own reviewed plan
and Jacob's explicit approval.

Rules out: treating the rulebook as implementation approval; filling a gap in it
by guessing.

## 76. When a Lead can be booked, and who can book it (2026-10-08)

**Approved by Jacob.** (Rules 1, 2 and 5.)

- A Lead can be booked only when it is Qualified, routed to a Location and
  linked to a customer with a property address.
- A booking needs a salesperson, a date and time, and a length. The length
  defaults to 90 minutes.
- Owner, Leadership, Location Manager and Call Center Agent can book. A Sales
  Consultant can book only a Lead already assigned to them.
- The chosen salesperson must have Sales Consultant access at the Lead's
  Location.
- Backoffice refuses to book a salesperson into a time that overlaps another
  Backoffice appointment. Personal calendar conflicts wait for Google Calendar.

## 77. "Issued" happens when the appointment is saved (2026-10-08)

**Approved by Jacob.** (Rules 3 and 4.) The moment the appointment is saved: the
Lead is assigned to the salesperson; it gets a new status, **Appointment
Booked**; it leaves the call queue; the issued time is stored permanently so
Leads Issued can be counted; an Activity entry is written; and the salesperson
is notified in the app and by an email with a link and no customer details.

Qualified keeps its meaning from decision 55. **Once appointments are built,
Appointment Booked is one of the things that removes a Lead from the slice 4
call queue,** alongside the exits in decision 67. Slice 4 is not changed now.

## 78. Rescheduling, and moving an appointment to another salesperson (2026-10-08)

**Approved by Jacob.** (Rules 6 and 7.)

- **Reschedule:** the salesperson or a manager changes the time. Same
  salesperson, still issued, one issued Lead. The old time is kept in history.
- **A different salesperson:** only a manager. It is a handoff with an Activity
  entry and a notification, and history shows both people.

## 79. Customer cancellation, Cancelled Appointments and cancellation reasons (2026-10-08)

**Approved by Jacob.** (Rules 8 and 11.)

- A cancelled appointment is kept as a cancelled record with who cancelled and a
  reason. The Lead stays with the salesperson to rebook and still counts as
  issued.
- Not rebooked within 30 days of the cancellation (an adjustable setting), it
  comes off the salesperson's list automatically and goes to the call center in
  its own group, **Cancelled Appointments**.
- Cancelled Appointments is a saved segment, selectable on its own for the call
  queue and, once broadcasts exist, for reactivation texts and emails under the
  consent, suppression and send-window safeguards in
  [product-architecture.md](product-architecture.md).
- A call center rebooking may go to any salesperson and is recorded as a
  re-issue with full history.
- **Cancellation reasons are a managed list on the existing Lead & Sales Lists
  page.** The list is reserved; the reasons come from Sales Leadership.

**This supersedes the part of decision 39** that fixed the managed lists at
five. Nothing is added until appointment work is approved.

## 80. Sending an issued Lead back, and "booked in error" (2026-10-08)

**Approved by Jacob.** (Rules 9 and 10.)

- A manager can send any issued Lead back to Contact Center by hand with a note.
  It re-enters the call queue.
- A manager can mark an appointment "booked in error" with a note. The handoff
  is undone, the Lead returns to Contact Center and it does not count as issued.
  Manager-only and recorded.

## 81. A salesperson may pick a released Lead back up (2026-10-08)

**Approved by Jacob.** (Rule 12.) When a Lead was released from a salesperson to
the call center, after a cancellation or an expired Pending, and the homeowner
contacts that salesperson, the salesperson can take it back with a short note
and continue where it left off: same history, same bid, no new issued count. It
leaves the call center groups and an Activity entry is written. If it has
already been rebooked with a different salesperson, a manager must make the
move.

**This is a narrow exception to decision 44** ("Sales Consultants do not claim
Leads"). It covers only a Lead that the same salesperson was issued before.
Everything else in decision 44 stands.

## 82. A Project is created when the sale is Won (2026-10-08)

**Approved by Jacob** as the target rule. (Rule 13.) Before Won, the record is
the Lead and its appointment.

**This replaces the Project-from-Qualified assumption in decision 54** (and the
same idea in decision 27) **and the historical B8 sequence.** It settles the
"exact Project creation point" that decision 59 left open. Nothing is built and
Projects stay unauthorized.

The historical permission rows it affects are listed in the rulebook, rule 13:
`leads.convert`, `projects.create` and `projects.sales_outcome`, with their
matrix rows in [permission-model.md](permission-model.md). None is in the code.
Creating a Project directly with no Lead, and where Pending and Lost are
recorded, are not decided here and need revalidation before any Project work.

## 83. Pending ownership, provisional (2026-10-08)

**Decided by Jacob, provisional until Sales Leadership confirms.** (Rule 14.)
The salesperson owns a Pending for an adjustable period, starting at 30 days,
then it releases to Contact Center Rehash. **Offer Valid Until is a separate
concept and stays open.**

## 84. What slice 5 leaves open (2026-10-08)

**Recorded by Jacob as open.** Nothing below may be assumed:

- which salesperson an issued Lead counts for after a reassignment or a re-issue
  (Sales Leadership);
- offer validity (Sales Leadership);
- the cancellation reasons themselves (Sales Leadership);
- no-shows and appointment outcomes, which belong to the later after-action
  report.

Two readings made while writing the rulebook, for Jacob to confirm or change:

- **"A manager"** means Owner, Leadership or Location Manager at the Lead's
  Location, not a Call Center Agent, as decision 52 already uses the word.
- **A Sales Consultant booking their own Lead books it for themselves,** because
  decision 44 keeps handing out Leads with management and the call center.

Both readings were confirmed by Jacob on 2026-10-09: decisions 88 and 89.

Gaps the decisions do not cover are listed in the rulebook under "Not decided
here". The appointment build plan brings them to Jacob.

## Decisions after the slice 4 and 5 reviews (85 to 89)

Decided by Jacob in conversation on 2026-10-09, in answer to the decisions the
job #12 and job #13 handoffs asked for.

## 85. Call Center Agents see the Call Queue's manager part only when Leadership switches it on (2026-10-09)

**Decided by Jacob. Product direction: LOCKED. Implementation: proposed, not
planned and not approved to build.**

Call Center Agents get a switch that Leadership can turn on to let them see the
management part of the Call Queue. Without it they do not see it.

This changes decisions 70 and 71 for Call Center Agents only. Those gave the
manager summary and Put back in queue to "people who may already assign Leads
there", which includes agents, and step 4c was built that way. **Until the
switch is built, the screen stays as built: agents see the manager part at
their own Locations.** Owner, Leadership and Location Manager are unaffected.

Jacob answered the open questions later the same day (2026-10-09):

- **One switch for each agent.** Leadership allows the manager part person by
  person, not for all agents at once and not by Location.
- **It starts off.** An agent sees the manager part only after someone switches
  it on for them. When the switch is built, agents who see it today stop seeing
  it until then.
- **Owner and Leadership may change it:** the people who already manage the
  Contact Center settings, on that settings page. Each change is recorded in
  the audit history.
- **It covers both places:** on the Call Queue page the summary, the timer
  warning, the cadence-finished list and Put back in queue; and on the Lead
  page the "Call queue" panel, the queue history and Put back in queue. Jacob
  left the exact coverage to the builder, who chose both so that an agent does
  not keep a manager tool through the Lead page.

With these answers the switch was approved to build ("you build everything",
2026-10-09).

**Built on 2026-10-09.** How it was built:

- The switch is a yes or no on the person, not a permission and not a role
  grant. An agent with it off still assigns Leads and works the queue as
  before; only the manager part of the queue is withheld.
- One rule decides it everywhere: the person may assign Leads at that Location,
  and where that comes from Call Center Agent access their switch must be on.
  A person who is an agent and also a Location Manager at the same Location
  keeps the manager part there whatever the switch says.
- It is changed on Company > Settings > Contact Center, in a new section
  "Manager view for Call Center Agents" that lists every active person with
  Call Center Agent access. Each switch saves by itself and writes the audit
  event `staff.queue_manager_view_changed`.
- When this reaches staging or production, every agent's switch is off, so
  agents stop seeing the manager part until someone switches it on for them.

## 86. Skip after calling hours close stays as built (2026-10-09)

**Decided by Jacob.** When a Location's calling hours close while a setter holds
a Lead, the card is replaced by "Calling hours have closed for this lead." The
setter cannot record a skip reason for that Lead, and the hold simply ends. Skip
is not added to that notice.

This corrects one reading in the slice 4 plan, which said a skip is accepted
outside calling hours while the setter still holds the Lead. The engine still
accepts such a skip; the screen no longer offers it.

## 87. The MySQL deadlock fix is approved as its own job (2026-10-09)

**Approved by Jacob for implementation.** Scope is the follow-up recorded in the
4b and 4c handoffs and nothing more: take the Lead lock before the cadence lock
in `EndQueueHold::atLocation` and `RunQueueTick::releaseExpiredHold`, and retry
the hooked actions when the database reports a deadlock, as the claim already
does. No rule, screen, table, permission or audit event changes. It follows the
usual workflow: built on its own branch, proved on MySQL 8.4, reported, and
stopped for review.

**Built on 2026-10-09.** What was built, and what it deliberately leaves alone,
is in [slice-4-plan.md](slice-4-plan.md), contract 5 ("Locks") and "Known limits
and recorded follow-ups". Two things were learned while building it:

- Putting the Lead before the cadence removes the Lead-and-cadence deadlock,
  but one pair cannot share an order: deactivating a Location takes the
  Location row and then a Lead row, and a claim takes them the other way round.
  That pair relies on the retry.
- The existing test check "no process may end in an error" in the
  real-process queue tests never failed on an error, because of how the test
  library's key check was called. It is corrected, so those tests now enforce
  what they say.

## 88. "A manager" in the appointment rulebook (2026-10-09)

**Confirmed by Jacob.** In rules 6, 7, 9, 10 and 12 of the slice 5 rulebook, "a
manager" means Owner, Leadership or Location Manager with access at the Lead's
Location. It does not mean a Call Center Agent. An agent can book, and can
rebook a Lead in Cancelled Appointments, but cannot reschedule a salesperson's
existing appointment, move it to another salesperson, send an issued Lead back
or mark one "booked in error".

## 89. A Sales Consultant booking their own Lead books it for themselves only (2026-10-09)

**Confirmed by Jacob.** A Sales Consultant cannot book their own Lead for a
colleague. Handing a Lead to someone else stays with management and the call
center (decision 44).

## Slice 6 decisions (90 to 96)

Decided by Jacob on 2026-10-10 ("Agreed to all"), in answer to the seven
questions the slice 6 plan asked before step 6a. The plan is
[slice-6-appointments-plan.md](slice-6-appointments-plan.md); the rules it
follows are in [slice-5-appointment-rulebook.md](slice-5-appointment-rulebook.md).

## 90. Slice 6 is appointment booking, in three steps; step 6a is approved to build (2026-10-10)

**Approved by Jacob.** Slice 6 builds appointment booking from the slice 5
rulebook in three reviewed steps: 6a books an appointment, issues the Lead,
lets a manager mark it "booked in error", tells the salesperson and lists
appointments in Sales > Calendar; 6b reschedules, moves to another salesperson,
records a customer's cancellation and sends an issued Lead back; 6c releases
and returns Leads.

**Step 6a is approved for implementation,** with the two permissions the plan
names: `appointments.book` (Owner, Leadership, Location Manager, Call Center
Agent) and `appointments.manage` (Owner, Leadership, Location Manager). A Sales
Consultant holds neither and may book only a Lead already assigned to them, for
themselves (decision 89).

Steps 6b and 6c are approved in order only. Each is planned in detail after the
step before it is reviewed, and 6b and 6c still need the plan's decisions 8 to
11. Left out of slice 6: Pending and Rehash, Projects and the sales outcome,
commissions, Google Calendar, a calendar grid, no-shows and appointment
outcomes, and any message to a customer.

**Step 6a was built on 2026-10-10.** What was built, and the readings made
while building it, are in the plan under "Step 6a as built".

## 91. The salesperson is told inside the app by a bell in the header (2026-10-10)

**Decided by Jacob.** Backoffice gets a small bell in the header with a count
of unread notices, opening a list of notices that each link somewhere. It is
built once in step 6a for "you have a new appointment" and is reused by later
work. It uses Laravel's own notifications table; no package is added.

## 92. An appointment's time is the Lead's Location's time (2026-10-10)

**Decided by Jacob.** An appointment is entered and shown in the Lead's
Location's own timezone (decision 68), always labelled. It is stored in UTC
with the timezone it was entered in kept beside it.

## 93. What may be booked (2026-10-10)

**Decided by Jacob.** Any future time on any day, in 15-minute steps. The
length is from 30 minutes to 4 hours in 15-minute steps and starts at 90
minutes (rule 1). There is no working-hours limit: the salesperson's real
availability is not in Backoffice until Google Calendar is (rule 5).

## 94. Booking takes the Lead from whoever has it (2026-10-10)

**Confirmed by Jacob.** When a Lead that is assigned to someone else is booked
with a salesperson, the earlier assignment ends and stays in the assignment
history, as any handoff does today.

## 95. While an appointment stands (2026-10-10)

**Decided by Jacob.** A Lead with an upcoming appointment cannot be moved to
another Location, returned to central or disqualified: the person is told to
cancel or undo its appointment first. Until step 6b brings cancelling, the way
to free such a Lead is a manager's "booked in error".

If the salesperson loses access to the Lead or is deactivated, the appointment
stays on record, the Lead becomes unassigned as it does today
(permission-model.md, rule 9), and the Lead says its appointment needs a
salesperson, for a manager to fix.

## 96. "Booked in error" puts the Lead back exactly as it was (2026-10-10)

**Decided by Jacob.** Rule 10's "the handoff is undone" means the Lead is as it
was a moment before the booking: Qualified, assigned to whoever it was assigned
to then (or nobody), and, if it was in the call queue, back in it at the
attempt it had reached. The issue does not count (rule 10). It needs a manager
and a note and is recorded.

## Slice 6 decisions before step 6b (97 to 99)

Given by Jacob on 2026-10-10 in answer to questions 8, 9 and 11 of the slice 6
plan. Question 10 (a cancellation that does not come from the customer) was not
answered and is asked again with the step 6b plan. Nothing here approves a
build: step 6b still needs its plan approved.

## 97. A Lead that comes back to Contact Center is Qualified (2026-10-10)

**Decided by Jacob.** A Lead that goes back from Sales to Contact Center (a
manager sends it back, or it is released after a cancellation) shows the status
Qualified again.

**Not settled: who it is assigned to.** The plan recommended "nobody". Jacob's
answer read "it should come back as qualified and assigned to somebody". The
step 6b plan asks which is meant, and who "somebody" would be. Nothing is built
on either reading until he says. **Settled the same day by decision 103:
nobody.**

## 98. Cancelled Appointments gets its own button, worked as hot Leads (2026-10-10)

**Decided by Jacob.** The Cancelled Appointments group (rulebook, rule 8) is not
mixed into the one shared call queue. It gets its own button on the Call Queue.
These Leads "need to be prioritized next to new leads because those are very
hot leads".

Jacob's message said "canceled deployments"; it is read as cancelled
appointments, the group question 9 asked about. The group and its button are
built in step 6c. How "next to new Leads" appears on the screen is settled in
the 6c plan.

## 99. Rebooking after a cancellation adds no issued count (2026-10-10)

**Decided by Jacob.** After a cancellation the Lead can be booked again with
the same salesperson, and that rebooking does **not** add to Leads Issued: it
is one Lead that was issued and brought back.

The reason, in Jacob's words: salespeople are "heavily tracked on NSLI" (Net
Sales per Lead Issued), a second count "would actually negatively impact their
NSLI, and we want to encourage them to get canceled bookings back on the
calendar".

## Slice 6 decisions on the step 6b plan's readings (100 to 102)

Given by Jacob on 2026-10-10 in answer to the four readings the step 6b plan
said it would build "unless Jacob says otherwise". Three are decided here. The
fourth (whether sending a Lead back always cancels its upcoming appointment) he
is still thinking about; it is question 20 in the plan. Nothing here approves a
build.

## 100. Whether a Lead that leaves Sales still counts as issued depends on the reason (2026-10-10)

**Decided by Jacob.** This replaces the plan's reading "a Lead that is sent
back still counts as issued". In his words: it "should only still count as
issued if it was done for the correct reason. If it was disqualified because
it should never have been booked in the first place, then it should not count
as issued."

So a Lead that should never have been booked does not count as issued, however
it leaves the salesperson: sent back, or disqualified. Any other reason leaves
it counted. How the person says which it is, and who may say it, is question
19 in the plan. Rule 10 ("booked in error", manager-only and recorded) already
takes an issue away for a standing appointment; this extends the same idea to a
Lead leaving Sales later.

## 101. A Lead with a cancelled appointment can still be moved, returned or disqualified (2026-10-10)

**Decided by Jacob.** This reverses the plan's reading that such a Lead must be
sent back first. A Lead whose appointment was cancelled can be moved to another
Location, returned to central or disqualified. His example: it was cancelled
because of the wrong service area and should have been at the other Location.

Decision 95 is unchanged for a Lead whose appointment is still upcoming: cancel
or undo it first. What a cancelled Lead looks like after a move or a return is
question 21 in the plan.

## 102. A passed appointment is not changed, provided a missed one has a clear way to be booked again (2026-10-10)

**Decided by Jacob, with a condition.** An appointment whose time has passed
cannot be rescheduled, moved or cancelled. He agreed to that on the condition
that there is "a clear path" for the case he described: the appointment was
missed and the customer messages in afterwards to set a new time. The path is
question 22 in the plan. What happened at the passed appointment is still for
the after-action report (decision 84).

## Slice 6 decisions on the step 6b plan's questions 12 and 14 (103 and 104)

Given by Jacob on 2026-10-10. The plan's questions 13 and 15 to 22 are not
answered yet, and step 6b is still not approved.

## 103. A Lead that comes back to Contact Center is assigned to nobody (2026-10-10)

**Decided by Jacob** ("correct no one"), completing decision 97. A Lead that
goes back from Sales to Contact Center is Qualified and unassigned. The call
queue hands it to the next available person, as it does every Lead, and the
Appointment card says why it came back.

## 104. A cancellation by the salesperson or the company is recorded the same way (2026-10-10)

**Decided by Jacob.** A cancellation that does not come from the customer uses
the same record and the same rules as rule 8. "Who cancelled" offers three
choices: the customer, the salesperson, the company. The Lead stays with the
salesperson, still counts as issued, and the 30 days run the same way.

## Slice 6 decisions that complete the step 6b plan (105 to 114)

Given by Jacob on 2026-10-10 in answer to the plan's questions 13 and 15 to 22,
with two follow-up answers the same day. With them every question the step 6b
plan asked is answered, and **step 6b is built under decision 90**, which
approved the three steps in order.

## 105. A Lead a manager sends back re-enters the ordinary call queue (2026-10-10)

**Decided by Jacob.** His first answer was "no nurturing automations, just
manual reach outs"; asked which of three readings he meant, he chose "Call
Queue, ordinary place". A Lead sent back to Contact Center starts the call
cadence over at attempt 1, due at the next opening of calling hours, in line
with follow-up calls. It is not treated as a new Lead. Nothing is sent to the
customer automatically; Backoffice sends nothing to customers at all.

## 106. A Lead whose appointment is cancelled shows "Appointment cancelled" (2026-10-10)

**Decided by Jacob.** A new Lead status, Appointment cancelled, for a Lead
whose appointment was cancelled and that is still with the salesperson.
Booking it again returns it to Appointment booked.

## 107. Who may record a cancellation (2026-10-10)

**Decided by Jacob.** Anyone who may book that Lead: a manager, a Call Center
Agent, and the salesperson whose appointment it is.

## 108. The Cancellation Reasons list, and what "Other" asks (2026-10-10)

**Decided by Jacob.** The list starts with: Holding off project; Went with
someone else; No longer needed; Other. Owner and Leadership manage it on Lead &
Sales Lists like the other lists.

"Other" needs a typed note and asks whether the Lead is disqualified. Asked
what "disqualified" should do, he chose "Disqualify the Lead": the cancellation
also disqualifies the Lead in the same step, so it leaves the salesperson and
shows Disqualified. Whether it still counts as issued is asked as decision 110
says.

Jacob listed "Other" first; it is stored last, where the other lists keep
theirs, and Leadership can reorder it.

## 109. Rebooking with a different salesperson is for a manager (2026-10-10)

**Decided by Jacob.** While a cancelled Lead is still with its salesperson, a
Call Center Agent or the salesperson can book it again with the same
salesperson only. Booking it with a different salesperson needs a manager and
is recorded as a move (rule 7). After the 30-day release, in step 6c, the call
center may choose anyone (rule 8).

## 110. How a person says whether a Lead leaving Sales still counts as issued (2026-10-10)

**Decided by Jacob,** carrying out decision 100. When a Lead that is with Sales
is sent back, moved to another Location, returned to central or disqualified,
one question is asked with two answers: "It should never have been booked" (the
issue no longer counts, as "booked in error" does) or "Another reason" (it
still counts). Only a manager may give the first answer. When anyone else moves
or disqualifies such a Lead it stays counted.

## 111. Sending back and moving stay two separate actions (2026-10-10)

**Decided by Jacob.** "Move to another salesperson" keeps the appointment and is
for when the appointment should still happen. "Send back to Contact Center" is
for a Lead the call center must work again: it always cancels an upcoming
appointment, and its dialog points to Move. A salesperson cannot send a Lead
back themselves.

## 112. A cancelled Lead that is moved or returned is treated as sent back (2026-10-10)

**Decided by Jacob,** carrying out decision 101. A Lead that is with Sales and
is moved to another Location or returned to central leaves the salesperson and
is then exactly as a Lead sent back: Qualified, assigned to nobody, back in the
call queue as decision 105 says, with the counting question of decision 110.
Its appointments stay on its record. One that is disqualified is Disqualified,
with the same counting question.

## 113. After an appointment's time has passed, another can be booked (2026-10-10)

**Decided by Jacob,** meeting the condition in decision 102. Once an
appointment's time has passed the Appointment card offers "Book another
appointment", under the rules for rebooking after a cancellation: with the same
salesperson by anyone who may book the Lead, with a different one by a manager,
and no new issued count. Backoffice does not record whether the passed
appointment was held or missed; that is for the after-action report (decision
84).

**Changed by decision 126 (2026-10-12):** another appointment can be booked
only once the one that passed has been marked run or no-show.

## 114. The call center is told when a Lead came back from Sales (2026-10-10)

**Decided by Jacob,** while step 6b was being built: "if a cancelled appmt is
going back to the queue then the agent needs to know they are calling a
cancelled appmt, because that has a different script". A Lead that came back
from Sales says so wherever the call center works it: on the Call Queue card
when it is handed out, and on the Lead page. It says whether its appointment
was cancelled, by whom and for which reason, or that a manager sent it back
and why. The marker stays until the Lead is booked again or disqualified.

## Slice 6 decisions for step 6c (115 and 116)

Given by Jacob on 2026-10-10 in answer to questions 25 and 26 of the step 6c
plan. His answers to 23 and 24 are recorded below as far as they go; 27 and 28
he asked to have explained, and they are asked again. Step 6c is not approved.

## 115. Cancelled appointments are called on the same schedule as every other Lead (2026-10-10)

**Decided by Jacob** ("correct"). A Lead in the Cancelled Appointments group is
called on the same cadence and within the same calling hours as every other
Lead, starting at attempt 1. There is no second set of settings.

## 116. The days before a cancelled Lead is released are one setting (2026-10-10)

**Decided by Jacob** ("yes"). One number on Contact Center settings, from 1 to
180 days, starting at 30, changed by the people who change those settings
today (Owner and Leadership). A Lead is released once that many full days have
passed since its cancellation was recorded.

**Said by Jacob on questions 23 and 24, not yet a decision.** On 23: the
cancelled appointment queue "should only have appointments that were cancelled
that are not disqualified". On 24: "it should probably just be a new queue",
with the note that he is not sure how the queues work today, and that what
matters is that a cancelled appointment gets called and the call center knows
it is a cancelled booking to be rebooked. Both read as agreeing with the plan's
recommendations (a separate queue with its own button, holding every cancelled
Lead that has come back to the Contact Center). They are confirmed with him
before anything is built on them. **Confirmed the same day: decision 117.**

## Slice 6 decisions that complete the step 6c plan (117 to 120)

Given by Jacob on 2026-10-10 after the queue as it works today, and questions
27 and 28, were explained to him. With them every question the step 6c plan
asked is answered, and **step 6c is built under decision 90.**

## 117. Cancelled appointments are a queue of their own (2026-10-10)

**Decided by Jacob** ("Yes, you're correct... I think it's a good idea for 23
and 24"). There is a second call queue, Cancelled Appointments, with its own
button beside "Next lead" and its own count. It holds every Lead that has come
back to the Contact Center with its last appointment cancelled and is not
disqualified: released after the waiting period, sent back by a manager, or
moved to another Location or returned to central. "Next lead" never hands one
out, so the agent knows before dialling that it is a cancelled booking to try
to rebook. The Lead that came back most recently is handed out first.

A Lead whose appointment is cancelled still stays with its salesperson first
(rule 8). The call center gets it after the waiting period, or sooner when a
manager sends it back.

**This changes decision 105** for a Lead that comes back with a cancelled
appointment: it goes into this queue, not the ordinary one. A Lead that comes
back after an appointment whose time passed still goes into the ordinary queue.

## 118. The salesperson is warned before a Lead is released (2026-10-10)

**Decided by Jacob** ("that looks fine. I don't mind that warning"). Sales >
Calendar shows how many days are left on each cancelled Lead. The bell warns
the salesperson 5 days before the Lead is released and tells them again when
it is. No email.

## 119. The waiting period starts at 14 days, not 30 (2026-10-10)

**Decided by Jacob** ("Let's change it from 30 days to 14 days"). A cancelled
Lead that is not booked again stays with its salesperson for 14 days. This
replaces the 30 days in rule 8 and the starting value in decision 116. It is
still one adjustable number on Contact Center settings, from 1 to 180.

## 120. Who may take a released Lead back (2026-10-10)

**Decided by Jacob,** carrying out rule 12. Only the salesperson a Lead was
released from by the timer may take it back, with a short note. A Lead a
manager sent back cannot be taken back that way; a manager can still hand it
over. There is no time limit: it can be taken back for as long as it is still
with the Contact Center and has not been booked with someone else or
disqualified.

## Decisions after slice 6 (121 and 122)

Given by Jacob on 2026-10-11, after slice 6 was merged.

## 121. An appointment's outcome and a proposal's outcome are two different things (2026-10-11)

**Decided by Jacob.** They are recorded separately and never as one field:

- **The appointment outcome** is what happened to the visit. He named: a
  no-show, a cancellation, a reschedule.
- **The proposal outcome** is the commercial result. He named: Pending, Lost.

His reason: "you can have multiple appointments for one proposal, and you can
have one appointment with multiple proposals that come from it." So a proposal
is a record of its own, and appointments and proposals are linked many to
many.

What this changes in the record:

- [product-architecture.md](product-architecture.md) 5.6 lists "Won / Pending /
  Lost" as a field of the after-action report, which is filled in for an
  appointment. Under this decision those three belong to each proposal pitched,
  and the report says what happened at the appointment and then gives an
  outcome for each proposal. 5.6 is to be reworded when the after-action
  report is planned.
- Rule 14 of the slice 5 rulebook ("the salesperson owns a Pending") is about a
  proposal, not an appointment and not a Lead.
- Slice 6 already records two of the appointment outcomes he named, as part of
  the appointment: a cancellation (with who and why) and a reschedule (with the
  earlier times). A no-show is not recorded yet.

**To confirm with Jacob when the after-action report is planned,** because his
lists did not name them: that an appointment can also simply have taken place,
and whether "took place but nothing was presented" is its own outcome (the
architecture's Demo Rate needs it); and that a proposal's outcomes are Won,
Pending and Lost. **Answered the same day by decision 123.**

## 122. Work is checked against the product architecture after every slice (2026-10-11)

**Decided by Jacob:** "moving forward... we're always sticking to the plan and
coming back there after each slice or section."

[product-architecture.md](product-architecture.md) is the plan. After a slice
is merged, and before the next one is proposed, the implementation agent goes
back to it and reports: what the plan describes in the area just built that
was not built; what was built that the plan does not describe; and which part
of the plan the next step comes from. The next step is proposed from the plan,
not invented. This is step 10 of the workflow in
[collaboration.md](collaboration.md).

The first check, after slice 6, is in the review handoff of 2026-10-11. It was
prompted by a mistake: the implementation agent said the after-action report
had no plan, when 5.6 specifies it.

## 123. An appointment that ran must have a result, and whether a proposal was presented is counted (2026-10-11)

**Decided by Jacob,** in answer to the three questions decision 121 left.

- **An appointment's status** is one of: cancelled, rescheduled, no-show
  (decision 121), or **run**. "Run" is his word: "appointment was run". He
  also offered "demoed" and "shown"; "run" is the one to use, because an
  appointment can be run without anything being shown.
- **"It took place" is not an outcome by itself.** An appointment that ran
  must be given a result: **Sold, Pending or Lost.** "Sold" is the word he
  uses for what the product architecture calls Won. **Corrected by decision
  124: the result is given to a proposal, never to the appointment, which
  simply shows as run.**
- **Whether a proposal was presented is its own fact.** "An appointment was
  run, but no proposal was built": nothing was pitched or demonstrated and no
  price was given. That is what **Demo Rate** is counted from: of the
  appointments that ran, how many had a proposal presented with a price.
- **A run appointment with no proposal still has a result,** and it is often
  Pending: the salesperson started and has to finish the proposal later.
- **Demo Rate is to be watched.** "One thing we need to keep an eye on is the
  demo rate."

What this means beside decision 121, to be settled in the after-action report's
plan and not assumed:

- Where Sold, Pending or Lost is kept when an appointment ran and no proposal
  exists yet. Decision 121 puts those results on a proposal; this decision
  says the appointment needs one even without a proposal.
- With several proposals from one appointment, whether each has its own result
  and what the appointment then shows.
- "Rescheduled" as a status: slice 6 keeps a rescheduled appointment as the
  same appointment with its earlier times in its history. Whether a report
  needs to count it apart is for that plan.

## 124. Only a proposal has a result; how Demo Rate and wins are counted (2026-10-11)

**Decided by Jacob,** answering the two points decision 123 left open. **It
corrects decision 123 in one place:** an appointment that ran is not itself
given Sold, Pending or Lost.

- **An appointment has no result.** "Appointments don't have one lost or
  pending attached to them. Only proposals have one lost or pending attached to
  them, so the appointment itself would show as run."
- **A result needs a proposal.** "You can't resolve a proposal that hasn't been
  created."
- **Demo Rate** is counted from appointments marked run that have no proposal.
  Such an appointment counts against the salesperson for as long as no
  proposal exists, and counts for them from the day one is created, even if
  that is a day later.
- **Wins are counted against appointments, not proposals.** A salesperson who
  wrote three proposals from one appointment and sold one is not marked down
  for the other two. Two proposals accepted from one appointment count as one
  win.

**Also from Jacob that day, about how the work is steered:** the implementation
agent is not to ask him whether a piece of work is next. It is to say, from
the plan, what is next and why (see decision 122). The first such answer is in
[slice-7-appointment-results-plan.md](slice-7-appointment-results-plan.md),
"Why this is next, from the plan".

**And about his messages:** he dictates them with Wispr Flow, and they reach
the implementation agent as pasted text. They are his own words and are
treated as such, an approval to merge included.

## 125. Slice 7 is approved in four steps, with its eleven answers (2026-10-12)

**Approved by Jacob** ("Follow your recommendation. All the rest follow your
recommendation."). Slice 7 is built from
[slice-7-appointment-results-plan.md](slice-7-appointment-results-plan.md) in
its four steps, each stopping for his review: 7a run or no-show; 7b proposals;
7c results and the after-action report; 7d the first Sales figures. **Step 7a
is approved to build.** 7b to 7d are approved in order.

His answers to the plan's eleven questions, each as recommended:

1. An appointment is marked run or no-show by the salesperson whose
   appointment it is, or a manager, from its start time.
2. A no-show is treated as a cancellation by the customer: the Lead stays with
   the salesperson for the waiting period, then goes to the Cancelled
   Appointments queue, where the card says it was a no-show. It still counts as
   issued.
3. A Lead whose appointment was run shows a new status, Appointment run, still
   with the salesperson.
4. A proposal counts for Demo Rate when it is saved with a name and a price and
   tied to that appointment.
5. A proposal cannot exist with no appointment, in this slice.
6. Sold records the sold amount and the day, and the Lead shows Sold. Creating
   the Project is a later slice.
7. A Lost reason comes from the Sales Loss Reasons list as it stands.
8. Objections are a new managed list that starts with "Other (see note)".
9. A Lead is Sold when one of its proposals is Sold, and Lost when the
   salesperson or a manager marks the Lead lost, which marks every proposal
   still Pending as Lost.
10. **Close Rate is counted for each Lead, not each appointment.** "Correct,
    it's per lead, not per appointment." A return visit that closes the sale
    does not lower the rate. Two proposals sold against one Lead count as one
    win, "unless it's booked again in the future for a second job". Read as: a
    second job is its own Lead for that customer, which Backoffice already
    makes with "New lead for this customer", and so is counted by itself. This
    settles how decision 124's "against the number of appointments" is
    counted.
11. The voice note and its transcript are not in this slice.

## 126. Close out first, a reminder after 15 minutes, and the salesperson is told (2026-10-12)

**Decided by Jacob,** in reply to step 7a's handoff, which listed as a known
limit that nothing made anyone answer. His words: "they can't start another
appointment until the last one was closed out. There should be a prompt and an
email that's sent out 15 minutes afterwards to remind them to close out the
appointment. We want to build the habit that they close it out immediately
afterwards in the car. Salesperson should get notified if a manager corrects
or touches their appointments."

The plan (5.6) said "Goal: 1–2 minutes from the car" and "Appointment remains
operationally incomplete until report is submitted". It did not say what
"incomplete" stops, or anything about a reminder. This decision does, and the
plan now carries it.

1. **Close out first.** Once an appointment's end time has passed and nobody
   has marked it run or no-show, nothing else can be done with its Lead: it
   cannot be booked again, sent back to the Contact Center, moved to another
   Location, returned to central or disqualified. Each says "Say what happened
   at this lead's last appointment first: run or no-show." This changes
   decision 113.
2. **In order.** A salesperson cannot mark a later appointment of theirs while
   an earlier one that is over has no answer. A manager answering for them is
   not held to this.
3. **A prompt.** A salesperson with an appointment that is over and unanswered
   sees a bar under the header on every page, with how many and a link to the
   oldest. It goes when they are answered.
4. **A reminder.** Fifteen minutes after an appointment's end time, if it still
   has no answer, its salesperson gets a notice in the app and an email. Once
   for each appointment. Neither says anything about the customer.
5. **The salesperson is told** in the app when a manager marks their
   appointment run or no-show, corrects that answer, or marks the appointment
   "booked in error". A new time, a move, a cancellation and a Lead sent back
   were already told (decisions 91 and 106).

Read by the implementation agent, for Jacob to change if wrong:

- **"Can't start another appointment."** Backoffice has no step where a
  salesperson starts an appointment, so this is built as items 1 and 2. The
  salesperson can still open their next appointment's Lead and see where to
  go.
- **The block begins at the end time,** not the start. During the appointment
  it can already be answered, and can still be rescheduled or cancelled.
- **The reminder is sent once.** After it, the prompt and the "To close out"
  list are what keep it in view.
- **A manager is not prompted or reminded** about other people's appointments.
  They see them under "To close out" in Sales > Calendar.

## 127. Money is kept in whole cents (2026-10-12)

**Made by the implementation agent while building step 7b,** the first time
Backoffice stores an amount of money. Jacob can change it.

An amount is stored as a whole number of cents (`price_cents`), never as a
decimal number of dollars. People type dollars ("8450", "8,450.50") and see
dollars ("$8,450", "$8,450.50"). One place reads and shows amounts:
`App\Support\Money`. An amount must be above zero and no more than ten million
dollars; anything else is refused, never rounded or guessed.

Why: adding up decimal dollars loses or gains a cent now and then, and Sold
Revenue, NSLI and commission will all be sums of these amounts. The sold
amount in step 7c is to be stored the same way.

## 128. A proposal can be corrected, or marked "added in error" (2026-10-12)

**Decided by Jacob** when he approved the merge of step 7b, which had built
proposals with no way to change one: "yes the proposal should be able to be
edited or removed or voided or archived. i like your ideas on it". The ideas
were the recommendation in that step's handoff, which is now the rule:

1. **Edited.** The salesperson the Lead is with, or a manager, can change a
   proposal's name and price while it is still Pending. Every change is kept
   in the audit record with what it was before.
2. **Removed, voided or archived** is one thing: a manager marks the proposal
   **"added in error"**, with a note. It stays on the record, shown as such,
   and from then on counts for nothing: not for Demo Rate, not for any result
   or figure.
3. **Nothing is ever deleted.**

To be built with step 7c, as recommended.

## 129. The objections list starts with seven (2026-10-13)

**Decided by Jacob** when he approved the merge of step 7c ("go ahead and
merge and use your suggestions"). Step 7c had built the Objections list with
one entry, "Other (see note)", which needs a typed note, so every Lost and
every Still pending needed typing. The list now starts with, in this order:

1. Price
2. Wants to think it over
3. Needs to talk to spouse or partner
4. Getting other bids
5. Timing
6. Financing
7. Other (see note), the only one that needs a note

This is a starting list until Sales Leadership gives theirs (plan, 24). Owner
and Leadership change it on Lead & Sales Lists like any other list.

## 130. Slice 8 is approved, with three answers that change its plan (2026-10-13)

**Approved by Jacob** ("Everything else looks great. Go ahead."). Slice 8 is
built from [slice-8-projects-plan.md](slice-8-projects-plan.md) in its two
steps, each stopping for his review: 8a the Project, 8b the handoff. **Step 8a
is approved to build.** The new permissions in the plan are approved with it.

His answers to the plan's ten questions. Three differ from the recommendation:

1. **One Project for each sold proposal, not one for the Lead.** "One lead can
   definitely have multiple projects going on. That could even be separate
   houses, things like that. Each proposal is connected to a project, not the
   other way around."
2. The Project is made automatically the moment a proposal is Sold. As
   recommended.
3. The title is "Main service — street address", filled in and editable. As
   recommended.
4. **When a manager corrects the sale, the Project is marked "Cancelled: sale
   corrected"** and kept, and brought back if the proposal is sold again. As
   recommended, "for now, but we may be adjusting it in the future".
5. **The handoff is questions the salesperson has to complete, not a notes
   box.** "We have had issues in the past with salespeople not having enough
   detail in the handover, and it creates issues for the project manager." The
   questions themselves are to be proposed with step 8a's handoff and agreed
   before step 8b is built.
6. No Project Coordinator role in this slice. As recommended.
7. A manager at the Location assigns the Production Manager, and a Production
   Manager there can take a waiting job. As recommended.
8. The new permissions, as proposed: `projects.view` for Owner, Leadership,
   Location Manager, Sales Consultant, Production Manager and Finance;
   `projects.manage` for Owner, Leadership and Location Manager.
9. Finance can see Projects. As recommended.
10. No message to the customer in this slice. As recommended.

Read by the implementation agent, for Jacob to change if wrong:

- **"Separate houses."** A proposal today takes its Lead's property, so a
  Project does too. Selling work on another of the customer's houses from the
  same Lead needs a choice of property on the proposal, which is not built.
  It is raised with step 8a's handoff.
- **The Lead still shows Sold once any of its proposals is sold** (decision
  125, answer 9). That is unchanged; each sold proposal now has a Project of
  its own beside it.

## 131. Stakeholder questionnaire reconciled into the plan (2026-10-13)

Jacob supplied *Banana Backoffice Stakeholder Discovery Questions.docx* and
asked that answered items adjust the plan and every remaining question be
listed with a recommendation. The document was treated as source material, not
as implementation instructions.

The answers now constrain the target architecture in
[product-architecture.md](product-architecture.md), including:

- employee-facing “gross margin” language; the current PM Production Bonus and
  Sales commission plans; payment timing and future-period cost adjustments;
- Project closeout, permanent color records, the final walkthrough, PM-owned AR
  timing and the deposit-paid handoff call;
- subcontractor compliance, scorecard visibility, VIP thresholds and current
  bonus rules;
- PFAD hours, scope/equipment limits, deposit, materials, pay and recovery;
- Sales confirmation/discovery, proposal validity and Pending ownership,
  Brand Ambassador tiers and the three current Sales compensation plans;
- invoice/change-order/tax/COGS/bad-debt rules that Finance already answered.

Nothing in this reconciliation authorizes implementation. Exact unanswered
items are deduplicated in
[stakeholder-discovery-open-questions.md](stakeholder-discovery-open-questions.md).
Questions are grouped by the work they can block so deferred Finance,
Commercial or W-2 work does not stop slice 8b. Commercial Sales remains
deliberately deferred.

## 132. Slice 8b handoff questions and property-per-proposal rule (2026-10-13)

**Decided by Jacob:** “I like your recommendations for both of those answers.”

1. The Sales-to-Production handoff requires structured answers for included
   scope, exclusions, promises beyond the proposal, requested timing, site
   access, colors, condition/prep risks, and customer priorities/expectations
   learned during WNBET discovery. It also has an optional final note.
2. Required fields may be answered explicitly with “None”. Production sees a
   waiting Project but cannot take it until the handoff is complete. The
   salesperson sees a persistent prompt and gets one bell/email reminder the
   next morning. The questions are fixed for the first version.
3. Every proposal selects one customer property, defaulting to the Lead's
   property. Its Project uses that property. One proposal cannot span multiple
   properties; each other property needs another proposal and Project.

This settles the product questions that were holding step 8b. It records the
requirements but does not by itself start implementation or merge step 8a.

## 133. Every remaining stakeholder-discovery recommendation is approved (2026-10-13)

**Decided by Jacob:** “Use all of your recommendations to answer the remaining
questions.” The 29 recommendations in
[stakeholder-discovery-open-questions.md](stakeholder-discovery-open-questions.md),
questions 3 through 31, are the answers exactly as written.

This settles, among other things:

- attribution after reassignment; no new no-demo exception; effective-dated
  Sales compensation, with no undefined “disqualifier” behavior;
- the PM job-cost materiality rule and rolling review window; the six-week
  Production-utilization calculation; subcontractor insurance deduction and
  configurable compliance; PFAD pickup/deposit authority;
- W-2 and warranty Performance Pay architecture without inventing a formula;
- the Backoffice/QuickBooks boundary, origin of accounting records, payment and
  AP sync, late-cost materiality, one operational completion month, accruals,
  refund/credit/write-off treatment, variable-compensation handoff, entity and
  dimension starting point, monthly close, controls and reporting; and
- Gross Receipts Tax as a liability, excluded from revenue and gross margin.

Some answers intentionally defer an exact value until Banana supplies evidence
or a technical integration check is performed. In particular: the W-2 P4P
formula is not invented; a QuickBooks product tier follows an integration
spike; actual legal-entity structure requires accountant confirmation; and
Commercial Sales remains deferred. Those are decided safeguards, not open
product questions.

This records policy only. It does not authorize implementation outside an
approved slice, merge step 8a, or start step 8b.

## 134. Slice 8 is merged; the fixes after it; Close Rate follows lead ownership (2026-10-13)

**Decided by Jacob,** in reply to step 8b's handoff: "merge it. make the fixes
- especially close rate - we work off lead ownership - so close rate is based
on who created the proposal and when it was accepted".

1. **Steps 8a and 8b are merged.** Slice 8 is complete.
2. **The fixes that handoff proposed are approved to build, as one step:**
   - a Project is named for what was sold, "Lake house deck — 9 Lake Rd", not
     for the Lead's main service. It stays editable. This changes answer 3 of
     decision 130.
   - the three places where Sales > Performance differed from decision 133:
     whose win it is in Close Rate, corrections, and a no-demo's reason.
3. **Close Rate works off lead ownership.** A win belongs to the salesperson
   who has the Lead and made the proposal, and it is counted in the month the
   proposal was accepted, which is the month it was marked Sold. This replaces
   step 7d's reading, which placed a Lead in the month of its first run
   appointment and gave the win to that appointment's salesperson.

Read by the implementation agent, for Jacob to change if wrong:

- **"Who created the proposal"** is read as the salesperson the Lead was with
  at the sale, because he says "we work off lead ownership" and decision 133
  says the win follows "the salesperson who owned the Lead when the proposal
  was sold". If a manager types a proposal in for a salesperson, the win is
  still the salesperson's.
- **What the wins are divided by** is unchanged: the Leads whose first run
  appointment was in the month (decision 125, answer 10). So a month's Close
  Rate is the Leads won that month over the Leads first seen that month. A
  sale that closes the month after its first visit is a win in the later
  month, and a strong month of late closes can read above 100%.
- **One Lead is one win** (decisions 124 and 125): it counts in the month its
  first proposal was accepted, and a second proposal sold later adds revenue,
  not a second win.
- **Corrections** (decision 133: "auditable metric adjustments rather than
  silently rewriting history") are built for money and wins and for Leads
  Issued: a sale corrected in a later month stays in the month it was made,
  and the correction is taken off the month it was corrected in, shown as
  such. The same for a Lead Issued that is later voided.
- **A no-demo's reason** is the salesperson's own words, asked when an
  appointment is reported as run with nothing presented. It still counts as a
  no-demo whatever the reason (decision 133).

## 135. The fixes are merged; Close Rate is demo to close (2026-10-13)

**Decided by Jacob,** in reply to the fixes' handoff, which asked what Close
Rate is divided by: "merge it - close rate is how many proposals were accepted
by how many were created - the only adjustment we're making from there is one
project is only caluclated. so if 3 proposals were created for some reason for
one project and all 3 were accepted, then it counts once. if only 1 of the 3
was accepted, then it still counts as a single win. otherwise sales reps can
game it by creating multiple proposals for one project and raising their
average close rate artificially. we sometimes do make multiple proposals for a
project. closed projects based on the lead would crate a lead to close rate,
we're looking for a demo to close rate. so if we demo'd at all by if demo had
any sales at all. if that makes sense. then we have appmt to demo rate, then
we have lead to appmt booking rate."

1. **The fixes after slice 8 are merged.**
2. **Close Rate is demo to close.** Of the jobs that were demoed at all, the
   ones that had any sale at all. A job that was run with nothing presented is
   not in it; that is what Demo Rate measures. This replaces what decision 134
   recorded the wins as divided by, the Leads first run in the month.
3. **Several proposals for one job count once,** in what was demoed and in
   what was won, so that making more proposals cannot raise the rate. Three
   proposals with all three accepted is one win; one of three accepted is one
   win.
4. **The funnel is three rates:** lead to appointment (booking), appointment
   to demo (Demo Rate), demo to close (Close Rate).

Read by the implementation agent, for Jacob to change if wrong:

- **"One project" is one Lead.** Backoffice has nothing between a Lead and its
  proposals that groups proposals into a job, and decision 125 (answer 10)
  says a second job for the same customer is its own Lead. So proposals for
  two houses under one Lead count as one demo and at most one win.
- **A Lead is demoed in the month of its first run appointment that has a
  proposal,** for the salesperson that appointment is with. Each Lead once,
  ever: a return visit does not count it again.
- **The win did not change** (decision 134): it counts in the month the
  proposal was accepted, for the salesperson who had the Lead then, and a
  correction comes off the month it is made in. So a month's Close Rate is
  the Leads won that month over the Leads first demoed that month, and a
  month of sales closed from earlier demos can read above 100%.
- **Lead to appointment booking rate is not on Sales > Performance.** The
  plan keeps booking rates with Marketing and Contact Center, by channel (4.1,
  4.6), and they are not built. Nothing is built for it in this step.

## 136. Close Rate as demo to close is merged; continue from the plan (2026-10-13)

**Decided by Jacob,** in reply to the handoff of the Close Rate change: "yes
merge and continue".

1. **Close Rate as demo to close is merged.**
2. **The readings in decision 135 stay as built.** He was asked about two of
   them and did not change them: proposals for two houses under one Lead are
   one demo and at most one win, and the lead to appointment booking rate
   stays with the Contact Center's figures, not built.
3. **"Continue" is read as: go on from the plan.** What the plan has next is
   Pending ownership and Rehash (product-architecture.md, 5.5; decision 131).
   Its plan is written for his approval before anything is built
   (decision 122).

## 137. Slice 9, Pending ownership and Rehash, is approved as recommended (2026-10-13)

**Decided by Jacob,** in reply to the slice 9 plan
([slice-9-pending-rehash-plan.md](slice-9-pending-rehash-plan.md)) and its
nine questions: "I agree with all of that. Go ahead."

1. **Slice 9 is approved in three steps,** 9a the clock, 9b Rehash, 9c the
   Pending figures, each stopping for his review.
2. **All nine answers are as recommended:**
   1. The seven days start the day the proposal was last presented.
   2. A Lead with several pending proposals stays with its salesperson until
      the last of them expires.
   3. A salesperson may move "valid until" up to 30 days ahead on their own; a
      manager to any day.
   4. A booked return visit keeps the Lead with the salesperson past the
      expiry. If it is cancelled or a no-show, the cancelled rules take over.
   5. A Lead run with nothing presented gets the same number of days from the
      appointment, then goes to Rehash too.
   6. When the customer tells the call center no, the setter marks the Lead
      lost with a Sales loss reason and the objection.
   7. A rehash booked by the call center is a new Lead Issued, as a cancelled
      Lead that is rebooked is today.
   8. The three figures of step 9c are as the plan's table.
   9. One bell notice two days before release, no email.

Read by the implementation agent while building step 9a, for Jacob to change
if wrong:

- **A proposal typed in late** is valid until today at the earliest, so it is
  never expired the moment it is saved.
- **A proposal that a correction makes pending again,** or that comes back
  when a lost Lead is undone, starts its days again from that day.
- **Presenting a proposal again never shortens its time.**
- **A day cannot be moved to before today.**
- **A new number of days in the settings** applies to proposals presented from
  then on. One that is already pending keeps its day.

## 138. Step 9a is merged; step 9b starts (2026-10-13)

**Decided by Jacob,** in reply to step 9a's handoff: "Merge and start. Let's
keep this train rolling."

1. **Step 9a, the clock on a pending proposal, is merged.** The readings in
   decision 137 stay as built; he did not change them.
2. **Step 9b, Rehash, starts.** It is built as the plan and decision 137 have
   it and stops for his review.

## 139. Step 9b is merged; step 9c starts (2026-10-13)

**Decided by Jacob,** in reply to step 9b's handoff: "Merge and start."

1. **Step 9b, Rehash, is merged.** The readings listed in its handoff and in
   the plan under "Step 9b as built" stay as built; he did not change them.
   Among them: a Lead is never released sooner than seven days after it last
   became Appointment run; with nothing presented the days count from when
   the appointment was marked run; the call center and a manager, not the
   salesperson it was released from, mark a Lead lost from Rehash; and only
   the timer sends a Lead to Rehash.
2. **Step 9c, the Pending figures, starts.** It is built as the plan's table
   and decision 137 (answer 8) have it and stops for his review.

## 140. The repository is public, for now (2026-10-13)

**Decided and done by Jacob.** On 2026-10-13 GitHub stopped running the two
checks: the month's free allowance of minutes for a private repository was
used up, by about 143 runs of roughly 14 billed minutes each. He was told what
a public repository exposes, that it cannot be fully undone, and that the
implementation agent recommended paying a small amount instead. His words, in
order: "we'll move ot public"; "thats fine - no one will ever know its there";
"can i move it back to private after we're done"; and, having changed it
himself, "okaY ITS PUBLIC - CONTINUE".

1. **The repository is public.** GitHub runs the checks on a public repository
   without the monthly limit, so the rule in
   [collaboration.md](collaboration.md) stands as written: both jobs, SQLite
   and MySQL 8.4, are confirmed on every pushed step.
2. **It can go back to private,** and he asked about doing so "after we're
   done". When is not decided. The natural time is before production holds
   real customer data. Whatever was copied while it was public stays copied.
3. **What is public as a result,** recorded so that it is treated as known to
   outsiders: all the code and its history; the plan and every decision,
   including pay, commission and margin rules and his words quoted in them;
   [security-notes.md](security-notes.md) with its open items; the address of
   the staging site; and the email address on the commits.
4. **Checked before it was changed:** all 187 commits on every branch held no
   password, key or token, no customer information, no database dump and no
   `.env` file. The accounts with a known password are made only on a
   development machine.
5. **While it is public, every commit is published the moment it is pushed.**
   The standing rules do not change, and there is now no margin for a
   mistake: no credential, token, key or customer information in any tracked
   file, and `docs/reference/` is never committed.

## 141. Step 9c is merged; slice 10, pre-production, is approved (2026-10-13)

**Decided by Jacob,** in reply to step 9c's handoff and the slice 10 plan
([slice-10-pre-production-plan.md](slice-10-pre-production-plan.md)): "Merge
and approve. For the welcome call, yes, it's mainly just a checklist item.
We'll have a separate SOP to do that, so that's just a checklist item for
those things. Yes, a workplace should flag a job that no one has called. After
2 business days, it gets flagged for falling behind."

1. **Step 9c, the Pending figures, is merged.** Slice 9 is complete. The
   readings in its handoff stay as built; he did not change them.
2. **Slice 10 is approved in three steps,** 10a onboarding and the rough
   timeframe, 10b the Color Specification, 10c readiness, each stopping for
   his review.
3. **The welcome call is a checklist item** (question 1). How the call is
   made is a procedure the business keeps outside Backoffice. Backoffice
   records that it was done.
4. **A job nobody has called is flagged as falling behind after two business
   days** in pre-production (question 3), in Production > Workspace.
5. **The other seven questions are as recommended:** a rough timeframe is an
   earliest and a latest start; the Production Manager or a manager writes the
   colors and records the customer's approval; changed colors are a new
   version needing approval again; sheen from a short list and the rest typed
   in; the salesperson reads colors and does not write them; colors are not
   required for "ready to schedule"; and no message goes to the customer.

Read by the implementation agent, for Jacob to change if wrong:

- **"A checklist item" is one tick, "Welcome call made",** with the day it was
  made and an optional note. Who they spoke to is not asked for. It can be
  unticked by the same people if it was ticked by mistake.
- **Business days are Monday to Friday,** in the Project's Location's time,
  counted from when the Production Manager took the job or was assigned it.
  Public holidays are not known to Backoffice and count as working days.
- **"Falling behind" is shown, not sent:** a mark on the job in the Workspace
  for its Production Manager and for a manager. No bell notice and no email,
  as the plan's question 3 proposed.

## 142. Step 10a is merged; step 10b starts (2026-10-13)

**Decided by Jacob,** in reply to step 10a's handoff: "Merge and start."

1. **Step 10a, the welcome call and the rough timeframe, is merged.** The
   readings in decision 141 and in the plan under "Step 10a as built" stay as
   built; he did not change them. Among them: the tick asks for the day and an
   optional note; business days are Monday to Friday and a public holiday
   counts as one; the two days run from when the present Production Manager
   got the job; and "falling behind" is a mark, not a message.
2. **Step 10b, the Color Specification, starts.** It is built as the plan and
   decision 141 have it and stops for his review.

## 143. Step 10b is merged; step 10c starts (2026-10-13)

**Decided by Jacob,** in reply to step 10b's handoff: "merge and start".

1. **Step 10b, the Color Specification, is merged.** The readings in its
   handoff and in the plan under "Step 10b as built" stay as built; he did
   not change them. Among them: manufacturer and sheen are needed on every
   line; any change to approved colors needs approval again; an approval
   recorded by mistake is put right by a new version; and "with the customer
   for approval" is optional.
2. **Step 10c, readiness, starts.** It is built as the plan and decision 141
   (question 8) have it and stops for his review. It is the last step of
   slice 10.

## 144. Step 10c is merged and slice 10 is complete; slice 11 is approved (2026-10-14)

**Decided by Jacob,** in reply to step 10c's handoff: "merge and continue".
Asked what "continue" meant, he chose "Yes, all recommendations": start
slice 11 as proposed, with the recommendation on all ten questions.

1. **Step 10c, readiness, is merged, and slice 10 is complete.** The readings
   in its handoff and in the plan under "Step 10c as built" stay as built; he
   did not change them: the checklist shows from the sale on; time in
   pre-production is shown to everyone who sees the list; nobody is notified
   when a job becomes ready.
2. **Slice 11, Work Packages and the exact schedule, is approved** in three
   steps ([slice-11-schedule-plan.md](slice-11-schedule-plan.md)), each
   stopping for his review. The ten answers are the recommendations:
   1. Dates belong to a Work Package. Every job starts with one package for
      the whole job; a large job can be split.
   2. A Work Package holds a name, the scope in words, expected working days
      and the smallest crew. Payout waits for subcontractors.
   3. A window is a first and a last working day, both chosen.
   4. Windows are proposed only on a job that is ready to schedule.
   5. Colors need not be approved before dates are confirmed. They will be
      required before a work order goes to a crew.
   6. Nothing about crews in this slice. The "crew-selected window" state
      waits for subcontractors; the Production Manager confirms with the
      customer directly.
   7. Rescheduling: the Production Manager or a manager, with a reason every
      time; the old dates kept; the salesperson told in Backoffice.
   8. A ready job with no confirmed dates is flagged "needs dates soon" when
      its rough timeframe starts in less than three weeks.
   9. The Schedule page is a plain list by week.
   10. No message to the customer.
3. **Step 11a, Work Packages and proposed windows, starts.** It stops for his
   review.

## 145. Step 11a is merged; step 11b starts (2026-10-14)

**Decided by Jacob,** in reply to step 11a's handoff: "go".

1. **Step 11a, Work Packages and the dates offered to the customer, is
   merged.** The readings in its handoff and in the plan under "Step 11a as
   built" stay as built; he did not change them: withdrawn dates are in the
   customer's Activity as well as offered ones; a window shorter than the
   work's days is allowed with a warning; nothing is written on a job that is
   not ready, packages included.
2. **Step 11b, the confirmed schedule, starts:** the customer's confirmation
   of one window, the job shown as Scheduled, and rescheduling with a reason
   and its history. It is built as the plan and decision 144 (questions 5 to
   7) have it and stops for his review.

## 146. Step 11b is merged; step 11c starts (2026-10-14)

**Decided by Jacob,** in reply to step 11b's handoff: "Merge and continue."

1. **Step 11b, the confirmed schedule, is merged.** The readings in its
   handoff and in the plan under "Step 11b as built" stay as built; he did
   not change them: a reschedule records who agreed to the new dates; the
   salesperson is told only when the whole job is scheduled; confirmed dates
   cannot be taken away without new ones.
2. **Step 11c, Production > Schedule and "needs dates soon", starts.** It is
   built as the plan and decision 144 (questions 8 and 9) have it and stops
   for his review. It is the last step of slice 11.

## 147. Step 11c is merged and slice 11 is complete; a plan for subcontractors comes next (2026-10-14)

**Decided by Jacob,** in reply to step 11c's handoff, which recommended
subcontractors as next: "merge and continue".

1. **Step 11c, Production > Schedule and "needs dates soon", is merged, and
   slice 11 is complete.** The readings in its handoff and in the plan under
   "Step 11c as built" stay as built; he did not change them: confirmed parts
   of a split job show on the Schedule before the whole job is Scheduled;
   "needs dates soon" is a mark, and nobody is notified.
2. **Next is a proposed plan for subcontractors** (product-architecture.md,
   section 7), starting with the roster and onboarding, as the handoff said.
   It is written for his approval before anything is built.

## 148. Slice 12, subcontractors, is approved; step 12a starts (2026-10-14)

**Decided by Jacob,** after reading the ten questions and their
recommendations: "I like them all. Let's run."

1. **The plan is approved** in two steps
   ([slice-12-subcontractors-plan.md](slice-12-subcontractors-plan.md)), each
   stopping for his review. The ten answers are the recommendations:
   1. A subcontractor works at one or more Locations, chosen when they are
      added.
   2. One "where they stand" list: Prospect, Screened, Interview scheduled,
      Interviewed, Approved, Onboarding sent, Active, Benched, Offboarded, and
      Not hired. VIP is a separate mark. "Pending compliance" is worked out
      from the checklist, never set.
   3. Business name and contact person are required, with a phone or an
      email; crew size and services can come later; home base is a town and
      ZIP code, not a full address.
   4. The Production Manager or a manager benches, unbenches and offboards,
      with a reason every time, as for VIP.
   5. Someone not yet compliant can be Active, shown as "Pending compliance",
      until work can be given out.
   6. No document files in this slice: the days only.
   7. The New Mexico waiver certificate is an extra requirement on the
      Locations in New Mexico.
   8. "Expiring soon" is marked 30 days before; no email.
   9. Only Production and managers see subcontractors, through two new
      permissions.
   10. No message to subcontractors.
2. **Step 12a, the roster and recruiting, starts.** It stops for his review.

## 149. Step 12a is merged; step 12b starts (2026-10-14)

**Decided by Jacob,** in reply to step 12a's handoff, which asked whether to
merge it and start step 12b: "continue".

1. **Step 12a, the roster and recruiting, is merged,** with the approved
   slice 12 plan. The readings in its handoff and in the plan under "Step
   12a as built" stay as built; he did not change them: any standing can
   follow any other; the ordinary recruiting steps take an optional note; a
   service taken off Sales' list stays on a subcontractor who has it.
2. **Step 12b, compliance, starts.** It is built as the plan and decision
   148 (questions 5 to 8) have it and stops for his review. It is the last
   step of slice 12.

## 150. Step 12b is merged and slice 12 is complete; a plan for giving work comes next (2026-10-14)

**Decided by Jacob,** in reply to step 12b's handoff, which recommended a
plan for giving work to subcontractors and said that "continue" would mean
merging and writing it: "continue".

1. **Step 12b, compliance, is merged, and slice 12 is complete.** The
   readings in its handoff and in the plan under "Step 12b as built" stay as
   built; he did not change them: no Location has the New Mexico waiver
   until someone adds it; "Pending compliance" shows only for subcontractors
   on the roster; a correction is a new record.
2. **Next is a proposed plan for giving work to subcontractors**
   (product-architecture.md, 6.6 and 7.4 to 7.8), inside Backoffice and
   without a portal, written for his approval before anything is built.

## 151. Slice 13, giving work to a subcontractor, is approved; step 13a starts (2026-10-14)

**Decided by Jacob,** in reply to the proposed plan and its ten questions
with recommendations: "approved - continue".

1. **The plan is approved** in three steps
   ([slice-13-giving-work-plan.md](slice-13-giving-work-plan.md)), each
   stopping for his review, with the recommendation on all ten questions:
   1. A new permission, held by Production Managers, Location Managers,
      Leadership, the Owner and Finance, shows payouts. Sales and the
      Contact Center never see them.
   2. A payout changes freely until the work is awarded; after that, with a
      reason, and the subcontractor's acceptance is recorded again. Every
      amount is kept.
   3. Work is given only to Active, compliant subcontractors at the job's
      Location; a crew smaller than needed is a warning.
   4. The subcontractor picks one of the windows offered to the customer;
      the Production Manager then confirms with the customer; if the dates
      are already confirmed, the award is for them.
   5. Acceptance is recorded with who, how and the day.
   6. Taking back an award needs a reason and whose doing it was; only "the
      subcontractor withdrew" counts against them later.
   7. One company insurance-deduction rate, 10% to start, changed in
      Settings with the day it takes effect; Location rates when needed.
   8. The work order is a page that prints; "sent" is recorded; approved
      colors are needed first.
   9. The job's address is on the work order once awarded, never before.
   10. No message to subcontractors or customers.
2. **Step 13a, payout, starts.** It stops for his review.

## 152. Step 13a is merged; step 13b starts (2026-10-14)

**Decided by Jacob,** in reply to step 13a's handoff, which asked whether to
merge it and start step 13b: "continue".

1. **Step 13a, payout, is merged,** with the approved slice 13 plan. The
   readings in its handoff and in the plan under "Step 13a as built" stay as
   built; he did not change them: a reason is optional until work can be
   awarded; another Production Manager at the Location sees a payout but
   cannot change it.
2. **Step 13b, the award, starts.** It is built as the plan and decision 151
   (questions 2 to 6) have it and stops for his review.

## 153. Step 13b is merged; step 13c starts (2026-10-14)

**Decided by Jacob,** in reply to step 13b's handoff, which asked whether to
merge it and start step 13c: "continue".

1. **Step 13b, the award, is merged.** The readings in its handoff and in
   the plan under "Step 13b as built" stay as built; he did not change them:
   rescheduling keeps the award with the same subcontractor; a payout change
   keeps the work with them, marked until they accept again.
2. **Step 13c, the work order, starts.** It is built as the plan and
   decision 151 (questions 7 to 9) have it and stops for his review. It is
   the last step of slice 13.

## 154. Step 13c is merged and slice 13 is complete; a plan for the work and closeout comes next (2026-10-15)

**Decided by Jacob,** in reply to step 13c's handoff, which recommended a
plan for the work itself and closeout and said that "continue" would mean
merging and writing it: "continue".

1. **Step 13c, the work order, is merged, and slice 13 is complete.** The
   readings in its handoff and in the plan under "Step 13c as built" stay as
   built; he did not change them: one deduction per work order; the rate in
   force on the work's first day; a new rate cannot start in the past.
2. **Next is a proposed plan for the work itself and closeout**
   (product-architecture.md, 6.8, 7.9 and 7.10), written for his approval
   before anything is built.

## 155. Continue through the remaining slices overnight, without stopping to merge (2026-10-15)

**Decided by Jacob,** while the slice 14 plan was being written: "continue
all the way through the remaining slices - im going to sleep i expect this
to be ready to merge when im up. do not stop to merge betweeen each slice,
just continue through. we will fix issues in the morning."

How the implementation agent reads it, for Jacob to correct in the morning:

1. **Slice 14 is built as proposed,** with the recommendation on each of its
   ten questions taken as the answer
   ([slice-14-work-and-closeout-plan.md](slice-14-work-and-closeout-plan.md)).
   Any later slice is planned from the product architecture and built the
   same way, its recommendations taken as the answers and listed for his
   review.
2. **Nothing is merged into `main`, and nothing changes on staging,** until
   he says so. The work stays on one branch, each step its own commit,
   tested and pushed, with both GitHub jobs confirmed.
3. **Left alone overnight:** anything that needs his accounts or a paid
   service (document storage, QuickBooks), sends anything to a customer or
   subcontractor, or lets anyone outside Banana sign in.

## 156. File storage is Wasabi, not a DigitalOcean Space (2026-10-15)

**Decided by Jacob,** who already has a Wasabi subscription: "I have a
Wasabi subscription. Would that work instead of the Digital Ocean service?"
and, after hearing what it means, "let's get the bucket set up". He chose
two buckets over one shared bucket: "I'll make two buckets."

1. **Decision 33 stands, with Wasabi in place of a DigitalOcean Space.**
   Wasabi is S3-compatible, so Laravel's standard S3 driver applies.
2. **Jacob set it up himself,** adding only new things to his Wasabi
   account and changing nothing that was there:
   - two private buckets in `us-east-1`: `backoffice-staging` for staging
     and `banana-backoffice` for production;
   - versioning on; Object Lock, replication and logging off;
   - two account-level policies, `backoffice-staging-files` and
     `backoffice-production-files`, each allowing list, read, write and
     delete on its own bucket only;
   - two users with API access only, `backoffice-staging` and
     `backoffice-production`, each with its own policy and nothing else.
3. **The keys are in Jacob's password manager.** They are never pasted into
   a chat, a document or the repository. The staging keys go into Forge's
   environment by Jacob once the code that uses them is merged; the
   production keys wait for production.
4. **Nothing uses the storage yet.** The plan for using it is
   [slice-16-document-storage-plan.md](slice-16-document-storage-plan.md),
   proposed and not approved.

## 157. Slices 14 and 15 are merged; slice 16 is approved; step 16a starts (2026-10-15)

**Decided by Jacob,** in reply to the status of the overnight work and the
slice 16 plan: "looks good". Asked what it covered, he chose both "Merge
slices 14 and 15" and "Approve storage plan".

1. **Slices 14 and 15 are merged.** The decisions taken overnight under
   decision 155, and the readings in each plan's "as built" sections, stay
   as built; he did not change them.
2. **Slice 16, document storage, is approved** in three steps
   ([slice-16-document-storage-plan.md](slice-16-document-storage-plan.md)),
   each stopping for his review, with the recommendation on all ten
   questions. Among them: the package `league/flysystem-aws-s3-v3` may be
   added; the W-9 file is not stored; PDF, JPEG, PNG and HEIC up to 20 MB;
   no virus scanning for now; links last five minutes; removed files are
   purged after 30 days and their earlier versions after a further 30.
3. **Step 16a, the storage itself, starts.** It stops for his review.

## 158. Step 16a is merged; the bucket deletes earlier versions (2026-10-15)

**Decided by Jacob,** in reply to the step 16a report, which recommended
both: "merge and then tell me what to do".

1. **Step 16a is merged** as built
   ([slice-16-document-storage-plan.md](slice-16-document-storage-plan.md),
   "Step 16a as built").
2. **Earlier versions are deleted by the bucket, not the application.**
   This changes decision 157's answer to question 10 in how, not in what:
   a removed file is purged by the application after 30 days, and its
   earlier version by a lifecycle rule Jacob sets on each Backoffice bucket
   in Wasabi ("permanently delete noncurrent versions", 30 days). The
   application's key never gets permission over earlier versions, so it
   cannot destroy the backup.
3. **Next, by Jacob:** the staging key and the `FILES_*` settings in Forge,
   and the lifecycle rule on `backoffice-staging`. Then the restore drill is
   run on staging, with his approval, before step 16b stores a real file.
   Step 16b waits for his word.

## 159. Staging storage is ready; step 16b starts (2026-10-16)

**Decided by Jacob,** after the restore drill passed on staging: "Yes, I
did add the lifecycle rule to Wasabi. I think we're all good to go. Let me
know if we're not. Otherwise, continue."

1. **Staging's storage is set up:** the key and `FILES_*` settings are in
   Forge, the lifecycle rule (noncurrent versions deleted after 30 days) is
   on `backoffice-staging`, and the restore drill passed on 2026-10-15.
2. **Step 16b, compliance documents, starts**
   ([slice-16-document-storage-plan.md](slice-16-document-storage-plan.md)),
   with decision 157's answers: the W-9 file is not stored. It stops for
   his review.

## 160. Step 16b is merged; step 16c starts (2026-10-20)

**Decided by Jacob,** in reply to the step 16b report and the steps for
raising staging's upload limit: "continue", which in this project has meant
merge the step and go on (decisions 149, 150, 152 to 154).

1. **Step 16b, compliance documents, is merged** as built
   ([slice-16-document-storage-plan.md](slice-16-document-storage-plan.md),
   "Step 16b as built").
2. **Step 16c, photos of the work, starts.** It stops for his review.
3. **Staging's upload limit is still 2 MB** (read on 2026-10-20). Raising it
   to 20 MB is Jacob's, in Forge (the server's Runtime tab, PHP, max upload
   size): the agent's Forge key may only read, and was refused when Jacob
   asked it to make the change on 2026-10-16.

## 161. Step 16c is merged; slice 16 is complete (2026-10-21)

**Decided by Jacob,** after the step 16c report and the staging upload
limit: "continue", which in this project has meant merge the step and go on.

1. **Step 16c, photos of the work, is merged** as built
   ([slice-16-document-storage-plan.md](slice-16-document-storage-plan.md),
   "Step 16c as built"). Slice 16, document storage, is complete.
2. **Staging's upload limit is 20 MB,** raised by Jacob in Forge on
   2026-10-21 (decision 160, item 3). Raising it to 100 MB, so several
   large photos can be added at once, is recommended and his to do.
3. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 162. Slice 17, customer payments, is approved; step 17a starts (2026-10-22)

**Decided by Jacob,** in reply to the plan check after slice 16 and the
slice 17 plan: "Looks good, continue."

1. **Slice 17 is approved** in three steps
   ([slice-17-customer-payments-plan.md](slice-17-customer-payments-plan.md)),
   each stopping for his review, with the recommendation on all eight
   questions:
   - 17a, 17b, 17c, in that order;
   - invoice totals are recorded as QuickBooks shows them, with the invoice
     number; Backoffice suggests the deposit from the sold price before tax;
   - the Production Manager, a manager or Finance records invoices and
     payments; cash and check only with a receipt photo, and they count
     once Finance approves them (decision 133);
   - a deposit percent per Location, 50% by default; less, or none, only by
     a manager with a reason;
   - at day 7 the balance is marked late and "late fee applies"; the fee is
     added in QuickBooks, as part of the final invoice total;
   - Collections is Finance for now;
   - card and financing surcharges are part of the invoice total;
   - the deposit-paid call is a tick on the Project, due within 24 hours,
     with the Production Manager told by the bell.
2. **Step 17a, invoices and payments, starts.** It stops for his review.

## 163. Step 17a is merged; Finance approves cash and check from the bank (2026-10-22)

**Decided by Jacob,** in reply to the step 17a report, which asked whether
the person who recorded a cash or check payment should be barred from
approving it: "Correct. It gets approved by finance, the person who actually
has access to the bank account and can see that it actually came into the
bank account. Otherwise, go ahead and merge."

1. **Step 17a is merged** as built
   ([slice-17-customer-payments-plan.md](slice-17-customer-payments-plan.md),
   "Step 17a as built").
2. **What approving means:** Finance approves a cash or check payment once
   they see it arrived in the bank account, not only from the receipt. The
   approval asks exactly that.
3. **Someone other than who recorded it approves it,** as recommended; the
   Owner is the exception, as recommended and not changed by Jacob. Built in
   step 17b, which waits for his word.

## 164. Step 17b is merged; step 17c starts (2026-10-24)

**Decided by Jacob,** in reply to the step 17b report, which asked to merge
and whether the 24-hour call is the welcome call: "awesome - continue".

1. **Step 17b, the deposit, is merged** as built
   ([slice-17-customer-payments-plan.md](slice-17-customer-payments-plan.md),
   "Step 17b as built").
2. **The call within 24 hours of the deposit is the welcome call:** one
   call, one tick. Once the deposit is paid, the welcome call is due 24
   hours after it (or after the Production Manager got the job, if later).
   Jacob did not change the agent's reading, which stands.
3. **Step 17c, the final balance and who chases it, starts.** It stops for
   his review.

## 165. Step 17c is merged; slice 17 is complete (2026-10-24)

**Decided by Jacob,** in reply to the step 17c report: "continue", which in
this project has meant merge the step and go on.

1. **Step 17c is merged** as built
   ([slice-17-customer-payments-plan.md](slice-17-customer-payments-plan.md),
   "Step 17c as built"), with its two departures from the plan's wording:
   Receivables grouped by the collection timeline (days 7, 14, 30), and
   Receivables as Finance's page, managers seeing balances on each job and
   the Workspace. **Slice 17, customer payments, is complete.**
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 166. Slice 18, change orders, is approved; step 18a starts (2026-10-24)

**Decided by Jacob,** in reply to the plan check after slice 17 and the
slice 18 plan: "Follow your recommendations. Continue."

1. **Slice 18 is approved** in three steps
   ([slice-18-change-orders-plan.md](slice-18-change-orders-plan.md)), each
   stopping for his review, with the recommendation on all eight questions:
   - 18a, 18b, 18c, in that order;
   - a change order counts once the signed copy is attached, with who
     signed, how and the day;
   - only a manager lowers the price, with a reason;
   - the final invoice is suggested from the price sold plus every signed
     change order, less the deposit invoice, before tax;
   - change orders do not change the sale's Sales figures; they count
     toward the customer's lifetime value when that is built;
   - a change order records the working days it adds; dates move only
     through the existing reschedule or "More days";
   - every change of scope or payout once work is given out is a revision
     the subcontractor accepts, with the work order sent again;
   - the figure in 18c is "After subcontractor payouts", never "gross
     margin" until every cost is counted.
2. **Step 18a, customer change orders, starts.** It stops for his review.

## 167. Step 18a is merged; step 18b starts (2026-10-24)

**Decided by Jacob,** in reply to the step 18a report: "continue", which in
this project has meant merge the step and go on.

1. **Step 18a, customer change orders, is merged** as built
   ([slice-18-change-orders-plan.md](slice-18-change-orders-plan.md),
   "Step 18a as built").
2. **Step 18b, subcontractor work order revisions, starts.** It stops for
   his review.

## 168. Step 18b is merged; step 18c starts (2026-10-24)

**Decided by Jacob,** in reply to the step 18b report: "continue", which in
this project has meant merge the step and go on.

1. **Step 18b is merged** as built
   ([slice-18-change-orders-plan.md](slice-18-change-orders-plan.md),
   "Step 18b as built"), with its deviation: one acceptance by the
   subcontractor covers every revision made before it.
2. **Step 18c, what the job brings in after subcontractor payouts,
   starts.** It stops for his review.

## 169. Step 18c is merged; slice 18 is complete (2026-10-24)

**Decided by Jacob,** in reply to the step 18c report: "continue", which in
this project has meant merge the step and go on.

1. **Step 18c is merged** as built
   ([slice-18-change-orders-plan.md](slice-18-change-orders-plan.md),
   "Step 18c as built"). **Slice 18, change orders, is complete.**
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 170. Slice 19, job costing and the financial close, is approved and built straight through (2026-10-24)

**Decided by Jacob,** in reply to the plan check after slice 18 and the
slice 19 plan: "approved continue. go all the way through 19 without
stopping".

1. **Slice 19 is approved** in three steps
   ([slice-19-job-costing-plan.md](slice-19-job-costing-plan.md)), with the
   recommendation on all eight questions taken as the answer, as under
   decision 155:
   - 19a, 19b, 19c, in that order;
   - the kinds of cost: materials, equipment rental, permit, dump or
     disposal, W-2 labour, warranty or callback, other; subcontractor
     payouts from the Work Packages;
   - a cost can be recorded without a receipt, and is listed as missing one
     until it is attached;
   - the target gross margin is 55%, set per Location;
   - "Projected", "Provisional" and "Final" gross margin, each before
     allocations;
   - job costing is submitted once the customer has signed off;
   - accuracy strikes are counted automatically; the third in a rolling 90
     days tells the Location's managers and Leadership; nothing else
     happens automatically;
   - Finance closes a job once it is signed off, paid in full and its job
     costing approved, and can reopen it with a reason; Brand Ambassador
     obligations do not hold it.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 171. Slice 19 is merged; only materials and rentals need a purchase order (2026-10-24)

**Decided by Jacob,** in reply to the slice 19 report, which asked to merge
and to confirm one reading of decision 133: "sounds good. continue".

1. **Slice 19, job costing and the financial close, is merged** as built
   ([slice-19-job-costing-plan.md](slice-19-job-costing-plan.md), "Step 19a
   as built" to "Step 19c as built").
2. **Only materials and equipment rentals take a purchase order,** so only
   they are accuracy strikes for lacking one (decision 133, as read in
   "Step 19b as built").
3. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 172. Slice 20, variable compensation, is approved and built straight through (2026-10-24)

**Decided by Jacob,** in reply to the plan check after slice 19 and the
slice 20 plan: "approved continue. go all the way through 20 without
stopping".

1. **Slice 20 is approved** in three steps
   ([slice-20-compensation-plan.md](slice-20-compensation-plan.md)), with
   the recommendation on all eight questions taken as the answer, as under
   decisions 155 and 170:
   - 20a, 20b, 20c, in that order;
   - pay is on the final gross margin Finance approves, before allocations,
     until allocations are built;
   - the pay period is the calendar month;
   - each person sees their own pay; Finance and the Owner see everyone's,
     through a new permission, `compensation.manage`;
   - a cancelled job claws back an advance, in the next period, linked to
     the job;
   - the 2% and 6% plans earn the final commission only, with no advance;
   - the commission is for the salesperson recorded on the sale; a split is
     a manual adjustment;
   - the Production Bonus month is the month a job is financially closed,
     in the Location's time, for the job's Production Manager then.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 173. Slice 20's three open questions are answered; payroll IDs are added (2026-10-25)

**Decided by Jacob,** in reply to the slice 20 report.

1. **A month with no job closed does not hold the Production Bonus:** "if
   they produce no jobs that's their problem". The month before it is not
   paid, as built.
2. **An advance stands if a deposit payment is reversed afterwards:** the
   final commission or a clawback settles it, as built.
3. **Payroll IDs, now:** Finance or the Owner keeps each person's payroll
   ID on their pay page, one person to each, audited. Finance > Payroll
   shows it beside each person, or that it is missing, and the download
   gives it first on every line.

## 174. Slice 20 is merged (2026-10-25)

**Decided by Jacob,** in reply to the payroll ID report: "merge it and
continue".

1. **Slice 20, variable compensation, is merged** as built
   ([slice-20-compensation-plan.md](slice-20-compensation-plan.md), "Step 20a
   as built" to "Step 20c as built", with decision 173).
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 175. Slice 21, Brand Ambassador, is approved and built straight through (2026-10-25)

**Decided by Jacob,** in reply to the slice 21 plan: "q6: correct - anything
above floor is pure profit. 5: follow recommended. do the entire slice in
one go".

1. **Slice 21 is approved** in three steps
   ([slice-21-brand-ambassador-plan.md](slice-21-brand-ambassador-plan.md)),
   with the recommendation on all eight questions taken as the answer:
   - 21a, 21b, 21c, in that order;
   - the package is recorded with the sale; the salesperson corrects it
     until the handoff is complete, a manager afterwards, with why;
   - Custom is items from the list and a discount of up to 25%, with why,
     and the Location's managers are told;
   - the job's Production Manager or a manager there handles the
     obligations, and can say who physically did each;
   - the financial close waits until every obligation is handled
     (completed, partial, deferred or waived); a deferred one may stay open
     after the close;
   - **the budget comes from the floor price** for every job: (retail
     price + signed change orders) × 75% × (100% − the target margin).
     "Anything above floor is pure profit";
   - the largest discount, 25%, is kept on each job as sold;
   - the yard sign is one item: the day it went up, and a reminder when it
     is due to come down 30 days later.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 176. Slice 21 is merged (2026-10-25)

**Decided by Jacob,** in reply to the slice 21 report: "continue".

1. **Slice 21, Brand Ambassador, is merged** as built
   ([slice-21-brand-ambassador-plan.md](slice-21-brand-ambassador-plan.md),
   "Step 21a as built" to "Step 21c as built"), with the sale dialog
   starting on "No package".
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 177. Slice 22, Warranty, is approved and built straight through (2026-10-25)

**Decided by Jacob,** in reply to the slice 22 plan: "approved, follow
recommendations, do the entire slice in one go".

1. **Slice 22 is approved** in three steps
   ([slice-22-warranty-plan.md](slice-22-warranty-plan.md)), with the
   recommendation on all eight questions taken as the answer:
   - 22a, 22b, 22c, in that order;
   - anyone who can see a job opens a warranty case on it;
   - it belongs to the job's Production Manager while they are an active
     Production Manager at the Location; otherwise the Location's managers
     are told, and one of them gives it to a Production Manager or keeps it;
   - a manager approves the warranty budget, with why, before the visit is
     scheduled; $0 is allowed, and costs above it are shown in red;
   - warranty cost counts in the original job's lifetime gross margin, on
     the job and on Finance > Job Costing, and against that job's Production
     Manager's Production Bonus in the month it is recorded; sales
     commission does not change;
   - the visit shows on Production > Schedule on its day;
   - the case records which subcontractors did the original work, for
     their warranty-call rate later;
   - nothing is sent to the customer.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 178. Slice 22 is merged (2026-10-25)

**Decided by Jacob,** in reply to the slice 22 report: "continue".

1. **Slice 22, Warranty, is merged** as built
   ([slice-22-warranty-plan.md](slice-22-warranty-plan.md), "Step 22a as
   built" to "Step 22c as built").
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 179. Slice 23, Performance Boards, is approved and built straight through (2026-10-25)

**Decided by Jacob,** in reply to the slice 23 plan: "approved, follow
recommendations, do the entire slice in one go".

1. **Slice 23 is approved** in three steps
   ([slice-23-performance-boards-plan.md](slice-23-performance-boards-plan.md)),
   with the recommendation on all eight questions taken as the answer:
   - 23a, 23b, 23c, in that order;
   - "completed" means financially closed in the month, in the Location's
     time, at the final gross margin, as the Production Bonus counts;
   - a job is at risk when its work runs past its last day, it is over its
     budget, its final balance is past due, or it has an open warranty case;
   - Production and the Location's managers see each Production Manager's
     gross-margin dollars, margin and status (on track, at risk, below the
     floor), never the bonus amount;
   - job-costing timeliness is the days from the customer's signoff to
     submission, with signed-off jobs not submitted after 7 days listed;
   - cash collected is the payments that count, by the day received;
   - the leaderboard runs by calendar month, quarter and year in the
     company's time; a champion has the most sold revenue in a finished
     period, a tie shares it, and corrections count as on Sales >
     Performance;
   - everyone with Sales access sees the leaderboard, company-wide.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 180. Slice 23 is merged (2026-10-25)

**Decided by Jacob,** in reply to the slice 23 report: "continue".

1. **Slice 23, Performance Boards, is merged** as built
   ([slice-23-performance-boards-plan.md](slice-23-performance-boards-plan.md),
   "Step 23a as built" to "Step 23c as built"), with the leaderboard on its
   own page in the Sales menu.
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 181. Slice 24, Refunds, Credits and Write-offs, is approved and built straight through (2026-10-25)

**Decided by Jacob,** in reply to the slice 24 plan: "approved, follow
recommendations, do the entire slice in one go".

1. **Slice 24 is approved** in three steps
   ([slice-24-refunds-credits-plan.md](slice-24-refunds-credits-plan.md)),
   with the recommendation on all eight questions taken as the answer:
   - 24a, 24b, 24c, in that order;
   - Finance at the Location or a manager there approves credits and
     refunds, never whoever requested them;
   - a credit lowers what the customer owes and the job's revenue, so its
     budget, gross margin, commission and Production Bonus follow; it goes
     on the final invoice only;
   - a refund is never more than what was collected, is approved like a
     credit and recorded paid by Finance; it does not change revenue by
     itself;
   - a write-off is proposed by Finance once the balance is with
     Collections and approved by a Location manager, two different people;
   - bad debt stays below gross margin: the gross margin and the Production
     Bonus do not change; the job shows a lifetime figure after bad debt,
     and Finance > Performance shows the month's write-offs;
   - a write-off takes back the salesperson's plan rate on the written-off
     amount, in the open pay period, linked to the job;
   - requests wait on the job and on Finance > Receivables.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 182. Slice 24 is merged (2026-10-26)

**Decided by Jacob,** in reply to the slice 24 report: "continue".

1. **Slice 24, Refunds, Credits and Write-offs, is merged** as built
   ([slice-24-refunds-credits-plan.md](slice-24-refunds-credits-plan.md),
   "Steps 24a and 24b as built" and "Step 24c as built").
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 183. Slice 25 is approved and built straight through; ad-platform connections come last (2026-10-26)

**Decided by Jacob,** in reply to the slice 25 plan: "approved, follow
recommendations, do the entire slice in one go. also for the ad spend - lets
build the direct connections in last".

1. **Slice 25 is approved** in three steps
   ([slice-25-marketing-and-executive-boards-plan.md](slice-25-marketing-and-executive-boards-plan.md)),
   with the recommendation on all eight questions taken as the answer:
   - 25a, 25b, 25c, in that order;
   - spend is recorded against the Lead Source, by month and Location;
   - a new permission, `marketing.spend.manage`, for Owner, Leadership,
     Location Manager and Finance, records it; not the Contact Center;
   - leads count in the month received, appointments in the month issued,
     and sales and sold revenue in the month accepted, by the Lead's source,
     as Sales > Performance counts them;
   - return on spend is sold revenue ÷ spend, "$4.20 per $1";
   - each Location has a monthly sold-revenue target, effective from a
     month, set in Settings > Locations; the company's is their sum;
   - each Executive Board KPI has its own status: sold revenue on pace or
     behind its target so far, gross margin against the target margin, and
     late balances and jobs at risk as counts; no single health score;
   - Company Overview access sees the Executive Board.
2. **Direct connections to ad platforms** (Google, Meta and the like), which
   would bring spend in by themselves, **are built last,** after everything
   else in the plan. Until then spend is typed in.
3. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 184. Slice 25 is merged (2026-10-26)

**Decided by Jacob,** in reply to the slice 25 report: "continue".

1. **Slice 25, Marketing Spend, Marketing Performance and the Executive
   Board, is merged** as built
   ([slice-25-marketing-and-executive-boards-plan.md](slice-25-marketing-and-executive-boards-plan.md),
   "Step 25a as built" to "Step 25c as built"). Every Center now opens on a
   working board.
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 185. Slice 26, the Exception Engine and Needs Attention, is approved and built straight through (2026-10-26)

**Decided by Jacob,** in reply to the slice 26 plan: "approved, follow
recommendations, do the entire slice in one go".

1. **Slice 26 is approved** in three steps
   ([slice-26-needs-attention-plan.md](slice-26-needs-attention-plan.md)),
   with the recommendation on all eight questions taken as the answer:
   - 26a, 26b, 26c, in that order;
   - the twelve first rules, their owners and severities, as the plan's
     table has them;
   - exceptions are kept, swept every 15 minutes by the scheduler, and close
     by themselves when fixed;
   - each person sees their own, a manager every one at their Locations, the
     Owner and Leadership all of them, never one about a record the person
     may not open;
   - feedback is useful, not useful or dismiss, with an optional reason; a
     dismissed item leaves that person's list until it clears and comes
     back;
   - an Urgent item rings its owner's bell once; nothing is emailed or
     texted;
   - the morning briefing is on Home; no email;
   - no AI in this slice.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 186. Slice 26 is merged (2026-10-26)

**Decided by Jacob,** in reply to the slice 26 report: "continue".

1. **Slice 26, the Exception Engine and Needs Attention, is merged** as
   built ([slice-26-needs-attention-plan.md](slice-26-needs-attention-plan.md),
   "Step 26a as built" to "Step 26c as built"), including counting every
   standing appointment from today to four days out as one to confirm,
   until a confirmation call is recorded.
2. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 187. Slice 27 is approved and built straight through; QuickBooks will be connected (2026-10-26)

**Decided by Jacob,** in reply to the slice 27 plan: "We are going to
connect QuickBooks. In fact, we already have QuickBooks set up for the
location ... Yes, one owner per location, because that's going to be the
general manager. Other than that, approved and good to go. Go ahead and
complete the entire slice in one go."

1. **Slice 27 is approved** in three steps
   ([slice-27-leadership-scorecards-plan.md](slice-27-leadership-scorecards-plan.md)),
   with the recommendation on every question taken as the answer, and:
   - **question 3:** one owner per Location's scorecard, its general
     manager, chosen in Settings > Locations;
   - **question 2:** Net Profit % joins the scorecard once QuickBooks is
     connected. QuickBooks is already set up for the Location, and Jacob
     will connect it. The connection is its own slice, proposed after this
     one, because it needs Jacob to authorize Backoffice in QuickBooks
     himself; this slice builds the scorecard so a KPI can be added.
2. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 188. Slice 27 is merged (2026-10-26)

**Decided by Jacob,** in reply to the slice 27 report: "continue".

1. **Slice 27, Leadership Scorecards and TV Mode, is merged** as built
   ([slice-27-leadership-scorecards-plan.md](slice-27-leadership-scorecards-plan.md),
   "Step 27a as built" to "Step 27c as built"), including a scorecard's
   numbers being the month so far when it is submitted.
2. **Next:** connecting QuickBooks, proposed as its own slice (decision
   187), for his approval.

## 189. Slice 28 is approved; each Location has its own QuickBooks company (2026-10-26)

**Decided by Jacob,** in reply to the slice 28 plan: "banana's QB is 1
account for each location. each has a seperate login and payment setup and
everything. so 3 total accounts. and each new location will have an
account. continue".

1. **Slice 28 is approved** in three steps
   ([slice-28-quickbooks-plan.md](slice-28-quickbooks-plan.md)), with the
   recommendation taken as the answer on every question but the second.
2. **Question 2: one QuickBooks Online company per Location,** each with
   its own sign-in and payment setup; three today, and each new Location
   gets its own. Each Backoffice Location therefore connects to its own
   company, signed in with that company's login; one QuickBooks company
   cannot be connected to two Locations. The company's net profit adds up
   the Locations'.
3. **Question 4 follows the recommendation:** staging connects to Intuit
   sandbox companies with made-up numbers; Banana's real companies are
   connected only on production, once production is approved.
4. **Built without stopping between the steps,** on one branch, each step
   committed and checked on both GitHub jobs. Nothing is merged until
   Jacob reviews the slice.

## 190. Slice 28 is merged (2026-10-26)

**Decided by Jacob,** in reply to the slice 28 report, after creating the
Intuit app and putting its development keys into staging's settings
himself: "continue".

1. **Slice 28, the QuickBooks Connection and Net Profit, is merged** as
   built ([slice-28-quickbooks-plan.md](slice-28-quickbooks-plan.md),
   "Step 28a as built" to "Step 28c as built").
2. **One Intuit app serves every Location.** Each Location's company
   connects to it on its own, signed in with that company's login; a new
   Location needs no new app.
3. **Next:** the plan check after a slice, and a proposed next slice, for
   his approval.

## 191. Production readiness waits; slice 29 is Settings > Audit Log (2026-10-26)

**Decided by Jacob,** in reply to the proposed production-readiness slice:
"can we come back to this and start the next slice or whatever i wont be by
the computer".

1. **Production readiness waits until Jacob is back,** unchanged; it needs
   him for the server, the domain, payment and keys. Its plan becomes slice
   30 ([slice-30-production-readiness-plan.md](slice-30-production-readiness-plan.md)),
   still proposed and waiting for his answers.
2. **Slice 29 is Settings > Audit Log,** the alternative the plan check
   named, chosen by the implementation agent because it needs nothing from
   Jacob while he is away. It is built straight through with the
   recommendation on every question
   ([slice-29-audit-log-plan.md](slice-29-audit-log-plan.md)), committed
   and checked on both GitHub jobs step by step, and not merged until Jacob
   reviews it.

## 192. Slice 29 is merged (2026-10-26)

**Decided by Jacob,** in reply to the slice 29 report: "continue".

1. **Slice 29, Settings > Audit Log, is merged** as built
   ([slice-29-audit-log-plan.md](slice-29-audit-log-plan.md), "Step 29a as
   built" and "Step 29b as built"), with the recommendation taken on every
   question.
2. **Next:** slice 30, Production Readiness, still waits for his answers
   ([slice-30-production-readiness-plan.md](slice-30-production-readiness-plan.md)).

## 193. Slice 30 is approved, with the recommendation on every question (2026-10-27)

**Decided by Jacob,** in reply to the slice 30 plan: "recommended on all".

1. **Slice 30, Production Readiness, is approved** in three steps
   ([slice-30-production-readiness-plan.md](slice-30-production-readiness-plan.md)),
   each step built, checked and reported before the next starts. 30b and
   30c need Jacob for the server, payment, the domain, email and keys.
2. **The production address is `backoffice.bananapainting.com`,** a part
   of Banana's own domain (decision 22), as recommended. Jacob can still
   change it before 30b creates the server.
3. **Two-factor sign-in is required for Owner, Leadership and Finance**
   and offered to everyone else. Someone who holds one of these roles and
   has not set it up is sent to set it up before anything else.
4. **Owner impersonation stays as decision 46** on production.
5. **The production server is a second Forge server** on DigitalOcean, the
   size of staging, in the same region, created and paid for by Jacob.
6. **Backups:** the database every hour, kept 30 days, with MySQL's change
   log on so it can be put back to any minute; uploaded files copied every
   night to a separate private space, kept 30 days, besides the bucket's
   versioning (step 16a). This answers decision 157, question 8.
7. **QuickBooks on production:** Jacob answers Intuit's questionnaire for
   live keys, adds the production Redirect URI, and puts the keys into the
   production server's settings himself.

## 194. Step 30a is merged (2026-10-27)

**Decided by Jacob,** in reply to the step 30a report: "continue - is the
app fully built? why are we getting prod ready?"

1. **Step 30a is merged** as built
   ([slice-30-production-readiness-plan.md](slice-30-production-readiness-plan.md),
   "Step 30a as built"). Staging now requires two-factor sign-in for Owner,
   Leadership and Finance.
2. **Step 30b waits** for Jacob's answer to his question: what is still
   unbuilt, and whether production comes before more of it.

## 195. Production and features at once; Reports next (2026-10-27)

**Decided by Jacob,** told what is still Coming Soon and why production was
recommended: "both at once, start with reports. and walk me through setup in
a artifact guide - step by step with copy/paste".

1. **Step 30b goes ahead at Jacob's pace,** from a step-by-step guide with
   text to copy and paste, published to him as a private page. It holds no
   key or password; he enters each one where it is used.
2. **Production deploys only when Jacob presses Deploy** in Forge. Unlike
   staging, a push to `main` does not reach it on its own, so production
   deployment keeps needing his approval (collaboration.md).
3. **Features continue meanwhile, starting with Reports:** slice 31 (now 32, decision 196),
   proposed in [slice-32-reports-plan.md](slice-32-reports-plan.md), waits
   for his answers.
4. **How the guide carries out decision 193:** Wasabi's own replication
   copies each new file to a second bucket in another region within
   minutes, instead of a nightly copy, and never copies a deletion; the
   clean-up of removed files in the copy comes in 30c. The database's
   change log, which Forge switches off, is switched on from DigitalOcean's
   console, and `backoffice:production-check` confirms it.

## 196. Estimating comes first, rebuilt from PaintScout (2026-10-27)

**Decided by Jacob:** "for estimating - i want to run the gauntlet skill
inside of paintscout to recreate it exactly with some minor adjustments for
us. but the calculating functions need ot be exactly the same - the only
thing we are changing is the presentation for options." Asked how, he
chose: estimating before Reports; he signs in to PaintScout and the
implementation agent reads; he builds the test estimates himself.

1. **Estimating is the next slice, 31;** Reports becomes slice 32 and
   waits.
2. **The pricing must match PaintScout exactly.** Backoffice's estimate
   for the same inputs gives the same figures, to the cent. Only how
   options are presented to the customer changes.
3. **How it is learned:** Jacob signs in to PaintScout in the
   implementation agent's browser himself; the agent only reads settings,
   rates and estimates there, changes nothing, and copies no customer's
   details into Backoffice's repository or documents.
4. **How it is proved:** Jacob builds test estimates in PaintScout from a
   list the agent gives him, with fictitious customers, covering every kind
   of surface, item and option. Their PaintScout figures become automated
   tests that Backoffice must match to the cent. The work is driven by the
   gauntlet loop, against that bar.
5. **Next:** the agent studies PaintScout and proposes slice 31's plan,
   for his approval, before building.
6. **Production rates are managed in Backoffice too,** as in PaintScout
   (Jacob: "We also need to build in the ability to manage production
   rates, which paintscout has. so copy that as well.").
7. **PaintScout's settings are saved outside the repository.** With Jacob's
   OK, Banana Painting ABQ's settings (rates, products, templates, line
   items; no customers) were saved to `docs/reference/paintscout/`, which is
   never committed. The plan is
   [slice-31-estimating-plan.md](slice-31-estimating-plan.md).

## 197. Slice 31 is approved: options one after another, a default price book (2026-10-27)

**Decided by Jacob,** answering the slice 31 plan's six questions.

1. **Options are not all on one screen** ("we dont want hte homeowner
   seening tons of options, we want the sales person to guide them
   through"). They follow one another down the page, **the largest first**,
   and the salesperson scrolls through them with the homeowner. A row of
   quick buttons, easy to tap, jumps straight to any option. Each option
   is still a proposal of its own.
2. **Each Location has its own price book.** A new Location starts from the
   company's **default price book** and is customized from there. Banana's
   PaintScout settings become the default price book, and ABQ's and
   Farmington's start as copies of it.
3. **Owner and Leadership change rates;** Location Managers and
   salespeople see them but cannot change them (the recommendation).
4. **Rate changes are never retroactive.** An estimate keeps the rates it
   was priced with; a salesperson may choose to reprice an open estimate.
5. **Real prices stay out of the public repository** (the recommendation):
   they live only in Backoffice's database, and the match-to-the-cent check
   runs on this computer only.
6. **Farmington's PaintScout settings are the same as ABQ's,** so only
   ABQ's are saved.
7. **Built as collaboration.md sets out:** 31a first, reported before 31b
   starts.

## 198. The production address is app.bananapainting.com (2026-10-27)

**Decided by Jacob,** while setting up the production server: "can we make
the dns app.bananapainting.com instead?"

1. **Production is at `app.bananapainting.com`,** replacing
   `backoffice.bananapainting.com` (decision 193, question 2). Its DNS
   record is an `A` record named `app`, and QuickBooks' production
   addresses use it too.
2. **The setup guide is updated to match;** nothing else depended on the
   old name.

## 199. Step 31a is merged; Banana's prices are imported on staging (2026-10-27)

**Decided by Jacob,** in reply to the step 31a report: "continue, and yes
run the import on staging".

1. **Step 31a, Settings > Pricing Settings, is merged** as built
   ([slice-31-estimating-plan.md](slice-31-estimating-plan.md), "Step 31a
   as built").
2. **Staging's default price book is filled from Banana's saved PaintScout
   settings,** by `backoffice:pricing-import`, so the page can be tried
   there. Prices are not customer information; the file itself still never
   enters the repository.
3. **Next:** 31b, once Jacob's test estimates are built in PaintScout.

## 200. The imported prices were Corporate's; ABQ's replace them (2026-10-27)

**Found by the implementation agent** while starting the test estimates: the
settings saved from PaintScout (decision 196, point 7) were the Corporate
account's ("Banana Painting (Corporate)"), which PaintScout keeps in the
browser even while ABQ is shown, not ABQ's. ABQ's rate categories and rates
are different. **Decided by Jacob,** asked whether to export ABQ's own,
replace the imported prices, and rebuild the test estimates: "1: go ahead
2: thats fine 3: go ahead".

1. **ABQ's settings are exported** with PaintScout's own Export, saved
   outside the repository like the first file.
2. **The default price book is replaced** with ABQ's, on this computer and
   on staging. The import gains a replace option for this; a replaced
   default is recorded in the Audit Log like the first import.
3. **The test estimates are rewritten** with ABQ's rate names and built in
   PaintScout by the implementation agent, at Jacob's request, each with a
   made-up customer, saved and never sent. Built as six estimates
   (PaintScout #38 to #43) instead of seventeen, each holding several test
   areas whose figures PaintScout keeps separately, so the same parts of
   the calculation are covered.

## 201. Backoffice has public terms and privacy pages, for Intuit (2026-10-27)

**Asked by Jacob** while setting up QuickBooks's live keys (guide step 16):
Intuit asks every app for an end user license agreement and a privacy
policy, and Backoffice, being internal, had neither. Offered two short pages
in Backoffice or pages on bananapainting.com, he chose Backoffice's: "go
ahead".

1. **Two public pages,** `/legal/terms` and `/legal/privacy`, readable
   without signing in. In plain words: Backoffice is Banana Painting's
   internal software for its own staff; QuickBooks is only read, for profit
   and loss, and never written to; its keys are stored encrypted; nothing is
   sold or shared outside the services that run Backoffice.
2. **Built on a branch of its own,** outside step 31b, so it can reach
   production before the pricing engine.

## 202. The Settings button opens a page inside Settings (2026-10-27)

**Found by Jacob** on staging: from Locations, pressing Settings only reloaded
Locations, and the Settings pages' links never showed. Settings opened on
Locations, which the navigation plan places beside Settings in the Company
menu, not inside it. **Decided by Jacob:** "fix it".

1. **Settings opens on its first working page inside Settings** the person
   may open: Users and Access, Lead & Sales Lists, Contact Center, Pricing
   Settings, Integrations, Audit Log; Locations only as a last resort. An
   Owner lands on Users and Access, Leadership on Lead & Sales Lists, and
   someone who may only see prices on Pricing Settings, who before was
   turned away.
2. **Built on its own branch,** outside step 31b.
3. **Noted, not decided:** Jacob finds the row of Settings links hard to use
   and the insurance deduction out of place on Locations. A side menu for
   Settings, hiding pages not built yet, and moving the insurance deduction
   were proposed for him to decide.

## 203. Step 31b is merged; more PaintScout test estimates; staging's prices re-imported (2026-10-27)

**Decided by Jacob,** in reply to the step 31b report: "yes merge. yes you
may build as many estimates as you want. yes you can rerun on staging".

1. **Step 31b, the pricing engine, is merged** as built
   ([slice-31-estimating-plan.md](slice-31-estimating-plan.md), "Step 31b
   as built").
2. **The implementation agent builds as many PaintScout test estimates as
   it needs,** like the first six (decision 200): at ABQ, each with a
   made-up customer, saved and never sent, sold or saved to settings, kept
   outside the repository. The first is a city tax and two discounts, to
   settle how PaintScout rounds tax and combines discounts.
3. **Staging's default price book is imported again with `--replace`,** so
   it gains ABQ's discounts and tax rates.
4. **QuickBooks:** Intuit's questionnaire for live keys is submitted, after
   Connect, Disconnect and Connect again were tried on staging with an
   Intuit sandbox company.

## 204. Step 31c is approved: the estimate, with options as copies (2026-10-27)

**Decided by Jacob,** on the proposed plan for step 31c
([slice-31-estimating-plan.md](slice-31-estimating-plan.md), "Step 31c —
proposed plan"): "recommended on all, split is fine".

1. **Options are copies:** each option is its own set of areas and items,
   started by copying another and then changed.
2. **No optional extras inside an option;** an extra is an option of its own.
3. **Discounts and tax are chosen once for the estimate** and apply to every
   option.
4. **Only a manager changes the hourly rate on an estimate;** a salesperson
   does not.
5. **Nobody types over a surface's hours or price in 31c;** the price always
   comes from the rates.
6. **A pending option changed after it was presented** updates its
   proposal's price through the correction that exists today; a sold
   proposal never changes.
7. **Split in two:** 31c is the estimate; 31d is the presentation view and
   the proposals taken from the options presented.

## 205. Merge 31c; sample leads on staging; wider lists; "Estimate", not "Proposal" (2026-10-28)

**Decided by Jacob.**

1. **Step 31c merges** into `main` and deploys to staging: "Make the fixes,
   both of them, and then merge 31C."
2. **Staging gets made-up sample data:** sixty leads at its one Location in
   every stage, with two sample Sales Consultants to book them with, nobody
   able to sign in as them, and no email sent while it was made. Made up
   only; no real customer ever goes on staging.
3. **Long lists fit the window without scrolling sideways:** on the Leads
   list the Location column is hidden when one Location is shown, the status
   sits under the name, and the list uses the window's width. Other lists
   with the same problem get the same treatment. Layout only.
4. **Direction for 31d: one word, "Estimate".** Jacob: "A proposal is just a
   record of an estimate. Why wouldn't we just call it an estimate?" The
   proposed shape, to be planned in 31d and approved before it is built:
   the result (Pending, Sold with the option chosen, Lost) belongs to the
   estimate; the Proposals card folds into the Estimates card; the counting
   rules stay as they are, in the new words. Still open: whether a quick
   estimate (just a name and a price, priced outside the builder) remains.

## 206. Merge the wider lists; no quick estimate (2026-10-28)

**Decided by Jacob.**

1. **The wider lists merge** into `main` and deploy to staging: "yes merge".
2. **No quick estimate in 31d:** "drop the quick estimate". Every estimate is
   built in the estimate builder, priced from the rates; there is no way to
   record just a name and a price. This settles the open question in
   decision 205, point 4. What happens to quick proposals already recorded
   is part of the 31d plan.

## 207. Step 31d approved, with every recommendation (2026-10-28)

**Decided by Jacob:** "approved with your recommendations, build 31d". The
plan in docs/slice-31-estimating-plan.md, "Step 31d", is approved as
proposed:

1. **The homeowner sees, for each option:** its name, its description, the
   rooms and areas it covers by name, its written line items and its price;
   rate names are left out.
2. **Discounts:** the price after discounts, each discount listed under it
   as a saving, and "tax included" where tax applies.
3. **An estimate counts as presented** when it is ticked in the after-action
   report or marked presented again, never when the presentation view is
   opened.
4. **Proposals recorded by hand before 31d** are kept as they are, shown as
   "Recorded by hand".
5. **The code and the database keep the word "proposal"** for the record of
   a presented estimate; only what people see changes.
6. **Two steps:** 31d is the presentation view; 31e moves the results onto
   estimates and changes the word everywhere.

## 208. Merge 31d (2026-10-28)

**Decided by Jacob:** "yes merge 31d". Step 31d, the presentation, merges
into `main` and deploys to staging. Listing the rates' customer wording
under each room was offered and is still open; until Jacob asks for it, the
presentation shows rooms by name only (decision 207, question 1).

## 209. Merge 31e (2026-10-28)

**Decided by Jacob:** "yes merge 31e". Step 31e, estimates taking over from
proposals, merges into `main` and deploys to staging, as built
([slice-31-estimating-plan.md](slice-31-estimating-plan.md), "Step 31e as
built"): what was presented is ticked from the Lead's estimates, sold for the
option chosen; one Estimates card replaces the Proposals card; "Estimate"
wherever people read "proposal". An estimate presented is for the Lead's own
property, moved with "Change" on the card when the customer has several.
Slice 31 is complete.

## 210. The agreement is next; PaintScout's test estimates archived (2026-10-29)

**Decided by Jacob,** on the plan check after slice 31: "delete test
estimates. 1: your recc 2: yes take from paintscout 3: i think it gets sent
to them once they sign. so yes we'll need email but we can set that up
later. not necessary right now".

1. **The customer signs the agreement on the tablet,** with a finger, in
   Backoffice.
2. **Its wording is ABQ's "2026 CONTRACT" from PaintScout,** imported from
   the saved settings file, kept outside the repository.
3. **The customer is emailed a copy once they sign, later:** email to
   customers is set up afterwards, not in this slice.
4. **The eight PaintScout test estimates (#38 to #43, #45, #46) are
   archived** in ABQ by the implementation agent. PaintScout offers Archive,
   which can be undone, or Delete; Archive was used. Their eight test
   contacts ("Backoffice Test 01" to "08") can only be deleted, which cannot
   be undone, so they are left for Jacob.
5. **Slice 33, the agreement, is proposed**
   ([slice-33-agreement-plan.md](slice-33-agreement-plan.md)) and waits for
   Jacob's approval and his answers to its five questions.

## 211. Slice 33 is approved, with every recommendation, built straight through (2026-10-29)

**Decided by Jacob:** "recommended on all, start 33a and do all slices in
one go". Slice 33 ([slice-33-agreement-plan.md](slice-33-agreement-plan.md))
is approved as proposed, and its two steps are built one after the other
without stopping between them, each tested, reviewed and merged to staging
under the standing authorization before the next starts:

1. **Signing at the appointment** marks the estimate presented at that
   appointment and Sold; the after-action report then shows it already sold.
   It is offered only at the salesperson's appointment for that Lead that has
   already started that day.
2. **"Sold" can still be pressed without a signature;** the Lead and the
   Project then show "Not signed in Backoffice".
3. **One wording for the company,** in versions.
4. **Nothing is collected at signing:** the agreement shows the deposit due
   from the Location's policy, recorded on the Project as today.
5. **An agreement signed by mistake** is kept and marked void with the
   reason when a manager corrects the sale.

Built and merged under this decision: 33a on 2026-10-29, with ABQ's wording
imported on staging (version 1, 62 sections), and 33b on 2026-10-30
([slice-33-agreement-plan.md](slice-33-agreement-plan.md), "as built"). One
deviation: the signature is kept as the lines drawn, in the database, not as
an image file.

## 212. Slice 34, the Sales Workspace, is approved with every recommendation, built straight through (2026-10-30)

**Decided by Jacob,** on the plan check after slice 33: "recommended on all,
start 34a and do both in one go". Slice 34
([slice-34-sales-workspace-plan.md](slice-34-sales-workspace-plan.md)) is
approved, and its two steps are built one after the other, each tested,
reviewed and merged to staging under the standing authorization before the
next starts:

1. **The Workspace shows today first, then the next seven days.**
2. **Discovery (WNBET) is five short written answers, optional;** nothing
   blocks presenting or signing.
3. **The handoff starts filled in** from the option signed for and from
   discovery, still checked and saved by the salesperson.
4. **Sales > Commissions opens "My pay".**

Built and merged under this decision on 2026-10-30: 34a and 34b
([slice-34-sales-workspace-plan.md](slice-34-sales-workspace-plan.md), "as
built"), with no deviation from the plan.

## 213. Slice 35, the rest of Pricing Settings, is approved with every recommendation, built straight through (2026-10-30)

**Decided by Jacob,** on the plan check after slice 34: "recommended on all,
start 35a and do both in one go". Slice 35
([slice-35-pricing-settings-plan.md](slice-35-pricing-settings-plan.md)) is
approved, and its two steps are built one after the other, each tested,
reviewed and merged to staging under the standing authorization before the
next starts:

1. **Retired, never deleted.** A retired discount, tax rate or template
   stops being offered to new estimates; the estimates that used it keep it.
2. **Who changes them:** whoever may change production rates
   (`settings.pricing.manage`).
3. **Every change in the Audit Log,** from what to what, as rates are.
4. **Both steps built straight through.**

Built and merged under this decision on 2026-10-30: 35a and 35b
([slice-35-pricing-settings-plan.md](slice-35-pricing-settings-plan.md), "as
built"), with no deviation from the plan.

## 214. Slice 36, the customer's copy of the agreement, is approved with every recommendation (2026-10-30)

**Decided by Jacob,** on the plan check after slice 35: "recommended on all,
start 36a". Slice 36
([slice-36-agreement-copy-plan.md](slice-36-agreement-copy-plan.md)) is
approved, and step 36a is built, tested, reviewed and merged to staging
under the standing authorization:

1. **A sending address of its own for customer email,** a subdomain apart
   from the staff email's `mail.bananapainting.com`, as decision 22 says.
   Jacob sets it up in Resend from a guide; until it is verified and
   switched on, nothing is sent to customers.
2. **From the Location, replies to the salesperson:** "Banana Painting" and
   the Location's name, with replies reaching the salesperson who presented
   the agreement.
3. **The copy is the email itself,** not an attached PDF and not a link.
4. **Staging never emails a customer address:** only the production server,
   once set to, emails customer addresses; any other goes only to Banana's
   own addresses.

Built and merged under this decision on 2026-10-30: 36a
([slice-36-agreement-copy-plan.md](slice-36-agreement-copy-plan.md), "as
built"). One correction while building, within the plan: the staging check
found staging runs as "production", so who may be emailed is a setting
(`MAIL_CUSTOMERS_TO_ANYONE`, production only), not the server's name.
Customer email stays off until Jacob sets up its sending domain.

## 215. Step 30c goes ahead; the repository stays public; no real Locations yet (2026-10-31)

**Decided by Jacob,** in reply to the 30c plan: "Let's fix all of those
except for number 3. We're not going to take it back to private. Everything
else is a go", and "Not trying to take this fully live yet."

1. **The repository stays public.** This settles decision 140's open
   question: the checks keep running without a monthly limit, and the rules
   for what may never be committed stay as they are. Pay, commission and
   margin rules and the security notes stay readable by anyone.
2. **Fixed now:** staging's backups; the clean-up of the file copy; the
   Location's time on a signed agreement; the production check; the
   dependency warnings (`vite-plus` to 1.4.0, approved as a dependency
   change).
3. **The agent may read production in Forge,** changing nothing: its backups,
   deployments and the production check. Server `backoffice-production`
   only. Changes there stay Jacob's. One exception, at his request on
   2026-10-31: the agent set production's backup retention to 720 through
   the Forge API.
4. **Recovery is also proved on production,** while it holds nothing.
5. **No real Locations, staff or customers go in yet.** First use (30c-5)
   waits until the app has been walked through, noted and polished: "there
   are going to be a lot of notes we have and polishes we want to make".
6. **The walk-through uses an example Location.** Where is settled by what
   is there: staging's Test Location, which already has sample leads and a
   QuickBooks sandbox company. Production gets a test Location only if
   something can be proved nowhere else, because its records can never be
   deleted and one QuickBooks company cannot serve two Locations.

## 216. Staging's backups are dropped; recovery is proved on production alone (2026-11-01)

**Decided by Jacob:** "drop staging backups", once it was clear they were
needed only to rehearse a restore.

1. **Staging holds only sample data,** which can be rebuilt, so it does not
   need backups. This replaces staging's part of decision 23's backup plan.
2. **The backup is paused, not deleted:** Forge will not accept a date that
   never comes, so it runs only on 29 February, next in 2028. Deleting it
   could remove the last good backups, so it stays.
3. **The staging drill is dropped.** Recovery is proved once, on production,
   while it is empty (decision 215, point 4). This must happen before any
   real data goes in: after that, a mistake there would matter.
4. **Why they stopped, as far as it is known:** the old storage provider's
   key was refused ("Access Denied", in Forge's log for 2026-10-30). Staging
   was moved to a provider of its own, whose key was also refused, for a
   reason not found. It is left in place, unused.

## 217. First use goes ahead before the restore drill (2026-11-04)

**Decided by Jacob:** "Can we skip recovery and do that a little bit later?
I'd rather go ahead and get at least the production up and going."

1. **The drill (30c-4) waits; first use (30c-5) goes ahead now:** production
   set up, tried out, then people loaded in. This replaces decision 216,
   point 3 (the drill before any real data), and decision 215, point 5
   (first use after the walk-through and polish).
2. **What stays true meanwhile:** production's hourly backups run and
   succeed (81 kept on 2026-11-02, all successful), and the change log is
   on. What is not yet proved is putting a backup back.
3. **Once real data is in, the drill cannot run as written,** because
   Forge's Restore writes over the live database. It will need a plan of
   its own, such as restoring a backup onto a temporary server.
4. **Production was deployed on 2026-11-03** (`830d476`) at his request.
   The production check said "not ready" for the ten expected things only:
   the copy's clean-up, customer email, QuickBooks's live keys, and the
   seven first-use items.

## 218. The day's appointments live in Reports (2026-11-09)

**Decided by Jacob,** of a view showing how many appointments were set
today, how many ran and how they went: "This should live in the 'reports'
tab. not be a new page."

1. **It is a report in Reports,** not a page of its own, so it joins slice 32
   ([slice-32-reports-plan.md](slice-32-reports-plan.md), "Added
   2026-11-09"). Proposed there as the first report, in Sales > Reports.
2. **Slice 32's questions 1 to 4, and the new 5 to 8, wait for his
   answers** before anything is built.

## 219. Reports: the recommendations, and appointments show the customer (2026-11-09)

**Decided by Jacob:** "go with your recommendations - appointments can hold
some cx details - its not a privacy thing - more of a thing where we would
like to know some details for the appointment - is it interior? exterior?
etc."

1. **Slice 32's questions 1 to 8 as recommended:** the day's appointments
   first, as step 32a; then the rest of Sales Reports, Marketing and Finance.
   Reports seen by Owner and Leadership everywhere and a Location Manager for
   their own Location, through one new permission, `reports.view`. Ranges
   Today (the default), Yesterday, This month, Last month, This quarter, Year
   to date, Last 12 months or any two days, each Location's own days. The
   report lives in Sales > Reports. "Set" is booked in the range, for any
   day; a re-booking counts each time and is marked.
2. **Question 4 changes:** the list of appointments behind each count shows
   the customer, the address, the work (the Lead's services, such as
   Interior Painting) and its size, each linking to the Lead.
3. **Downloads stay counts and staff names,** so question 4's reasoning still
   holds for them: no extra permission and no Audit Log entry. The list with
   the customer is seen on the page, not downloaded.
4. **Decided while building:** This month and This quarter cover the whole
   month or quarter, as Sales > Performance does, so appointments still to
   come in it are counted; Year to date and Last 12 months end today.

## 220. Setting up a Location: approved as recommended (2026-11-10)

**Decided by Jacob,** of the slice 37 plan: "Looks good."

1. **All five recommendations:** a checklist in order, not a locked wizard;
   a new Location stays switched off until its required steps are done; the
   PaintScout imports by upload in Settings, for Owner and Leadership,
   recorded in the Audit Log; the first Owner by an emailed link; and 37a
   first, on its own ([slice-37-location-setup-plan.md](slice-37-location-setup-plan.md)).
2. **Decided while building 37a:** prices are imported once from the upload;
   replacing them stays a command (`--replace`), since it removes everything
   in the default price book. Run again for an Owner whose link was never
   used, the command sends a fresh link instead of refusing.
3. **Email checked the same day,** read-only on production: Resend shows
   `mail.bananapainting.com` verified, production's key works, its two
   emails so far were delivered, and nothing waits or failed. Mail is sent
   at once, so no queue worker is needed.

## 221. Two-factor sign-in is not required on production (2026-11-10)

**Decided by Jacob:** "I don't want to set up two-factor. I think it's super
annoying." Offered a passkey or remembering the device instead, he switched
it off.

1. **Production has `AUTH_REQUIRE_TWO_FACTOR=false`,** set by Jacob in
   Forge and confirmed read-only the same day. Owner, Leadership and Finance
   now sign in with a password alone; anyone may still set up two-factor on
   Settings > Security. This reverses decision 193, question 3, for
   production; the code and its tests are unchanged, and staging keeps its
   own setting.
2. **What it risks, as told to Jacob:** an Owner account sees and changes
   everything, so its password alone guards customers, money, pay and the
   QuickBooks connection.
3. **The production check keeps listing it as not done,** as a reminder;
   setting the variable to true, or removing it, turns it back on.

## 222. The buildout is finished before first use, straight through (2026-11-10)

**Decided by Jacob:** "Yes, build all of them straight through. Make sure
we're sticking to our plan document that we put a bunch of time and effort
into."

1. **Built straight through, in order, each tested, checked on GitHub and
   merged to staging, with one report at the end:** 37b, the Location
   checklist (decision 220); 32b, the rest of Sales > Reports; 32c,
   Marketing > Reports; 32d, Finance > Reports (slice 32, decision 219);
   then Settings' side menu, hiding pages not built yet (decision 202,
   point 3). Where the insurance deduction moves stays his to decide.
2. **Each is held to [product-architecture.md](product-architecture.md)**
   (5.9, 4.6, 9.7, 21) and to its slice plan; a figure is counted as its
   Performance board counts it.
3. **Not in this run,** each needing its own plan and something from Jacob:
   the Inbox, Campaigns and the ad platform connections, Color Studio, and
   Production and Company Reports. First use, including ABQ's PaintScout
   file, waits until the run is done.
4. **Decided while building 37b:** a new Location is added switched off and
   opens on its checklist; people may be given access there before it
   opens, covering nothing until it is switched on; switching on is
   recorded in the Audit Log. A Location deactivated after it operated
   still refuses new access ([slice-37-location-setup-plan.md](slice-37-location-setup-plan.md), "Step 37b as built").
5. **Decided while building 32b:** the Sales figures are a second tab of
   Sales > Reports, beside Appointments, This month by default. Lost
   reasons are read from the Leads Sales marked lost in the range, one each;
   objections from the estimates whose objection was recorded in it. Every
   report shares one frame of days, Location and downloads
   ([slice-32-reports-plan.md](slice-32-reports-plan.md), "Step 32b as built").
6. **Decided while building 32c:** Marketing > Reports is grouped by Lead
   Source or Marketing Source; spend is entered by month, so a range holding
   part of a month counts that share of its spend, by its days; speed to
   lead runs from the lead received to its first call out
   ([slice-32-reports-plan.md](slice-32-reports-plan.md), "Step 32c as built").
7. **Decided while building 32d:** Finance > Reports is for the Owner and
   the Finance role, which now holds `reports.view`; each Center's reports
   need that Center's own access too (decision 219, question 2), so Finance
   sees no Sales or Marketing report and Leadership and Location Managers
   no Finance one. Its days are the company's; profit and loss is
   QuickBooks' for whole months; AR aging and pay owed are as they stand
   today ([slice-32-reports-plan.md](slice-32-reports-plan.md), "Step 32d as built").
8. **Settings' side menu, as built:** Settings' pages are a menu beside
   the page instead of a row above it, listing only the pages built that
   the person may open; Company, Service Areas, Services and Products and
   Templates are no longer shown until they are built. On a phone the menu
   is a row that scrolls. Every other Center keeps its row. Where the
   insurance deduction moves is still Jacob's to decide.

## 223. Customer email and QuickBooks's live keys are set up on production (2026-11-11)

**Asked by Jacob:** "Can you pull up Chrome and do most of this for me?"

1. **Customer email:** the implementation agent added `email.bananapainting.com`
   in Resend and its three DNS records at Namecheap (DKIM and two sending
   records, new entries only); Resend verified it. Jacob created its own
   sending-only API key and put it, with the customer-email settings, into
   production's environment in Forge.
2. **QuickBooks:** Intuit shows the app in production, with live keys. The
   implementation agent added the production Redirect URI
   (`https://app.bananapainting.com/settings/integrations/quickbooks/callback`);
   Jacob put the live keys into production's environment.
3. **Confirmed** by the production check the same day: customer email and
   QuickBooks's live keys are ready. Each Location's QuickBooks company is
   connected in Settings > Integrations once the Location exists.

## 224. Subcontractor Insurance gets its own Settings page; loose ends before first use (2026-11-11)

**Decided by Jacob:** "Yeah, give it its own settings menu. Subcontractor
insurance belongs in settings, absolutely. Are there any other random loose
ends that I'm going to find as I build this thing that we can just
proactively take care of?"

1. **Settings > Subcontractor Insurance** holds the company's insurance
   deduction (step 13c), moved off Company > Locations, where it sat beside
   Add location. It is one rate for every Location; whoever manages
   Locations changes it, as before; it sits between Pricing Settings and
   Integrations. This settles decision 202, point 3.
2. **Loose ends taken care of on the same branch,** found by walking the
   first-use path (Add location, its checklist, people, Integrations,
   Payroll) as the Owner:
   - **A new Location's time zone is chosen when it is added.** It used to
     start as Eastern and the checklist counted it done; Four Corners or
     Albuquerque left on Eastern would call and date agreements in the wrong
     time. The audit entry records it.
   - **Integrations lists a Location being set up,** marked so, so its
     QuickBooks company can be connected before it is switched on, as its
     checklist suggests. A deactivated one stays off the list.
   - **"Settings > Locations" now reads "Company > Locations"** on the
     checklist and in the production check, where the page actually is.
   - **The top bar fits a phone** (decision 202's open item): on a phone
     the Center's name drops "Center" and is shortened if it must be, the
     Location menu is its pin, the notice count sits on the bell. Hidden
     screen-reader labels in the menu rows and tables no longer stretch the
     page sideways. A computer's screen is unchanged.
3. **Raised, not changed:** a new Location prices with the default price
   book (ABQ's PaintScout prices) until "Customize for this Location" in
   Pricing Settings; the production check keeps listing two-factor (decision
   221) and the copy's clean-up key (30c-2) as not done.

## 225. Decision 224 is on production; Four Corners prices as Albuquerque does (2026-11-11)

**Decided by Jacob:** "Yes, Four Corners is going to use Albuquerque prices,
but I want to create the location. Go ahead and deploy to production. I will
create the location."

1. **Production deployed** at 386bbbb the same day, with decision 224.
2. **Four Corners uses the default price book,** ABQ's PaintScout prices; it
   is not customized. Jacob adds Four Corners himself.

## 226. A Location's people, pay plans, scorecard and QuickBooks are done on its checklist (2026-11-12)

**Decided by Jacob:** "In the setup screen, allow me to add all the people
and do all the things directly within that setup screen."

1. **Its people** are invited, or given a role there if already in
   Backoffice, on the checklist; inviting gives the role in the same step.
2. **Its salespeople's first pay plans,** **its scorecard owner and
   targets,** and **connecting its QuickBooks company** are done there too,
   through the same actions, permissions and Audit Log entries as their own
   pages.
3. **Prices, tax rates and subcontractors keep their own pages:** pricing is
   a whole page of its own, and subcontractors can only be added once the
   Location is switched on.

Details: [slice-37-location-setup-plan.md](slice-37-location-setup-plan.md),
"More done on the checklist".

## 227. Decision 226 is on production; tax comes from QuickBooks, planned as slice 38 (2026-11-12)

**Decided by Jacob:** "A different tax rate doesn't mean we have different
pricing. The tax rate should come from QuickBooks." Then, "we don't know the
gross receipts tax per town. QuickBooks knows that," and "Yes, do both, and
deploy 226 to production."

1. **Production deployed** at c5e63a7 the same day, with decision 226.
2. **A different tax rate is not a different price book.** Four Corners
   keeps the default prices (decision 225).
3. **Tax should come from QuickBooks.** Slice 38 is planned to do that
   ([slice-38-quickbooks-tax-plan.md](slice-38-quickbooks-tax-plan.md));
   not approved or built.
4. **Until then,** Four Corners' towns are added to the estimate's tax list
   by Jacob, from the New Mexico Taxation and Revenue Department's rate
   schedule for July 1, 2026 to June 30, 2027.

## 228. Banana's QuickBooks companies use automated sales tax (2026-11-12)

**Told by Jacob:** "Yes, we use QuickBooks automated gross receipts tax
lookups." He expected Backoffice to make invoices in QuickBooks already.

1. **Slice 38, question 1, is answered:** yes.
2. **Making invoices in QuickBooks from Backoffice is the agreed design**
   (decision 133) **but not yet built:** slice 17 records each invoice's
   number and total as typed in, and slice 28 only reads. Slice 38, step
   38b, is that piece.

## 229. Estimates, tax and payment go through QuickBooks (2026-11-12)

**Decided by Jacob:** "We will create the pricing using the app and it will
work with QuickBooks to give us the gross receipts tax. Then the person
approves, and then they pay the invoice on QuickBooks. [...] Once we create
the pricing, it shoots it over to QuickBooks, and it creates an estimate. It
grabs the gross receipts tax, brings it back, and fills that in on our
system. [...] Once that one is chosen, the other estimates are deleted,
archived, or voided. We finalize and send that estimate and collect the
balance towards that estimate through QuickBooks."

1. **Each priced option becomes a QuickBooks estimate,** and its gross
   receipts tax comes back from QuickBooks into Backoffice.
2. **The deposit is collected on the QuickBooks estimate,** so it carries
   no tax; the gross receipts tax is all on the final balance.
3. **The options not chosen are removed in QuickBooks;** the chosen one is
   finalized and sent, and the customer pays through QuickBooks.
4. **Slice 38 is rewritten around this flow**
   ([slice-38-quickbooks-tax-plan.md](slice-38-quickbooks-tax-plan.md));
   still to be approved, after Jacob's answers to its questions.

## 230. Slice 38 is approved with every recommendation; payments taken elsewhere go to QuickBooks too (2026-11-12)

**Decided by Jacob:** "Yeah, all of your questions, all of your stuff, look
good and sound good. [...] We don't always take payment through QuickBooks
payments. Sometimes we'll use Square. Sometimes we use financing [...] I
just want to make sure we also have the ability to do that in Backoffice,
where we can mark it as paid and we can even put in how it got paid, how
much it was paid, and all that kind of stuff. QuickBooks still takes that
all in. Feel free to get started on that."

1. **Slice 38 is approved,** every question answered with its
   recommendation: customers matched by email in QuickBooks or added; tax
   fetched when an option is saved and again before signing; a lost lead's
   QuickBooks estimates marked rejected; the signature stays in Backoffice;
   connecting QuickBooks becomes a ✱ step on a Location's checklist.
2. **Payments taken another way** (Square, financing, check, cash) are
   recorded in Backoffice, with how, how much, the day and the reference,
   and sent to QuickBooks as payments received (step 38d).
3. **38a, the test, starts now.** Anything QuickBooks does not allow from
   outside comes back to Jacob before 38b is built.

## 231. Slice 38: the tax is proved in Albuquerque's QuickBooks; deposits both ways (2026-11-12)

**Decided by Jacob,** on the 38a results: "1. A. Yes, I'm okay with that.
2. B. Why do I have to do that? Can't we just use our existing one? 3. A.
Cool, sounds good. I don't know how it works. You tell me. 4. B. Yeah, we'd
have to manually say that this much was paid from this method."

1. **The tax is proved with one test estimate in Albuquerque's real
   QuickBooks** at a real New Mexico address, read back and deleted straight
   after. No new Intuit test company is needed. It waits for Albuquerque's
   QuickBooks company to be connected on production.
2. **Deposits are taken both ways:** paid at signing and recorded in
   Backoffice, with how and how much, and sent to QuickBooks as the
   customer's credit; or requested online on the QuickBooks estimate by
   someone in QuickBooks, and read back. *The second is replaced by decision
   232.*

## 232. Backoffice drives QuickBooks; nobody signs in to QuickBooks for a sale (2026-11-13)

**Decided by Jacob:** "Can our app not send the thing itself by connecting
to QuickBooks? In our app, we can put in a 50% deposit, and it just tells
QuickBooks to go ahead and do all those things. I don't want our sales rep
to have to log into QuickBooks at all. I want our app to power this, and
QuickBooks is basically the backend."

1. **The deposit is a deposit invoice made by Backoffice,** on a non-taxable
   "Customer deposit" item posting to a "Customer Deposits" liability
   account, payable online and emailed by QuickBooks at Backoffice's request.
   Requesting the deposit on QuickBooks' own estimate screen, which outside
   software cannot do, is not used.
2. **The final invoice** taxes the work in full and takes the deposit off.
3. **Tried on Intuit's test company** (slice 38, "38a results"); to be
   confirmed with Banana's accountant before production.

## 233. The first walkthrough on production: notes sorted, the access error fixed (2026-11-23)

**From Jacob:** his notes from the first walkthrough of the production app.

1. **Fixed:** granting access failed with "The location field is required"
   when the Location wanted was the one the box already showed.
2. **Everything else is sorted** in
   [walkthrough-2026-11-23.md](walkthrough-2026-11-23.md): what slice 38
   already covers, and new work proposed as slices 39 to 45. None of it is
   approved until Jacob answers its questions.
3. **Added to slice 38:** a salesperson may change an estimate's deposit to
   another percent or a flat amount.

## 234. Slices 38 to 41 are built back to back; the tax check passed in Four Corners' QuickBooks (2026-11-23)

**Decided by Jacob:** business email is Google; only Four Corners'
QuickBooks is connected so far; "can we do multiple slices at once?"; then,
to the tax check on Four Corners instead of Albuquerque, the batch, the
production deploy and the reschedule notice: "1: yes [...] everything else
is yes".

1. **Slices 38, 39, 40 and 41 are built back to back,** each tested, checked
   on both GitHub jobs and merged to staging, with a report as each lands;
   their questions are asked together before each starts. Production
   deploys only on Jacob's word.
2. **The tax check ran in Four Corners' real QuickBooks:** one $1,000 test
   estimate at a Farmington address came back with $81.88 of tax, 8.1875%,
   the state's published Farmington rate, in three parts (state, county,
   city). The estimate was deleted and the "Backoffice Tax Test" customer
   made inactive. Slice 38a is complete.
3. **Production deployed** at 62df64e, with the access fix (decision 233).
4. **The reschedule notice names the customer and the address inside the
   app only;** the email still leaves them out.
5. **Calendars are Google's** (slice 43).

## 235. Answers for slices 39 to 41 (2026-11-23)

**Decided by Jacob:** "1: sales person can waive deposit, but if they do
this they do not get paid an advance on commission at all. this is also the
case for any deposit under 25%. 2: working days only m-f. 3: yes prices per
area. 4: completed".

1. **A salesperson may waive the deposit** (slices 38 and 39). A waived
   deposit, or one under 25% of the price, pays **no commission advance**.
2. **A job's end date counts working days,** Monday to Friday (slice 39).
3. **The presentation shows each area's price** (slice 40).
4. **The Company Cam link is required to complete a handoff** (slice 41),
   as "completed" is read; to be confirmed with Jacob.

## 236. Slice 38d as built: payments both ways and the final invoice (2026-11-23)

**Decided by Jacob:** "Carry on until all slices are done." Built as
approved in decisions 229, 230 and 232; the choices below were made while
building, each the plainest reading of those.

1. **A payment read from QuickBooks counts at once,** cash and check
   included: it is in the books already, entered there by whoever has
   QuickBooks. Decision 133 (receipt, then Finance's approval) stands for
   cash and check recorded in Backoffice, which go to QuickBooks only once
   approved.
2. **QuickBooks is read every fifteen minutes,** and when asked on a
   Project's Payments.
3. **A payment that came from QuickBooks is removed in QuickBooks,** not
   reversed in Backoffice; Backoffice follows.
4. **The final invoice takes off the deposit invoiced,** not the deposit
   paid: a deposit invoice still unpaid stays owed in QuickBooks on its own.
5. **Backoffice makes the final invoice only where it made the deposit
   invoice** (or there is none); otherwise it is recorded by hand as before.
6. **Credits, refunds and write-offs are unchanged** (slice 24).
7. **A lost estimate is marked Rejected in QuickBooks,** Pending again if
   taken back (question 4 of the plan).

The detail: [slice-38-quickbooks-tax-plan.md](slice-38-quickbooks-tax-plan.md),
"Step 38d as built".

## 237. Slice 39 as built: production from the accepted estimate (2026-11-23)

**Decided by Jacob:** the batch of decision 234 and the answers of decision
235; "Carry on until all slices are done." The choices below were made
while building.

1. **A sold job is held out of Production's lists until its deposit invoice
   is paid in full or a manager waives the deposit.** Released once, it stays
   released. Jobs sold before this are not held. Managers see what is held in
   the Workspace, **Waiting for the deposit**.
2. **The first work package starts from the signed estimate:** its hours for
   a crew of two at eight hours a day give the working days.
3. **A window's last day fills in from its first day and the working days,**
   Monday to Friday.
4. **The Brand Ambassador package is told from the estimate's discount,** by
   its name or its percent, and recorded on the job at the sale.
5. **The job's page shows one line of steps through Production,** with what
   is next. It changes no rule.
6. **The reschedule notice inside the app names the customer and the
   address** (decision 234), for a moved appointment and a rescheduled job.

The detail: [slice-39-production-from-estimate-plan.md](slice-39-production-from-estimate-plan.md).

## 238. Slice 40 as built: the estimate and its presentation (2026-11-23)

**Decided by Jacob:** the batch of decision 234; "yes prices per area"
(decision 235). The choices below were made while building.

1. **The presentation shows each room's price and each line item's,** and
   how they come to the option's price when a discount or tax is between
   them. It still shows no rates, paint, hours or hourly rate.
2. **Work is added to several rooms at once, and removed from every room at
   once,** on the estimate.
3. **"I have read and agree to the terms below" is at the top of the
   terms,** ticks the agreement and goes down to the signature. The tick by
   the signature stays, and is still needed.
4. **Closets are not a thing of their own:** to settle with Jacob how they
   are priced.

The detail: [slice-40-estimate-and-presentation-plan.md](slice-40-estimate-and-presentation-plan.md).

## 239. Slice 41 as built: the handoff saved as it is typed, with a Company Cam link (2026-11-23)

**Decided by Jacob:** the batch of decision 234; "completed" (decision 235),
read as: the Company Cam link is needed to complete a handoff. To confirm.

1. **A handoff not yet complete is kept as it is typed,** and opens as it
   was left. A draft is not a record: nothing is checked, nobody is told.
2. **A complete handoff is corrected with Save,** as before.
3. **The Company Cam link is question 10,** needed to complete a handoff, a
   whole https link; shown on the job's page. A handoff completed before it
   was asked for is corrected without it.

The detail: [slice-41-handoff-plan.md](slice-41-handoff-plan.md).

## 240. Jacob's answers after the batch (2026-11-30)

**Decided by Jacob:** "1: yes 2: not required 3: depends on the crew but
yes i think 4: addon usually [...] we should be able to mark them as a
closet so that we can quickly remove them or add them back in. so they can
either select a preset closet item or custom make one. 5 go ahead".

1. **Slices 38b to 41 are deployed to production.**
2. **The Company Cam link is not required** to complete a handoff (changes
   decision 239, point 3).
3. **A crew of two at eight hours a day** stays the start for a work
   package's days; the Production Manager changes it for the crew.
4. **A room can be marked as a closet,** from a preset or made by hand, so
   an option's closets are taken out and put back in one go (slice 40b).
5. **Slices 42 to 45 and the hover explanations go ahead.**

## 241. Slice 42 as built: goals by year, quarter and month (2026-11-30)

**Decided by Jacob:** "5 go ahead" (decision 240). Choices made while
building:

1. **A goal is a Location's sold revenue for a month;** a quarter's and a
   year's are the sum of their months. Each month is set by itself, in
   Settings > Locations.
2. **Goals are kept as monthly targets always were** (decision 183): a
   month's stands until a later one is set, and only changes are written.
3. **The Executive Board shows the quarter and the year so far** against
   their goals, beside the month.
4. **Goals for each salesperson are not built;** to ask Jacob.

The detail: [slice-42-goals-plan.md](slice-42-goals-plan.md).

## 242. Slice 44 as built: colors picked from the estimate and the price book (2026-11-30)

**Decided by Jacob:** "5 go ahead" (decision 240). Choices made while
building:

1. **A color is added to the rooms ticked,** from the rooms of the signed
   estimate; **The whole job** ticks them all.
2. **Manufacturer and product are chosen from the price book's paints,**
   surface from the rooms' work; each can still be typed.
3. **The Color Specification itself is unchanged:** one line a room and
   surface, versions and approval as before.

The detail: [slice-44-colors-plan.md](slice-44-colors-plan.md).

## 243. Slice 43a as built: a month on Sales > Calendar; 43b and 45 wait for Jacob (2026-11-30)

**Decided by Jacob:** "5 go ahead" (decision 240).

1. **Sales > Calendar has a Month view beside the list,** with what was run
   as well as what is coming, to the same people as the list.
2. **Connecting Google Calendar (43b) waits for Google's side to be set
   up by Jacob** and four answers
   ([slice-43-calendar-plan.md](slice-43-calendar-plan.md)).
3. **Slice 45 is planned, not built:** a replaced subcontractor's pay and a
   customer-facing walkthrough are Jacob's to decide first
   ([slice-45-production-edge-cases-plan.md](slice-45-production-edge-cases-plan.md)).
4. **Hover explanations are not started:** they need the list of terms and
   figures Jacob wants explained.

## Customer timeline and guided sales visit (2026-12-02)

Jacob approved guided visits and a homeowner-facing presentation, and asked
for a customer record with a connected dot for each stage from lead through
job completion. Selecting a dot opens that stage's work while retaining the
customer. The wider department tabs remain available. The selected inquiry or
sold job identifies the work when a customer has more than one. Section 11
of [the product architecture](product-architecture.md) records the navigation.
Decision 197's largest-first guided presentation now also supports comparing
two options chosen by the rep. The estimate can include customer-facing scope
and an expressly selected public reference. Private field notes and job files
remain internal.

## Guided work and staging access (2026-12-02)

Jacob approved a next action and an accountable person or team across the
customer journey, a role-based daily work list, and task-specific department
queues. The visit report can be saved privately before submission. A
pending estimate may have a callback date separate from its expiry. Signed
preparation and exclusions are available to Sales and Production during
handoff. The usability target is a first-time employee completing a normal
task for their role in 15 minutes without coaching.

Jacob also requested a shorter staging password minimum. The configured
Forge staging site accepts eight characters. The production minimum remains
twelve. The existing production-mode character and compromised-password
checks apply on both sites.

## Everyday navigation (2026-12-02)

Jacob approved putting the Centers in a persistent left menu and improving
how staff orient themselves on arrival and on department pages. Home gives
employees their work first. The menu uses the existing registry, roles and
working location, with a compact version on phones. Use task names such
as **Sales visits** and **Production jobs**, and link back to the relevant
list or customer from a detail page. The homeowner experience uses its
separate presentation layout.

## 244. Step 45b's photo as built: the signed walkthrough sheet on the signoff (2026-12-02)

**Decided by Jacob:** "Yes, build it", to "Build slice 45's walkthrough photo
next, required for in-person signoffs?" This answers 45b's questions 1 (the
photo first) and 2. Question 3, a link the customer opens, is not answered.
Choices made while building:

1. **A signoff in person needs the sheet;** by phone, text or email it is
   asked for and may be left out. A customer who is not fully satisfied has
   signed nothing, so none is asked for.
2. **A photo or a PDF,** as a change order's signed copy is, kept with the
   signoff and in the job's history. Who may record a signoff attaches it;
   who may see the job opens it.
3. **It is kept as it was,** like the signoff: there is no way on the page to
   replace or remove it. Signoffs recorded before this are unchanged.

The detail: [slice-45-production-edge-cases-plan.md](slice-45-production-edge-cases-plan.md),
"The photo as built".

## Sales visit continuity and handoff ownership (2026-12-03)

Jacob approved addressing the gaps found in the salesperson walkthrough.
Give overdue visits direct actions. Carry the estimate's appointment through
presentation and return to the visit report from either entry point. If an
older estimate cannot be tied to one visit, keep that choice with staff.
Show the responsible parties at the Sales handoff stage before a sale, then
use the actual job, deposit and assignment to explain what happens next.
These navigation changes use the existing requirements for signing, release
and the welcome call.

## Return visits and Production intake (2026-12-04)

Jacob approved the fixes from the staging sales walkthrough. On a booked
return, take the salesperson to the eligible estimate for that visit. When
more than one qualifies, let the rep choose. Rapid edits to the visit report
must survive autosave and submission. Keep the warning for a genuinely
outdated draft opened elsewhere.

Released, unassigned handoffs belong on the eligible Production Manager's
Home. Reviewing the customer's signed choice and Sales answers precedes
taking the job. Opening the review leaves ownership open. Start the
Sales handoff's included work from the chosen option. Keep the overview
common to all options distinct from that work. The existing deposit,
location, assignment and welcome-call rules continue to govern the job.

## Callback and return visit on Home (2026-12-04)

Jacob approved showing a customer once on the salesperson's Home when a
promised callback and booked return visit fall on the same local day at
the same location. Put the visit first and keep the callback accessible
under that customer. The callback stays due until the rep handles it.

When the rep selects **Book a return visit** and saves an eligible report,
open that inquiry's booking form with the salesperson selected. The rep
chooses the time and confirms the appointment in the usual booking flow.

## Resume unfinished Sales work and review before deposit clearance (2026-12-04)

Jacob approved keeping an unresolved return visit on the assigned salesperson's
Home after its scheduled end. The customer's primary action follows the work
still owed for the actual visit or sale. Resume an eligible presentation, finish
the visit report, then complete the Sales handoff. The time and location on
the appointment determine its signing window. A same-day callback remains a
secondary action while it is due.

A local Production Manager may review the accepted scope and the completed Sales
handoff of an unassigned job as soon as Sales submits it. Home names the rep,
shows the deposit balance and identifies Finance while a deposit is outstanding.
This grants read access to that handoff. The existing rules still govern
access to the wider customer record, taking or assigning the job, starting
Production, and clearing the deposit.

## Crew preparation in Production's handoff review (2026-12-05)

Jacob approved showing crew preparation once when the handoff repeats the
signed instructions. Production should be able to see what the homeowner
agreed to and which instructions Sales added or changed at handoff. Reading
the review leaves the job unassigned. Finance clears an outstanding deposit
before a Production Manager can take the job.

## The Customer page and its selected work (2026-12-07)

Jacob approved making the household or business Account the main Customer
page. A linked contact identifies a person. An inquiry or sold job identifies
the work whose timeline, next action and owner staff see. Keep the work and
service address visible as staff move between stages.

From the directory, open the only active item the employee can see, even
when the customer has past work. When several items are active, ask the
employee to choose. A task that already identifies a visit or job opens
that work directly. Staff can switch between current and past work for the
same customer within their existing permissions.

## Where Sales sees an unfinished handoff (2026-12-07)

Jacob approved limiting the salesperson's on-screen handoff reminder to
Home and the selected job on the Customer page. Home counts the rep's own
outstanding handoffs they can still open and links to the oldest. The
Customer page shows a reminder only when the selected job qualifies for
that rep. Its action opens that job's handoff, or its signing visit's
report first when the rep still owes the report.

## Preparing and logging the Production welcome call (2026-12-10)

Jacob approved **Prepare welcome call** as the action on Home and on the
Customer page when the assigned Production Manager owes the call. It opens
the selected job. Before dialing, the manager can read what Sales promised
and see the prompt to discuss the earliest and latest likely start with the
homeowner. **Call {contact}** opens the device dialer for the named contact
when a phone number is available.

After the conversation, **Log welcome call** opens the form for the call
date and optional note. **Save call** records completion, who
logged it and when. The job then prompts for its rough timeframe if that
is still outstanding. Changes to a completed call keep their audit history.

## From scope review to financial close (2026-12-11)

Jacob approved **Review scope from estimate** as the first package step for
an estimate-backed job. Show the option the homeowner accepted, Sales'
additions, and the scope, duration and crew size Production must confirm.
Label a sale recorded without an in-app signature accordingly. A crew work
order still belongs to one awarded package. The first review saves the crew
instructions, including applicable exclusions. Later edits to the Sales
handoff cannot change that reviewed scope. Existing packages keep their
previous display, and changes to awarded scope follow the revision process.

Surface missing payout and eligible-crew actions on the selected job.
Crew setup must return to that assignment and respect each location's
permissions. Show color readiness before field work. Approved colors are
required to record sending the work order. Customer signoff requires an
explicit satisfaction response.

After signoff, the Production Manager owns cost submission and Finance owns
billing. Home and the job identify the work each role still owes through
margin approval and financial close. Distinguish a paid balance from a
financially closed job. Final invoice confirmation reflects the available
billing email.

## Production Home priorities (2026-12-11)

Jacob approved **Review and send crew work order** as the next Home action
before **Record the start of work** when an assigned package has a ready
order that still needs delivery. Open that package's order directly. Once
its current delivery is recorded, show the start action again. Field staff
can still record an actual start on the job. This changes guidance on Home
without adding a prerequisite for work to start or sending a message.

In the limited Home handoff list, rank jobs the local Production Manager
can take ahead of jobs waiting on a deposit. Keep the most recent handoffs
first within each group. Held handoffs remain available for early review.

## Subcontractor work order delivery and copies (2026-12-11)

Jacob approved requiring crew acceptance of the current scope on the work
order itself, including when the payout stays the same. The same readiness
rule applies when recording delivery from an already-open form. Keep the
previous delivery in history.

Subcontractors receive a Banana Painting work order that staff can print or
download directly as a PDF. Jacob approved adding Dompdf for the download.
Both copies use the same crew document and the existing work order access
rules. A copy made before the order is ready is labeled for review.
Printing or downloading does not record acceptance or delivery.

## Revised work on Home and references for the crew (2026-12-11)

Jacob approved **Get crew acceptance for revised scope** on the assigned
Production Manager's Home, followed by **Send revised work order** once
the crew accepts and the order is ready. Both actions follow the specific
work package. Recording delivery returns Home to the next job task.

The screen, printout and downloaded crew order include the active work
photos attached to that package. Photos from other packages, customer
signoffs and internal attachments stay separate. The QR code and tappable
link use the existing optional HTTPS walkthrough or project link from the
completed Sales handoff. Sales chooses a link the subcontractor can open.
Backoffice generates the code locally. Photos and the link are optional
and do not change the acceptance or delivery record.

## The crew's start day on Production Home (2026-12-11)

Jacob approved showing the crew's confirmed first day on Home before it
arrives. Home lists the next two confirmed crew starts separately from
the tasks Dana can act on today. On the first day, and until the actual start is recorded, the action is
**Confirm crew started**. Use the job Location's calendar day and the
package's current confirmed dates, including reschedules. Outstanding crew
acceptance or work order delivery still comes first. The Production Manager
records the day work actually began. A scheduled date alone never records
a start. After confirmation, the next action is **Record work progress**.

## Daily crew updates, arrival details and current copies (2026-12-11)

Jacob approved **Log daily update** on the assigned Production Manager's
Home and the selected Customer job. A started, unfinished package can have
several dated updates. Each records the author and what got done, with an
optional blocker and Progress photo. After a save, Home identifies who
updated the crew today. Logging progress does not finish the work or change
the schedule. The next day follows the job Location's time zone.

On the work order, Production can enter a first-day arrival window in site
local time and name a contact and phone number the crew may use for arrival
or access. Show missing details explicitly. Keep the daily narrative and
blocker internal. Only deliberately entered arrival contact details go on
the subcontractor's copy.

Identify the current crew copy by a package-specific sequential number
and local issue time. Keep the contractual scope revision separate. Give
unchanged reprints the same identity and distinguish new copies in the
download name and on every printed page. A change to arrival arrangements
after delivery calls for sending the updated order. Progress photos and
the walkthrough remain optional references and do not reopen acceptance.

## Open crew blockers on Production Home (2026-12-11)

Jacob approved showing blockers from crew daily updates on the assigned
Production Manager's Home. Show the customer, work package, original
blocker and manager's name. A blocker already in an update follows the
same rule as a new one. Later updates and a change of day leave it open.
Ownership follows the job's current Production Manager.

The assigned manager marks a specific blocker resolved from Home. Show
the blocker being confirmed and keep Cancel available. A confirmed
resolution clears that blocker and preserves its text, who resolved it
and when in the job history. It changes no crew dates, completion state
or work order and sends no message.

## Crew finish, inspection and punch ownership (2026-12-11)

Jacob approved giving the assigned Production Manager a **Mark crew work
finished** action on Home alongside the daily update. Open the finish form
for that customer's specific job and work package. After the last package
finishes, offer **Start internal inspection** where the manager saved the
finish. A job with unfinished packages still waits for them.

On each punch item, identify the awarded crew that will repair it or show
Banana for an in-house repair. If several crews worked on the job, the
person recording the item chooses the repair crew. Name the Production
Manager responsible for verifying the repair. **Mark repair verified**
records who actually verified it and the day. Homeowner signoff still
requires every open punch item to be verified.

## Phone signoff and numbered costing jobs (2026-12-11)

Jacob approved showing the job number on Home and opening the complete
list of jobs awaiting that manager’s cost submission in their working
location context. Each row opens its own job. A missing payout takes the
manager to the relevant package. A submitted job leaves this list. “Enter job costs” opens the job. “Submit job costs” is the final confirmation that sends the costs to Finance.

Recording a phone signoff saves the current method, response and note on
the first click. A satisfied homeowner may supply a signed sheet by
phone. The existing in-person requirement and open-punch rules still apply.

## Finance handoff after cost submission (2026-12-11)

Jacob approved grouping final invoice review and final gross margin approval under **With Finance**. After cost submission, when both are outstanding, the selected job names Finance at its location and shows both tasks together. Finance can do either first. The Finance Home button, **Review invoice and margin**, opens the same job under the **With Finance** heading. When only one task remains, the existing billing and costing workflows continue.

When costs still need receipts, the margin approval confirmation shows how many, their combined dollar amount and that receipts can be attached after approval.

Finance Home keeps every signed-off job in the selected location scope visible until its final invoice is recorded. After margin approval the numbered job offers **Review final billing**, which opens its Payments section and carries the return link to Home.

Receivables shows **Created, not emailed** for a QuickBooks invoice until QuickBooks records its email. It shows the issue date separately from delivery.

The assigned Production Manager's Home shows the next scheduled final-balance follow-up, its date, job number, balance and available QuickBooks delivery status. The action opens that invoice with the customer's call link and **Log outcome** together. Logging a contact uses the existing collection schedule and history.

When QuickBooks has created the open final invoice and has yet to email it, the call actions prompt the manager to ask how the customer wants to receive the invoice.

The manager can record an explicit email request and confirm the recipient for that invoice while logging the call. Existing notes stay as written. **Email requested · awaiting delivery** names the invoice recorder as sender while they retain Finance and payment access there. Otherwise Finance at the job's location owns the request. The sender's Home opens the invoice and confirmed address. QuickBooks' successful send clears the delivery task.

## Quality reviews and Phase 1 (2026-12-18)

Jacob approved the [four-phase plan](quality-plan.md) for review cadence and
authorized implementation of Phase 1 only. Work may run in parallel within
that scope. Keep the local data intact. Use the strict US amount convention
in decision 127, compatible dependency security updates, isolated verification
and safer integration retries. Preserve all authorization, audit and release
checks. Consolidate review at phase boundaries. Production deployment,
production restores, paid resources and expanded scope require separate
approval. Decision 217 still applies.

## Uncertain QuickBooks invoice emails (2026-12-18)

Jacob approved permanent minimal operation receipts with identifiers, hashes,
timestamps and outcomes. Exclude customer payloads and email contents. After
an uncertain email attempt, verify the original invoice in QuickBooks before
any resend. Authorized Finance at the job's location may resolve either
invoice. The active Sales Consultant recorded as the job's salesperson may
also resolve its deposit email only. Retry only to the original recipient.
This grants no payment, refund, general send or final invoice access to Sales.
Existing routing of first-time email requests stays in place.

## Quality Phase 2 and peak staffing (2026-12-19)

Jacob authorized Q06–Q09 of the [quality plan](quality-plan.md), covering
access, the operational lifecycle, capacity and maintainability. His busy-day
estimate is ten people working at once. Test with fifteen. Keep existing
business rules and location boundaries. Production and the recovery drill
remain separate decisions.

## Quality Phase 3 and Call Queue (2026-12-19)

Jacob approved Q10–Q12 with the same phase-level review. In Call Queue
highlight **Next lead** when available, otherwise **Next cancelled
appointment**, then **Next rehash**. If nothing is due show no recommendation.
Keep separate counts and controls for each queue (decisions 98 and 117).
The suggestion does not change assignment, calling hours or who may act.

## PaintScout v2 estimating direction (2026-12-19)

Jacob wants the entire estimating experience to look and feel exactly like
PaintScout v2. A rep who uses PaintScout should be able to start an estimate,
build scope, present it and open the work order on the first visit without
retraining. Match the screen layout, visual hierarchy, control positions,
wording, defaults, interaction order and feedback. Keep Banana's identity and
business safeguards. Defer design changes until that familiarity is verified.

Replace copy-based option creation with PaintScout's selectable extras.
This changes the direction of decision 204, points 1 and 2. Existing
agreements stay fixed.

**Jacob's decisions on 2026-12-20.** There are no live estimates and nobody
is using the application yet. Archive pre-launch drafts and pending
estimates in the migration. Preserve settled records and agreements. Start
new estimates with one base scope. Reps may offer areas, individual
substrates or line items as extras.

A homeowner may add and remove extras in Preview/Accept without changing
Pending or QuickBooks. Save only on **Save selection** or on continuing to
sign. Pending follows the saved scope. Use one combined QuickBooks estimate
where connected and apply the existing tax checks before signature.
Production reviews the selected work before delivery to a crew.

## Quality Phase 4 verification (2026-12-19)

Jacob authorized Q13–Q14. The review includes staff trials, device and
accessibility testing, operational rehearsal and a scorecard. Record unavailable
evidence as open. Jacob retains the release and recovery decisions. There
is no authorization here for live sends, restores or a production deployment.

## PaintScout v2 room editing and quote templates (2026-12-21)

Jacob explicitly extended the comparison to multi-room templates. The
target remains an unaided first visit for a PaintScout rep, including
template selection, room and substrate editing, extras, Preview/Accept
and Work Order. Use the current PaintScout interaction order and visual
layout on desktop and tablet. Keep prior safeguards for prices, agreement
history, saved choices and crew release. An unaided rep trial remains the
acceptance check for the no-retraining goal.

## PaintScout estimate delivery and signing (2026-12-21)

Jacob extended the estimating comparison to rich text, attachments and
sending. He chose PaintScout's delivery model. Customers open an emailed
estimate, try options and sign online. This extends the appointment-only
signing rule in decisions 210 and 211. The in-person path and signed copy
remain available. Jacob deferred SMS, automated follow-ups and CompanyCam
until their providers and operating rules are settled.

Implementation choices for review include a 30-day signed link to the
reviewed version, one recipient from the lead and a five-minute duplicate
send guard. The latest successful delivery replaces prior links. Link
holders can access shared files and sign eligible work. The sender's current
permission, contact, scope, agreement wording and estimate state are checked
again. Activity records the first successful link request, which can come
from a mail scanner.

Online signing uses an existing Run visit. A booked visit must first be
recorded by staff. Customer choices stay temporary until signing. Locations
with QuickBooks need confirmed tax for the exact selection. If a customer
changes extras at those locations, the rep must save that selection,
confirm tax and resend. Preserve the existing sale, project, accounting,
audit and agreement-copy processes. Keep the customer email switch and
test-recipient restrictions. No live delivery or deployment was requested.

## PaintScout workflow comparisons (2026-12-21)

Jacob requested actual side-by-side screenshots at each step and another
round of fixes against PaintScout v2. Keep reference captures local to
the review and separate from tracked product code. Compare equivalent
synthetic work, distinguish different account settings and preserve
Banana's permissions, audit history, price book and sending restrictions.
Identify flows without a live reference explicitly. The recipient and
post-signature experience still need a controlled comparison. This visual
review does not authorize external email, signatures or a production
deployment.

Jacob subsequently authorized a clearly labelled synthetic two-room
estimate and template for the ABQ PaintScout test contact and one test
email to his own inbox for comparison. Keep SMS and follow-ups off.
Stop before accepting or signing. This does not change Banana's delivery
permissions.

## PaintScout substrate and delivery controls (2026-12-21)

Jacob extended the comparison to advanced substrate controls, multiple
products, line-level attachments, Send actions and agreements. Continue
the side-by-side review on the estimating branch. Preserve the previous
test account scope and stop before live acceptance.

Implementation choices for review

- Price labor once per substrate. Calculate coverage and round each paint
  separately. Preserve saved products and manager overrides when reopening
  a draft. Reusable templates take current book prices. Reuse only the
  descriptions the rep selects. Saving a new catalog product requires
  Manage Pricing and identifies the book and estimate type.
- Apply customer and crew visibility independently. Hidden substrate
  details still contribute to the price. An explicitly displayed
  substrate price precedes discounts and tax. Retain the crew version
  of the scope when the wording differs.
- Stage a line's private, customer and crew files until Confirm. Staff
  sharing sends a database notification only to people with current
  access. Copying a customer link requires a current successful delivery.
  Preview and work order links require staff access.
- Make draft deletion recoverable. Recheck the draft and permissions on
  confirmation. Restoration does not revive an old customer link. Preserve
  signed and accounting-linked records. Use the existing sold-project
  process for invoicing and deposits.
- Keep the agreement wording, consent and signature controls. The blank
  signature and date lines in preview and PDF are for printing.

## PaintScout line item materials (2026-12-21)

Jacob chose PaintScout's $399 calculation for the separate Materials
table on line items. Add the unrounded costs to the hourly, quantity or
custom base and round the combined line price up once to the whole dollar.
One hour at $196 plus half a gallon each at $187 and $219 gives $399.
The rows display $94 and $110. Those display amounts never feed the
line price. The existing substrate calculation stays unchanged.

Keep product names, quantities and unit prices with the saved line.
Use current catalog prices when applying a template. Carry visible
included quantities and any custom work order hours to the crew without
disclosing unit prices or charging again for those hours.

## PaintScout saved custom pricing and navigation (2026-12-21)

Jacob asked to verify custom pricing in PaintScout and continue matching
the estimate, presentation and work order. Confirm, Save and reopen on a
labelled, unsent two-room test draft verified $100 Custom plus $203 of
materials saves $303. The prior $399 shown while typing was the last
hourly preview. Banana previews the new amount immediately. Preserve both
half gallons and any explicit crew hours. Never bill those hours twice.

Previous and Next follow visible room and line order. Commit changed
edits through the existing guarded save before switching. Block the move
on validation or conflicting scope. Crew card layout, temporary hiding
and hour display are view controls only. Hidden on Work Order on the
line itself continues to govern saved crew scope and Production.

The observed Add Product form has a color field. Use the existing
per-job substrate color and an optional color on the line material.
Keep it through product swaps and repricing. Keep line colors off shared
templates and out of the catalog. This does not approve a project color
or change the existing gallon unit for new estimate paints. The catalog
save remains a separate, audited action for pricing staff.

## PaintScout template totals and customer decisions (2026-12-22)

Jacob requested another comparison of template pricing and customer
acceptance. He authorized opening the options review and blank signature
form on the synthetic PaintScout delivery. Stop there. No live signature,
acceptance, decline or new message was authorized.

Keep ABQ whole-hour labor and upward price rounding throughout Banana.
At the same $178 rate, the two-room example reproduces both observed
totals. Half hours and unrounded prices yield $1,459.24. Whole hours
and upward price rounding yield $1,550. The location settings and test
support that explanation. They do not establish where PaintScout picks
its rounding rules. Never change a customer's base price when toggling
an option. Estimators can edit optional items below the draft Work Order.
These are outside crew totals, crew copies and Production until selected.

The emailed estimate offers Print, Download and Decline. The first two
use the current customer selection. Accept Estimate offers a final trial
selection and breakdown. Back keeps these choices in the review. Close
discards changes made in that dialog.

Jacob approved both Draw and Type for emailed agreements. Require the
customer's full name and explicit consent in both cases. Keep the method
in the signed details and audit event. Typed signatures preserve the
name without fabricated pen strokes. Existing drawings and in-person
signing are unchanged. The same eligibility, tax, version and transaction
checks apply to both methods. Use Banana's agreement and deposit policy.

Jacob approved recording a confirmed decline in Activity and closing
only that invitation. Record the event in the audit log. Staff retain
the sales decision. A decline never marks the job lost.

## PaintScout estimate navigation and mobile review (2026-12-22)

Jacob requested the remaining estimate navigation, agreement and interaction
comparisons. Sales now has an Estimates list for visible leads in the
current location context. A rep may start with a type and template or
an empty quote. Check the booked lead, appointment and permissions again
before saving. Keep the existing lead entry point and visit context.
Restore filters when returning from the editor or presentation. Search
text stays in the staff session, scoped by staff member and location.

The directory shows delivery activity for the current version. A staff
proposal decision takes precedence. Keep Pending and the existing
meaning of a declined invitation. The directory grants no new access
and changes no sales result, delivery, archive or billing rules. The row
menu reuses draft duplication, archiving and recoverable deletion for
eligible single-option estimates. Confirmation rechecks visibility,
authority and the version of the draft.

On phones, Review separates option selection from the breakdown.
Accept & Sign opens the blank agreement. Back retains trial choices
and Close discards them. Tablet and desktop combine the first two steps.
Keep the approved name, explicit consent, deposit and agreement evidence.
The live comparison remains limited to the untouched signature form.

## PaintScout estimate selection, filters and CSV exports (2026-12-22)

Jacob requested PaintScout's directory interactions and approved CSV
downloads for every rep who can see the estimates. Apply the existing Sales
and lead scope on each request. Only a project viewer sees invoice numbers,
payment totals, balances, change order values and the Invoiced filter match.
This decision does not change Reports access. Keep the 58 PaintScout columns
in order. Leave unavailable values blank and protect spreadsheet text cells.

Show recoverable archived drafts to people who can manage that lead's
estimates. Keep deleted drafts in lead recovery and pre-launch archives out
of the list. Opening an archived draft for editing requires confirmation
to restore it. Duplicating leaves the original archived. Archive, Unarchive
and recoverable Delete follow the single draft rules. Lock and recheck the
entire reviewed selection before changing any record. Keep an audit event
per draft. Never remove agreements, recorded presentations or linked
QuickBooks work. Restoring never reactivates a spent customer link.

Selection applies to the visible page. Search, sorting, changing tabs or
turning pages clears it. The toolbar exports selected rows. Filter export
uses the staged criteria across pages. A status group matches any checked
choice. Combine groups using AND. Keep the actual Pending sales state.
Invoiced describes a visible current invoice and does not change a sale.

## PaintScout On Hold and template price checks (2026-12-22)

Jacob requested PaintScout’s On Hold wording, a resolution of the two-room
price discrepancy and further interaction matching. On Hold is the label
for the existing Pending result in the estimate directory, export, editor
and lead’s Estimates card. Keep the stored result, validity rules, follow-up,
sales reporting and permissions unchanged. Opening a status never records
delivery, a view, a presentation, a sale, a loss or an invoice. Use the
existing authorized action or review form for each step.

The ABQ rule above still applies. The unsent PaintScout draft confirms
$894 and $656 before a separate $303 custom line. The base is $1,550.
Including the $272 doors instead of the custom line yields $1,822. Both
totals hold through simulated signing. Keep excluded closets excluded on
template reuse. Older templates did not record this choice and retain
their previous default. Current catalog pricing and override rules stand.

Check an invitation’s original base against the saved and recalculated
totals before previewing changes. Keep the reviewed amount with the
customer’s signature form and compare it with the final selected work
inside the sale transaction. A mismatch must leave the sale unrecorded.

### PaintScout editor shortcuts and confirmed ABQ pricing (2026-12-22)

Jacob confirmed the ABQ calculation for the two-room example. Keep the
$894 bedroom and $656 hall at $1,550 through delivery, review and signing.
Adding the optional doors changes the total to $1,822. Removing them
restores $1,550. The separate $303 custom line belongs to the other draft.
Keep the rounding rules that produce these amounts from the work.

Follow the observed editor shortcuts for Item and Option, contact actions,
expanded Activity and Customer/Price or Crew/Hours on the work order.
Use existing customer permissions and forms. Optional work stays out of
the crew copy until selected. Keep the template sharing review and explicit
agreement consent. No new delivery channels or access grants.

### PaintScout contact editing and agreement recipient (2026-12-22)

Jacob chose Banana's existing contact fields only. Keep first name, last
name, phone, alternate phone and email on the shared person. Keep roles
on the account link and the job address on the property. From Prepared
for, an authorized rep can edit a person, find an active contact on the
same account or add one. Editing a shared person alone leaves the original
inquiry, estimate recipient and agreement delivery unchanged.

Jacob approved an explicit choice to use a new name and email for this
estimate and its agreement. Store the chosen contact reference and a copy
of that name and email on the estimate. Recheck permission and the reviewed
details when confirming. Changing this choice, including reverting it,
invalidates earlier invitations and requires a fresh send. A blank chosen
email disables email delivery. Never substitute the original email for it.
Keep the lead, other estimates, sales result and QuickBooks customer intact.

Use the chosen recipient for the customer presentation, email, print and
agreement. Preserve the chosen delivery address with the signed record for
copies and retries. Agreements without a chosen contact keep their existing
copy rules. Keep explicit consent, signature method and the approved
agreement wording. No new contact fields or external services.

### PaintScout selected products, settings and email controls (2026-12-22)

Jacob continued the full workflow comparison. No change to the approved
ABQ base price, sales rules, contact fields, consent or access.

- Swap Products on the selection bar starts with blank From and To fields.
  A checked room includes its bundled surfaces. Separate options require
  their own check. A checked line includes its materials. Lock the reviewed
  selection, recheck access and scope on confirmation and never widen an
  invalid selection to the whole estimate. The document action still
  covers all active work.
- Settings uses the existing status actions. Viewed opens Activity.
  A menu choice alone cannot record delivery, acceptance or an invoice.
- To in the email composer shows active contacts from the same account
  before a search. It uses the same contact picker and
  explicit recipient confirmation as Prepared for. Cancel preserves the
  message. A confirmed change closes old invitations and prepares a fresh
  subject and message for the new recipient. Recheck the reviewed estimate
  before that change. The rep still reviews and sends separately.
- Keep the approved signing and pricing rules through presentation,
  review, work orders and delivery. The $399 line and $400 two-product
  substrate are separate cases with different rounding.

### PaintScout workflow comparisons on disposable copies (2026-12-22)

Jacob authorized labeled test copies, synthetic PDFs, switching between
test contacts, reversible archive and restore, and test outcomes. Preserve
the two source estimates. The staff-recorded Accepted example has no
customer signature. The guest decline used a separate test copy.

- Keep the five-hour $1,550 base and $272 optional doors. Staff still
  need an eligible sale to invoice. The integration action in PaintScout
  can create an invoice immediately. Do not reproduce that shortcut.
- Reuse the existing estimate creator name for Prepared by. A duplicate
  previews the Draft status, date and property address. Confirmation
  still resolves the source on the server.
- Show Estimate and Work Order independently on each media file. Both
  start off for new files. Select all applies a destination to the files
  in the current editor. Mark mixed choices and preserve each file's other
  destination. Preserve the existing file type, size, storage, access and
  download rules.
- Preserve the explicit recipient choice, typed or drawn signature with
  affirmative consent, and invitation-only effect of a customer decline.
  The staff status example does not authorize bypassing those checks.
- Jacob approved an optional decline reason on the invitation. Show it to
  staff with access to the estimate's Activity. Encrypt the text as for
  estimate messages, limit it to 1,000 characters and keep it out of
  audit details. A decline still closes only that invitation.

### PaintScout staff outcomes and the selected recipient (2026-12-22)

Continue Jacob's workflow comparison using the approved $1,550 base for
a staff-recorded sale. Keep it distinct from the $1,822 example with the
doors selected. A manual decision does not create signature evidence.

- Use the confirmed estimate name in the breadcrumb. Keep the original
  customer journey and inquiry as its destination. Switching or restoring
  the recipient still requires the existing explicit choice.
- Show the count of archived work in both editor views. Settlement locks
  scope and pricing. In Activity, distinguish a recorded staff result from a signed
  agreement. Restrict result notes to staff who can manage the sale.
- Staff who can manage the sale can see optional work separately below
  the locked work order. Exclude it from hours, printed orders and the
  crew copy. Do not change production, pricing or permissions.
- Show the signed total on the one-time acceptance confirmation. The
  invitation still closes and the agreement remains the record.
- Jacob approved the saved preparer name alone on emailed estimates.
  Use the estimate's snapshot in the email and customer view. Keep the
  existing sender Reply-To. Do not add an email address to Prepared by.
- Reps may label estimate files. Store an optional encrypted single-line
  title (255 characters) and description (2,000 characters). Keep the
  original download name. Labels travel with the file to audiences the
  rep selects. Keep the sent labels with the encrypted message history.
  A saved label change advances the file revision so an earlier invitation
  cannot reopen, even if a rep later restores the same wording.
- Jacob approved an audited exception for the top-level Crew Note after
  sale. Recheck location, visibility and authority to manage the sale
  under lock. Reject stale edits. Record actor, time, estimate, field and
  character counts without copying the note into audit history. Show the
  revision in the current work order and production review. Preserve
  issued copies, saved work packages, customer agreements, pricing and
  scope. This exception does not apply to lost estimates or line edits.

### Estimating dependency fixes and staging release (2026-12-23)

Jacob approved fixing the dependency advisories on the estimating branch,
rerunning CI and merging into main for the automatic Forge staging release
once the audits and both database jobs pass. Keep production separate.
Fortify requires the matching PHP Passkeys update. Keep the existing
authentication features, dependency constraints and audit thresholds.

## Banana estimating navigation, Phase 1 (2026-12-23)

Jacob approved the first pass on navigation and the Estimates list.
This supersedes the PaintScout header, menu and directory styling in
the [earlier direction](#paintscout-v2-estimating-direction-2026-12-19).
Keep a single permission-aware Banana menu for staff. Make the document
workspace recognizable by the estimate number, recipient, status and
document controls. Keep the current document workflow and customer
presentation separate.

Opening an estimate from Sales visits keeps the visit and salesperson
selection through Preview. Returning to the list keeps the filters.
The original inquiry stays linked even if the recipient changes.
Review the before and after screens with Jacob before changing the
editor's visual design or starting another phase.

## Banana estimating workspace, Phase 2 (2026-12-23)

Jacob approved the [Phase 1 navigation](#banana-estimating-navigation-phase-1-2026-12-23)
and asked for Banana branding throughout staff estimating. This replaces
the remaining PaintScout visual styling inside the staff editor. Preserve
the PaintScout workflow, control placement, field order and calculations.
Use the same Banana typography, surfaces and action colors as Sales Center
for the estimate, work order, notes, settings, editing dialogs and Send.

Compare the before and after screens with Jacob before moving on. Keep
the homeowner presentation, agreement, printed documents and delivery
behavior unchanged.

## Banana customer estimates, Phase 3 (2026-12-23)

Jacob approved the [Phase 2 staff workspace](#banana-estimating-workspace-phase-2-2026-12-23)
and requested Banana branding for the customer estimate, agreement and PDF.
Preserve the PaintScout workflow for presentation, reviewing optional work,
reading terms, signing and declining. Use the Banana Painting identity in
the customer link, in-person presentation, signing screens, customer emails,
browser printout and estimate download. Keep the existing prices, terms,
consent requirements, signed records, permissions and delivery behavior.
Leave crew documents alone. Show before and after examples and stop for
Jacob's review.

## Payment foundation and ACH returns (2026-12-23)

Jacob approved the payment foundation with one change to the recommendation.
**An accepted ACH can release a job immediately.** Do not wait for bank
settlement. The full required deposit and handoff rules still apply. If
the bank returns a payment, restore only that amount, alert Finance and
keep the job moving. Preserve the receipt, the accounting link, the
assigned manager and the original release (decision 237). A missing
posting by itself is insufficient evidence of an ACH return.

Backoffice owns the operational balance and the history of successful,
pending and failed payments. QuickBooks owns the books under decision 133.
This narrows decision 236. Verify processor evidence on imported payments.
Finance reviews unexplained entries and manual electronic receipts.
Count captured cards and actual lender funding. Keep the receipt and
approval rules for cash and check. Link payments already posted to the
invoice, retry missing posts safely and surface discrepancies to Finance.
Keep Square in this step. Stripe stays deferred.

### Customer journey across staff roles (2026-12-23)

Jacob asked for one understandable path from intake through estimating,
acceptance, payments and Production handoff. Show the current task, who
owns it and what needs to happen next. Keep the selected customer, visit,
estimate and signed job together when someone returns from a work list.
When a different team owns the action, explain the wait and show only
actions the viewer can perform.

Keep existing location, access and audit rules. Signing records the
customer's choices and deposit terms. It does not collect payment.
Finance reviews exceptions and independent approvals under the existing
rules. Production can review the scope during a hold and take the job
once the required handoff and deposit conditions are both satisfied.

## Daily bookkeeping in Backoffice (2026-12-23)

Jacob wants all customer payments and all expenses, including overhead,
captured in Backoffice as the work happens. Staff should enter each item
once. Backoffice should keep QuickBooks current and minimize routine work
there. A payment already processed in QuickBooks Payments still belongs in
the Backoffice workflow and must retain its original accounting identity.

Decision 133 still governs payment execution and formal reconciliation.
The shared-books decision below supersedes decision 189 for the two
operating Locations. Bank matching awaits provider setup.
Square setup is paused while Jacob locates his login.

## Expense responsibility by Project and Location (2026-12-23)

Jacob assigns responsibility for each Project's expenses to its assigned
manager and for expenses affecting the whole Location to its GM or Location
Manager. Backoffice calls the assigned manager the Production Manager.
Responsibility follows what the expense is for, even when someone else
made the purchase.

Jacob authorizes the assigned PM to spend within the Project budget.
Spending that would exceed it requires GM approval. This applies to
company cards and supplier accounts alike. Reserve each authorized order
against total job cost. Approval covers that purchase only. Preserve actual
charges even when disputed.

## Shared books and purchasing foundation (2026-12-23)

Jacob approved the expense and purchasing foundation. Albuquerque and
Four Corners remain separate operating Locations. Albuquerque anchors one
bookkeeping company, one payroll and one Relay banking relationship with
subaccounts and virtual cards. This supersedes decision 189's separate
company requirement. Each Location needs its own QuickBooks tracking
location within that company. Existing separate companies remain supported
until deliberately mapped. Never merge staff access or reassign old records
by matching names.

Use one purchase for authorization, job cost and Finance review.
Record location overhead separately. Track a card or subaccount by nickname.
A paid expense and an unpaid supplier bill take different accounting paths.
Keep vendor payments with the existing executor. Provider-specific Relay,
card and Sherwin-Williams connections are deferred. Verify QuickBooks
posting in sandbox before any production rollout or historical cutover.

## Banana estimating staging release (2026-12-23)

Jacob approved the [navigation](#banana-estimating-navigation-phase-1-2026-12-23),
[workspace](#banana-estimating-workspace-phase-2-2026-12-23) and
[customer documents](#banana-customer-estimates-phase-3-2026-12-23).
Fix the intermittent recipient picker browser check, verify the combined
changes with the current staff journey, merge to main and release to
Forge staging for a walkthrough. Production remains separate.

## Financial reporting in Backoffice (2026-12-23)

Jacob wants complete financial reporting, including profit and loss,
available in Backoffice. Staff should be able to understand company,
Location and Project performance without opening QuickBooks. Backoffice
owns job costing and management reporting. QuickBooks remains the official
bookkeeping ledger under decision 133.

Jacob approved the management P&L and comparison with accrual books.
Show profit before and after corporate overhead. Allocate shared costs
by revenue. Keep this allocation in Backoffice. A shared expense has one
source, one approval trail and one posting to the shared sandbox company.

The foundation uses each month's positive closed revenue across active
Locations, before display filters. Distribute leftover cents by largest
fraction, breaking ties by Location ID. If no Location has positive
revenue the company bears the cost once, shown as unallocated. A change
in the inputs recalculates this preliminary view. Never allocate a
discrepancy found by comparing the shared books to the tagged Locations.

Use the financial close in the job's local month, pre-tax revenue net of
credits, gross payouts and recorded direct costs. A repeat close contributes
the difference since its previous close. Count warranty entries and voids
in their recording months, approved bad debt below gross profit, and
project variable compensation in the period due. Count approved overhead
by purchase date, including unpaid supplier bills. Keep review items,
pending posting and commitments identifiable. Payment, receipt and sync
events cannot generate additional profit or expense. The formal ledger
and the rest of the reporting roadmap remain separate.

## Staff and homeowner design direction (2026-12-28)

Jacob chose the Jobber-inspired Banana design for staff Backoffice and
the PaintScout-inspired Banana Painting presentation for homeowners.

- Staff use the shared navigation and a full workspace for the selected
  inquiry or job. Keep the owner, current stage and next action visible.
  Use the [Customer timeline](#one-customer-screen-for-job-tasks-2026-12-24)
  for work across roles. Reserve small dialogs for focused actions.
- Homeowners see the work, room prices, optional items, total and deposit
  without staff controls. Keep [Banana's customer presentation rules](#banana-customer-estimates-phase-3-2026-12-23)
  and the existing base scope with selectable extras. The three example
  packages in the comparison illustrate presentation only.

The design choice preserves staff estimating behavior, pricing, agreement
terms, payment and handoff rules, permissions and audit history.

Jacob approved Phase 1 for the staff navigation, Home, Leads and the
individual inquiry, including its Lead stage on the Customer timeline.
Keep the current location, role-specific lists and calling rules. Preserve
the selected inquiry and list filters when returning from its workspace.
The shared search uses the existing Leads and Customers lists.

Jacob approved the rest of this design rollout together on December 28,
with a single review after implementation. Keep the staff navigation,
one Customer timeline and the existing authorization and release rules.

- Phase 2 covers Sales visits, the selected appointment, discovery,
  estimating and the visit report. Use the staff design while building
  the quote. Preserve the visit when returning from the estimate.
- Phase 3 covers the homeowner experience from presentation and extras
  through signing and the existing deposit flow. Use the PaintScout
  reference and Banana Painting identity on customer surfaces.
- Phase 4 covers the selected job, handoff, production schedule, crew
  work orders, field updates and completion. Keep the staff workspace
  and crew document separate. Use real job and payment states.

The mockups guide layout. Existing product decisions still govern
which actions are available and what they do. The rollout does not
authorize live charges, new pricing models or deployment to production.

## One Customer screen for job tasks (2026-12-24)

Jacob approved consolidating staff work around the Customer page, starting
with deposits and payments. Keep one stage bar for the selected inquiry or
job, one next action for the viewer and a return to the originating list.
Show detailed steps within the relevant stages. Keep department lists for
finding work and Activity & notes for history.

Payments belongs to the selected job and can open from any stage. Sales
can finish the handoff while Finance works on the deposit. Retain separate
states, existing access checks, independent approvals, audit and release
rules. Keep the original Project page available for tasks that still use it.
Retire it only when those tasks and direct links are covered.

## Reconciliation pilot and cost attribution (2026-12-24)

Jacob approved all three recommendations from the financial close review.
Start with one completed month, read-only comparisons, imports and an
exception list. Automated provider connections come later. Keep the
existing roles of Backoffice and QuickBooks under decision 133.

- Direct employee labor follows actual job hours. Shared employees use
  approved Location percentages. Only genuine corporate costs follow
  the revenue allocation. Uncertain splits go to Finance. The payroll
  implementation is a separate step.
- Verified items in transit may remain at close with evidence, an expected
  clearing date and a follow-up owner. Unexplained amounts of any size
  block finalization. Accepted ACH can still release work immediately.
  The pilot records the evidence and flags overdue items. Formal month
  locking and payroll and accrual calculations remain separate work.
- Company-wide Finance and the Owner compare individual statement sources
  covering the shared company. Keep each source's totals separate. A
  transaction can appear on a processor report and a bank statement.
  Within a source type each internal receipt or expense can match once.
  Require a unique signed amount, date and reference for automatic links.
  Other matches need Finance review and evidence. A review cannot create
  a purchase, settle an ACH, alter payroll, change P&L or post to the books.

## Remaining Project work on the Customer timeline (2026-12-24)

Jacob approved moving the remaining Project screens into the same
Customer timeline, including job costing, adjustments and warranty.
Retire the standalone Project page. Keep job details, change orders and
Brand Ambassador work available for the selected job. Keep handoff,
production, work orders, completion and individual warranty cases in
that customer context. Existing job links must still reach their work.
The restricted handoff review remains limited to the authorized job.

## Payroll imports and labor allocation (2026-12-24)

Jacob approved building employee payroll imports and labor allocation now.
Gusto is the possible current source and QuickBooks Payroll is the planned
successor. Finance chooses the actual source per completed run. Live
connections come later. Keep the single company payroll and the attribution
rules in [the reconciliation decision](#reconciliation-pilot-and-cost-attribution-2026-12-24).

Implementation for this step:

- Use the same two CSV templates for either provider. Resolve payroll IDs
  to people before approval. Keep the original mapping in the encrypted
  review even when the provider or the person's ID changes. Each run has
  work dates, a pay date, a provider reference and an independent control
  total for gross, employer taxes and employer benefits together.
- Assign each person's cost by earned month. Split wages and employer
  costs independently to the cent. For jobs use actual hours, for offices
  use approved percentages totaling 100, and for corporate use the existing
  monthly revenue allocation. Finance supplies the month split and checks
  the hours and percentages. Do not infer missing time or splits.
- Match declared variable pay against the employee's finalized period.
  Keep project-linked amounts on the compensation ledger in the period
  due. Include the remainder of gross once in the import. Direct job hours
  cannot include that variable pay. Keep existing job close timing. Offset
  matching manual W-2 costs and stop on conflicts or prior posting.
- Recheck the preview on approval. Reject duplicate active references for
  a provider, overlapping employee or job coverage across providers and
  repeated variable periods per employee. Correct by audited reversal and
  replacement. Reopen locked job costing before changing its total.
- Compare signed payroll and bookkeeping statement totals separately by
  payment date and reference. Leave reconciliation decisions to Finance.
  Importing costs never issues pay, marks a period paid, posts a journal
  or certifies a month.

## Monthly accruals and reversals (2026-12-24)

Jacob approved building accruals and reversals for the Backoffice P&L.
Decision 133, especially discovery questions 20–22 and 27, sets the
cost categories, timing of late costs and Finance responsibility.
The management reporting, shared books and payroll decisions still apply.

Implementation for this step:

- Company-wide Finance or Owner identifies an incurred cost missing from
  results. Require a month, positive dollar amount, unique reference per
  destination, evidence and explicit approval. Keep the original and
  one linked full reversal with its own month, actor and evidence. Flag
  material late estimates at review. Costs discovered after a job closes
  belong in the current month. Preserve the actual close and its margin.
- Include direct estimates above gross profit for the job's Location.
  Location payroll and overhead estimates enter below gross profit.
  Corporate estimates enter the existing monthly pool. Apply each month's
  revenue weights to the signed net pool, even for net reversals. Keep a
  pool without positive revenue at company level.
- Reverse when the actual first counts in management results. If a later
  import updates the original earned month, reverse in that month. Finance
  records the record reference or explains a correction. A single later
  approved overhead purchase matching the reference and destination can
  be reviewed and confirmed together with the estimate. Save both sides
  atomically. Other open items need Finance review. Never treat a missing
  payment or a pending bookkeeping sync alone as a missing cost.
- This step classifies timing in preliminary results only. It does not
  modify purchases, job budgets, approved margins, pay or the formal ledger.
  Month locking and final certification remain separate work.

## Monthly close and period locking (2026-12-28)

Jacob approved the close workflow, period lock and completed-month trial
after the accruals step. Decision 133 and discovery answers 27–29 cover
the workflow, ownership of final results and later corrections. Apply the
verified-transit rule from the reconciliation decision.

- Run the checks for a completed month without committing a close. Cover
  the company and its active Locations together. Finance records the nine
  steps under §10.7 with reviewer, due date, evidence and time. The target
  for P&L review is the seventh of the next month. Retain earlier reviews.
- Require bank coverage and all registered statements. Check balances,
  changes to matches, unresolved payments, disputed expenses, signed work
  awaiting job costing, payroll, compensation and accruals. An unsettled
  ACH needs verified transit evidence with matching reference, amount and
  Location. Keep an active owner and clearing date. Overdue transit blocks
  close. Require separate explanations for unmatched internal bank items.
- Finance requests any GM exception decisions by Location. Each request
  needs an independent Location Manager's evidence. This cannot override a
  blocking check. Finance records completion when there are no exceptions.
- Compare profit after corporate overhead with the shared QuickBooks
  accrual net income, using the same sign as Reports. If a current shared
  snapshot is unavailable, Finance enters and cites the month’s company
  report. Require an exact signed explanation for a nonzero difference.
  When there is neither imported payroll nor a payroll estimate, require
  explicit confirmation that no employee payroll was incurred.
- Finance closes on the reviewed data only. Recheck the source figures
  and checklist revision under lock. Preserve encrypted results for the
  company and each Location. Use them in the P&L, prior comparisons and
  downloads. Keep supporting records and forecasts live.
- No reopening. Prevent backdated accruals, reversals and replacement
  statements. Preserve follow-up for verified transit. Recognize newly
  approved late overhead and non-project payroll changes once in the
  current month, linked to the source and original period. Project costs
  follow the existing close and reclose rules. QuickBooks remains the
  formal ledger. Closing Backoffice sends no accounting writes.

### Monthly close dependency approval (2026-12-28)

Jacob approved the five compatible PHP updates identified by the branch
audit, a full retest and staging after the checks pass. Keep existing
constraints and audit thresholds. Production remains separate.

## Historical QuickBooks import (2026-12-28)

Jacob approved catching up from October 2026 across the original
Albuquerque, Four Corners and parent files. Preserve the original IDs,
prevent duplicates, flag potential transfers and let Finance classify
transactions in Backoffice. Pending reviews belong in daily work.

Use the shared Finance boundary for this import. Each company code in
the normalized file must stay stable. Keep the original company, record
type and transaction ID together. Repeated document numbers and equal
amounts do not establish identity. Preserve decisions and their evidence.
Unresolved classifications block the affected month under the
[monthly close rules](#monthly-close-and-period-locking-2026-12-28).

The historical review does not create a purchase, approve a cost, post
income or prove settlement. The [shared books decision](#shared-books-and-purchasing-foundation-2026-12-23)
still requires sandbox verification before historical cutover. Live
changes to existing ledger postings remain a separate decision.

## Historical import release (2026-12-29)

Jacob approved patching Livewire from 4.4.13 to 4.4.14, retesting and
releasing the historical import to production. Use the private October
through December 28 export in production for review. Keep staging
fictitious. This approval does not authorize posting to QuickBooks,
changing location mappings, approving costs or locking a month.

## Staff workspaces and automation review (2026-12-29)

Jacob approved design phases 5–11 together, including concurrent work,
integration and a verified staging release. Keep the [design direction](#staff-and-homeowner-design-direction-2026-12-28),
one Customer timeline, current role and location boundaries, reporting
definitions, payment evidence, release gates and audit requirements.
Use fictitious records for review. Production remains a separate decision.

Do not turn on new outbound messages, use a new provider, process live
payments or change financial controls. Preserve opt-outs, consent, calling
hours and duplicate prevention. Changes needing a new decision wait for
Jacob while independent work continues.

## Contact Center and Twilio (2026-12-29)

Jacob chose the Contact Center as the next focus. Keep Twilio and design
the dialer with Jacob. Backoffice will take over all of Banana Painting's
calling and texting from Monumental OS, including inbound calls, callbacks
and text replies. Backoffice will connect directly to Twilio and operate
independently of Monumental OS after the transition.

Jacob approved a direct, read-only connection using the **existing shared
Twilio subaccount** for now. Check only the six local lines and their
current routing and Messaging Service. Leave all live operations with
Monumental OS. No number transfers, webhook changes, calls, texts,
automations or production deployment. The toll-free line is separate.

## Contact Center workspace (2026-12-29)

Jacob confirmed the direction for Banana's version of the Monumental OS
Workstation. Setters stay in one window for the shift. The system assigns
one activity at a time, keeps customer history and controls together and
brings up the next eligible activity as work is completed.

Design for new leads, missed calls, incoming text replies, scheduled
callbacks, warm and aged follow-ups, cancelled appointments, rehashes and
estimate bookings. Track response speed, time spent and outcomes. Show
when the setter is online, offline, on break or caught up.

Include points, levels, streaks, goals and loot boxes. Setters can open
boxes with an animated reveal, save them in inventory and review past
prizes. Rewards must not interrupt calls or unfinished wrap-up.

## Contact Center activity list (2026-12-30)

Jacob approved the activity list, the order below and starting the
activity engine. When a setter finishes, serve the next eligible activity
in this order. Finish active work before advancing.

1. New leads, newest first.
2. Missed calls, oldest outstanding first. Group repeat calls.
3. Incoming text replies, oldest unanswered thread first.
4. Assigned scheduled callbacks, oldest due date first.
5. Warm follow-ups, most overdue first.
6. Cancelled appointments, most recently returned first.
7. Rehashes, most recently returned first.
8. Aged follow-ups activated by management.

Booking an estimate happens in place. A reply, saved call outcome or
booking alone must never cancel a promised callback. Keep the note
visible and require the setter to explicitly resolve or reschedule it.
Completing a reply activity leaves the shared Inbox thread open. Preserve
the existing call queues, permissions, calling hours and lifecycle rules.
Reward criteria and live Twilio traffic remain separate.

## Contact Center auto-dial (2026-12-30)

Jacob approved automatic dialing with a configurable countdown and a
Pause button like Monumental. Each newly assigned call gets a fresh
countdown. Pause leaves this call ready for manual dialing. The next call
uses the configured delay. Text replies, breaks and unfinished outcomes
never start calls.

In practice, use Monumental's three-second default and zero for manual
dialing. Keep the delay in the versioned company calling rules. Live
calling and texting stay with Monumental until a separate switch.

## Contact Center after-call work (2026-12-30)

Jacob wants about one minute of after-call work for every dial. In the
practice workspace, start a 60-second timer at hang-up, including on
unanswered calls. Keep the same customer open for notes, booking and the
outcome. Saving the outcome early finishes the activity. If time runs
over, show the overage and wait for the setter to finish. Preserve the
explicit callback decision and any break requested for after wrap-up.

## Setter workspace layout (2026-12-30)

Jacob chose estimate availability as the default panel. Keep performance
and gamification in a compact strip. Place the customer and project on
the left, the conversation and call controls in the middle and booking,
scripts and shift details on the right. Preserve notes and outstanding
callback promises while using those tools.

Include Painter for a Day for eligible small jobs. Follow sections 8 and
the scheduling rules in the product architecture. Offer whole days apart
from estimate visits. The practice workspace simulates a hold and the
standard deposit. Live availability, money, reward awards and the Twilio
transition remain separate.

## Setter qualification and coverage (2026-12-30)

Jacob wants qualification in the workspace to guide the choice between
an estimate and Painter for a Day. Include leads that arrive with only
name, email and phone, such as a Facebook form. Let the setter collect the
job address during the conversation and check it against all active
locations and their territories, regardless of the location currently
selected. Keep routing and assignment permissions intact. See the
[qualification questions for review](review/current.md#setter-qualification--for-review).

## Location and territory assignments (2026-12-30)

Jacob confirmed that New Mexico is one operating location. Its territories
include Albuquerque, Santa Fe, Durango and Farmington. A location can have
many territories. Assign GMs to locations, and sales reps and project
managers to territories. A sales rep can cover multiple territories.

The setter's property lookup must identify the serving location and
territory across all active locations. A state line does not define an
operating location. Coverage alone grants no access or reassignment rights.
Decision 43 describes the original location-only lookup. Jacob approved
the four [ZIP lists](review/current.md#new-mexico-zip-assignments) and the
Territory Manager and dialer integration. The initial 68 ZIPs all have
full service. Keep the existing New Mexico location identity.

## Territory coverage rules (2026-12-30)

Jacob confirmed full service for Santa Fe as its own territory under
New Mexico. Discard Monumental's large-jobs-only restriction for Santa Fe
in Backoffice. Both estimates and Painter for a Day follow their usual
qualification and availability rules there.

Territory Manager lets a GM or higher choose Full service or
Large jobs only for an individual territory within their authority.
The restriction applies to the whole territory. Jacob approved using the
existing Large project size for restricted territories. Only estimates
qualify there. No separate dollar threshold is needed.

Use the existing service area ZIP rows for territory membership. Keep
the previous location rules where no territories have been set up.
In a managed location, new appointment bookings require a unique active
match for the saved property and a sales consultant on its territory
roster. The queue's temporary ZIP preview cannot reroute or edit a lead.

The practice booking panel shows Estimate and Painter for a Day side
by side, including on the first Facebook inquiry. Setters can preview
whole days before qualification. A hold requires a small eligible job.
When the sample does not already establish brush work, the setter confirms
the scope and the customer's expectations. Cabinet work and large-job-only
territories remain ineligible. Practice holds and deposits stay simulated.

## Automatic sign-in on the local workstation (2026-12-30)

Jacob wants the local Herd development site to open without typing
credentials. Enable it only through a private setting on his local machine.
The local site uses one configured, verified, active Owner with no pending
invitation or two-factor setup. Keep password confirmation, normal access
checks, impersonation safeguards and explicit sign-out. Staging and
production keep their existing sign-in requirements.

See [the local sign-in conditions](security-notes.md#local-owner-sign-in).

## One setter workspace on dev (2026-12-31)

Jacob wants to exercise the actual Call Queue on the local development
site. Develop and review setter features there. Retire the separate
practice entry point. Do not carry simulated bookings, deposits, calls,
texts or rewards into customer records. Use fictional leads saved through
Backoffice on dev. Keep the normal permissions, holds, calling hours,
callback promises and audit history. The Monumental routing decision
still stands. The phone payment and guided explanation for Painter for
a Day belong in the actual sales path described in section 8.

Jacob confirmed that dev should reflect what staff will see when the
same build ships. Use the same workspace and navigation in both places.
Keep territory setup in Company → Locations → Territories. The queue
shows the coverage result. Keep local data and outbound actions isolated.

## Setter qualification and Painter for a Day checkout (2026-12-31)

Jacob wants qualification and the Painter for a Day sale in the actual
setter workspace, including what the setter says and how to collect the
deposit over the phone. Keep section 8, decision 133 and the verified
payment rules. The [checkout review](review/current.md#qualification-and-painter-for-a-day-checkout)
lists the review steps. This does not authorize changing
Monumental routing or taking live payments on dev.

Jacob approved a configurable customer day price per operating location.
All four New Mexico territories use the New Mexico price. GMs manage
availability for individual painters. Hold the selected painter-day for
five minutes by default. Keep the hold duration configurable under
section 8.4.

## QuickBooks deposit choices (2027-01-01)

Jacob chose QuickBooks Payments. The setter can text a secure QuickBooks
invoice link while staying on the line or key a card into QuickBooks by
phone. The customer must authorize the chosen method. Use the same deposit
invoice and check the processor receipt before promising the date.
Manual card entry stays inside QuickBooks, with call recording and
transcription off. Keep Monumental routing and its read-only connection
unchanged. The first checkout collects the standard 75% deposit. No new
discount, waiver or final charge authority is implied.

## Future decisions already constrained by the brief

- New estimates have one base scope and any number of selectable extras.
- Accepted proposals are stored as versioned snapshots.
- Projects carry several narrow states (sales, production, payment), not one
  combined status.
- Customer-visible information is opted in field by field, never by default.
- Customer uploads use private storage.
