# Recovery Procedure

**Production recovery remains unproved.** Written on 2026-11-01 (step 30c-3).
[Decision 217](decisions.md) deferred the drill. No production restore was
performed during the 2026-12-18 Phase 1 review. Treat these steps as untested.

The incident instructions cover production only. Staging has a separate
hourly backup policy with seven copies and failure alerts (2026-12-23).
For the [second-operator exercise](#second-operator-exercise)
use a disposable local checkout and simulated failures only.

## Who does what

- **Jacob decides and presses each button.** Nothing is restored without him
  saying so.
- **The implementation agent reads and advises:** it can read production's
  backups and deployments in Forge, helps work out the time to go back to,
  and checks the result. It does not change production.
- **All times are UTC,** which is what the server and its commands print.
  Eastern is four or five hours behind it.

## Q04 — Evidence and pending drill

At 22:19 UTC on 2026-12-18, a read-only Forge check confirmed hourly production
database backups, retention configured for 720 backups and failure notification
enabled. The three most recent backups showed success. The latest completion
was at 22:00:12 UTC. This snapshot leaves restoration, point-in-time replay,
file recovery and notification delivery unverified.

**Proposed limits for total server loss, pending Jacob's decision.** Recover
to within one hour of the failure (recovery point objective) and resume
critical work within four hours (recovery time objective). Agree separate
loss and downtime limits for a bad write, a lost file and a lost bucket.
The whole-server estimate below exceeds four hours. Time the full exercise
and address that gap before claiming the target.

**Isolated rehearsal, pending authorization.** Jacob approves the destination,
access, any costs and the exercise before it begins. He controls the restore.

1. Verify the destination is isolated from all live databases and buckets.
   Disable outbound connections, scheduled work, workers, mail, webhooks and
   accounting writes. Stop if the destination or isolation is uncertain.
   Never use the live Forge Restore button for this rehearsal.
2. Restore an authorized backup on the isolated destination and rehearse
   replay to a chosen point using copies of the logs. Recover a sample file
   and prove that the application can read an isolated copy of a secondary
   file backup. Do not change the live file stores.
3. Compare the expected cutoff, record counts, balances, audit sequence,
   signed agreements and private file access. Confirm that no pending send
   or accounting operation was replayed. Have a second operator follow the
   procedure under Jacob's supervision.
4. Record elapsed time from simulated failure to usable service, actual data
   gap, discrepancies, fixes and verified cleanup. Keep restored data and
   raw logs out of Git. Update this procedure and retest failed steps.

The remaining incident instructions are for an actual recovery under
Jacob's direction. Do not follow them against production to test a backup.

## First, which problem is it?

| What happened | What to do | Potential loss, subject to verification |
| --- | --- | --- |
| One file was deleted | "One file", below | Depends on version and copy availability |
| A wrong change or a bad deploy, and the server is fine | "Back to a chosen minute", below | Everything after that minute |
| The database is damaged and the server is fine | "Back to a chosen minute", to just before the damage | Everything after that minute |
| The whole server is gone | "The whole server", below | Changes since the latest usable backup if the change log is lost |
| The main file bucket is gone | "The file bucket", below | Files absent from the verified copy |

**A restore replaces the whole database,** for everyone, at every Location.
For one wrong record, correct that record in Backoffice instead.

## Back to a chosen minute

**Forge's Restore always writes over the live database.** It goes back to the
hour; the change log then brings it forward to the minute. The change log is
MySQL's own record of every change, kept 30 days on the server's disk.

### 1. Stop and write down the times

Work out the **chosen minute**: the last moment the data was right. Change
nothing else yet.

### 2. Close the site

In the site's Commands tab, run `php artisan down`. Confirm the maintenance
page. Separately pause scheduled runs, workers and outbound integrations.
Account for work already in progress. Verify writes and sends have stopped
before continuing. Keep them paused through reconciliation in step 7.

### 3. Take a backup of how things are now

Use Forge's manual backup and wait for it to succeed. This is the way back if
the restore makes things worse. It is **not** the backup to restore from.

### 4. Restore

Find the last successful backup taken **before** the chosen minute. Press
Restore on it and wait for Forge to finish.

### 5. Bring it forward to the chosen minute

**Historical recipe, unverified.** Do not run this on a live database.
First prove the backup boundary, event order and cutoff with copies in
the approved isolated rehearsal. Stop if the boundary is unknown.

Skip this if the backup is already the moment wanted.

In a recipe run as root, on `backoffice-production` only, set `START` to five
minutes before that backup and `STOP` to the chosen minute:

```bash
#!/bin/bash
set -o pipefail
START='YYYY-MM-DD HH:MM:SS'
STOP='YYYY-MM-DD HH:MM:SS'
cd /var/lib/mysql
{ echo "SET SESSION rbr_exec_mode=IDEMPOTENT;"; mysqlbinlog --start-datetime="$START" --stop-datetime="$STOP" --database=banana_backoffice binlog.[0-9]*; } | mysql && echo "Put back to $STOP"
```

The original proposal overlaps the backup by five minutes. That overlap
has never been proved safe. **`STOP` must precede step 4** to exclude
the restore itself.

### 6. Confirm

- The result ends "Put back to" and the chosen minute.
- Someone who knows the data checks the last thing that should be there, and
  the first thing that should not.

### 7. Before opening

1. Confirm the release and schema match. Preserve the operation receipts
   and invoice references introduced in migration 133. For populated
   receipts follow the [Q05 forward-fix guidance](quality-plan.md).
2. Review pending jobs, completed work and changes since the cutoff against
   the pre-restore backup and the provider's history. Even an empty jobs
   table can hide a lost receipt. Scheduled payment sync can send writes.
   Have Finance reconcile invoices, payments and email attempts by location.
   Keep unresolved work paused and escalate discrepancies to Jacob.
3. Resolve restored scheduler locks only after confirming no work is running.
   With Jacob's go-ahead, reopen with `php artisan up`, verify sign-in and
   a recent Lead, then resume reconciled services. Run
   `php artisan backoffice:production-check --no-interaction` and verify
   fresh heartbeats and the next backup below.

### 8. Afterward

- **Tell staff** what was lost, so it can be entered again.
- **The Audit Log goes back too,** so what was lost is not in it. Write down
  what happened and when.
- **QuickBooks.** Investigate a failed read using the escalation path below.
  Verify the location and company before any authorized reconnection.
- **Emails, payments recorded elsewhere and signed agreements** that happened
  after the chosen minute happened in the world, even though Backoffice no
  longer shows them.
- **Files** uploaded after the chosen minute can remain unattached in the
  bucket. Verify the owner and job before reattaching them.

### If it fails partway

- **Restore or replay fails.** Keep the site closed. Assume a partial
  write. Record the failed stage, UTC time and redacted error. Have Jacob
  and the implementation engineer verify a clean recovery point before
  any retry. Never resume replay on an uncertain database.
- **The result is wrong, or worse than before:** restore the backup from step
  3, and stop to think.
- **Backups will not restore at all:** download the newest one from the
  backup bucket and load it by hand, as in "The whole server".

Keep the site closed until the result is confirmed. A closed site is an
inconvenience; new work on top of a wrong database is much harder to undo.

## One file

Check when the attachment was removed. The nightly purge targets files
removed more than 30 days ago. Check the original object first. After a
purge check retained versions promptly using "Restoring a file" in
[security-notes.md](security-notes.md).

## The whole server

**Not rehearsed.** Rebuilding a server is estimated to take about half a day.
Measure it separately from a database-only restore.

1. Build a new server from the setup guide (step 30b), with one change: paste
   the saved Environment from the password manager. **It must keep the same
   `APP_KEY`:** with a new one, two-factor sign-in and QuickBooks's connection
   cannot be read.
2. Download the newest backup from `banana-backoffice-production-backups`.
3. Load it as root: `gunzip -c banana_backoffice.sql.gz | mysql`.
4. Deploy under maintenance, enable the change log and configure hourly
   backups. Keep traffic, workers, outbound sends and the scheduler paused.
5. Follow "Before opening" above before routing traffic and resuming work.
   Then follow "Afterward".

## The file bucket

Wasabi copies each new file to `banana-backoffice-copy`, in another region,
within minutes, and never copies a deletion.

**Not rehearsed:** only one test file has been checked in the copy, and
Backoffice has never run from it. To switch, change the `FILES_` settings in
Forge's Environment to the copy's bucket, region and endpoint, with a key that
can read and write it, then run `php artisan optimize`. The delete-only key
cannot do this: make a new one.

## Monitoring backups and scheduled work

The read-only `backoffice:health-check` command needs a monitor independent
of the scheduler it checks. The command reads local heartbeats and evaluates
the supplied backup observation. An operator still needs to connect an
independent monitor, designate an alert recipient and verify delivery. Forge
failure email alone does not cover a backup schedule that stops running.

On each check, read the latest completed backup result directly from the
provider. Supply `success` or `failed` and the latest successful completion
time in UTC, to the second. The example uses the historical observation
above. Replace the timestamp with the actual value each time. Never
substitute the current time or pass credentials on the command line.

```bash
php artisan backoffice:health-check --backup-status=success --backup-completed-at=2026-12-18T22:00:12Z --no-interaction
```

If the latest backup failed, pass `--backup-status=failed` even if the
prior success was recent. If status is unavailable, omit the observation
and alert on failure. Run the monitor often enough to catch a stopped
queue tick, for example every minute. Alert on a nonzero exit, a timeout
or a missed monitor run. The command sends no notifications itself.

| Check | What requires attention |
| --- | --- |
| Queue tick | Missing, unreadable, future or more than five minutes old. Check the scheduler and logs. |
| QuickBooks payments, when configured | Missing, unreadable, future or more than 30 minutes since a fully successful check. Inspect sync failures before retrying. A partial failure returns nonzero and leaves the last success unchanged. |
| Hourly backup | Missing, invalid or failed result, invalid or future completion time, or more than 90 minutes since the last success. Inspect Forge immediately. |

The 90-minute threshold is an alert threshold. Actual recoverable data
loss depends on the available backup and logs. The command tests cover
stale timers, failed, missing and stale backups and partial payment checks.
Before relying on the monitor, exercise these cases in isolation and verify
that the designated person receives the alert and can diagnose it.

Use `php artisan backoffice:production-check --no-interaction` to check
the database change log setting and review the manual checklist. Rehearse
recovery again after changes to the server, MySQL or Forge backups.

## Second-operator exercise

**Q14b, 2026-12-19.** The written steps were compared with the CI setup,
example environment, scheduler, commands and
[health-check tests](../tests/Feature/Console/Commands/HealthCheckTest.php).
The [automated rehearsal](quality-plan.md#q14-operating-evidence) used
Node 24 and offline caches. An independent human operator still needs to
complete this exercise unaided. Before starting, confirm with Jacob who
will receive any escalation and where to record redacted incident evidence.
Use fictitious records only. Leave accounting, mail and remote storage
services disconnected.

1. **Prepare.** Use a fresh disposable checkout outside any served folder,
   PHP 8.4 with SQLite, Composer 2 and Node 22 with npm. Start in the
   project root without inherited application or database settings,
   cached configuration, workers or scheduler. Copy `.env.example` to
   `.env`. Keep local SQLite, local files, log mail, customer mail disabled
   and provider credentials empty. Create an empty `database/database.sqlite`.
2. **Verify isolation.** Run `composer install --no-interaction`,
   `npm ci`, `npm run build` and `php artisan key:generate --no-interaction`.
   Run `php artisan config:show database.connections.sqlite.database --no-interaction`.
   Stop unless it names that exact disposable file and neither `DB_URL`
   nor an external connection overrides it.
3. **Check setup.** Run `php artisan migrate --no-interaction`,
   `php artisan migrate:status --no-interaction`, then
   `php artisan db:seed --class=LocalDemoSeeder --no-interaction` once.
   Expect no pending migrations. Confirm three locations and seven demo
   users with `php artisan db:show --counts --no-interaction`.
4. **Reproduce a missed sync.** Run
   `php artisan backoffice:health-check --no-interaction`. Expect a nonzero
   exit for the missing queue tick and backup observation. Unconfigured
   QuickBooks skips the payment check. Leave credentials blank and run
   `php artisan test --compact tests/Feature/Console/Commands/HealthCheckTest.php`.
   Expect the suite to pass. In its **stopped payments** case, a current
   tick and valid backup isolate the failed payment check at 30 minutes
   and one second. In the partial sync case identify the last successful
   timestamp and explain why the failed run leaves it unchanged.
5. **Report and clean up.** Explain the response below. Record the revision,
   UTC start and finish, expected and actual results, diagnosis, escalation,
   assistance needed and cleanup in the private exercise record. Remove
   only the disposable checkout. Repeat any failed step after correction.
   Live alert delivery and actual restoration require separate evidence.

### Diagnose and escalate

- **Both timers stale.** Ask the implementation engineer to check scheduler
  execution each minute, deployment or maintenance interruptions, server
  time and database access. If only the payment timer is stale, inspect the
  15-minute payment run, last full success, partial failures, affected
  locations and connection status. Review logs privately. Never run
  `backoffice:quickbooks-payments` as a probe. It can send accounting writes.
- **Missing profit and loss.** Check the separate daily `backoffice:quickbooks`
  run at 04:30 in the company's display time. Review per-location warnings
  even on exit zero. Payment health does not cover that read.
- **Escalate.** Give the implementation engineer and affected Finance team
  the environment, UTC times, location, affected operation IDs and redacted
  symptoms. Notify Jacob immediately for backup failure, suspected loss,
  duplicate activity or a need for production intervention. Finance compares
  provider history before any retry. Follow the
  [invoice email rules](permission-model.md#checking-an-uncertain-invoice-email-2026-12-18).
  Leave uncertain items blocked. Confirm the next successful run and
  reconcile affected records before closing the incident.
