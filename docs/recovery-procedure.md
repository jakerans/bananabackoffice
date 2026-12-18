# Recovery Procedure

**Production recovery remains unproved.** Written on 2026-11-01 (step 30c-3).
[Decision 217](decisions.md) deferred the drill. No production restore was
performed during the 2026-12-18 Phase 1 review. Treat these steps as untested.

This covers production only. Staging is not backed up (decision 216).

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

| What happened | What to do | What is lost |
| --- | --- | --- |
| One file was deleted | "One file", below | Nothing |
| A wrong change or a bad deploy, and the server is fine | "Back to a chosen minute", below | Everything after that minute |
| The database is damaged and the server is fine | "Back to a chosen minute", to just before the damage | Everything after that minute |
| The whole server is gone | "The whole server", below | Up to an hour, since the change log goes with the server |
| The main file bucket is gone | "The file bucket", below | Files from the last few minutes |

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

In the site's Commands tab, run `php artisan down`. People see a maintenance
page, and the scheduler and queue stop, so nothing is sent or written while
the database changes.

### 3. Take a backup of how things are now

Use Forge's manual backup and wait for it to succeed. This is the way back if
the restore makes things worse. It is **not** the backup to restore from.

### 4. Restore

Find the last successful backup taken **before** the chosen minute. Press
Restore on it and wait for Forge to finish.

### 5. Bring it forward to the chosen minute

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

`START` is early on purpose: the backup does not record exactly where in the
log it was taken. The first line makes the overlap harmless. **`STOP` must be
before step 4,** or the restore itself would be replayed.

### 6. Confirm

- The result ends "Put back to" and the chosen minute.
- Someone who knows the data checks the last thing that should be there, and
  the first thing that should not.

### 7. Before opening

1. Run `php artisan cache:clear`. The restored cache can hold the scheduler's
   old locks, which would stop its jobs for a time.
2. **Look at what is waiting to be sent:**
   `php artisan tinker --execute 'echo DB::table("jobs")->count().PHP_EOL;'`.
   Anything above zero was already waiting at the chosen minute, and may send
   an email or a message a second time. Ask the agent before going on.
3. Run `php artisan up`, then sign in and open a recent Lead.
4. Run `php artisan backoffice:production-check`.

### 8. Afterward

- **Tell staff** what was lost, so it can be entered again.
- **The Audit Log goes back too,** so what was lost is not in it. Write down
  what happened and when.
- **QuickBooks:** if a nightly read fails afterward, the restored connection
  is out of date. Reconnect in Settings > Integrations.
- **Emails, payments recorded elsewhere and signed agreements** that happened
  after the chosen minute happened in the world, even though Backoffice no
  longer shows them.
- **Files** uploaded after the chosen minute stay in the bucket, unattached.
  They do no harm, and can be attached again.

### If it fails partway

- **The Restore fails:** the site stays closed. Press Restore on the same
  backup again; a failed attempt leaves nothing that a full one will not
  replace. If it fails twice, try the backup before it.
- **Step 5 fails:** the database is still at the backup's hour, which is
  whole. Send the agent what the recipe printed. Run step 4 again before
  retrying, so the replay starts from the same place.
- **The result is wrong, or worse than before:** restore the backup from step
  3, and stop to think.
- **Backups will not restore at all:** download the newest one from the
  backup bucket and load it by hand, as in "The whole server".

Keep the site closed until the result is confirmed. A closed site is an
inconvenience; new work on top of a wrong database is much harder to undo.

## One file

Follow "Restoring a file" in [security-notes.md](security-notes.md). A removed
file can be brought back for 30 days.

## The whole server

**Not rehearsed.** Rebuilding a server is estimated to take about half a day.
Measure it separately from a database-only restore.

1. Build a new server from the setup guide (step 30b), with one change: paste
   the saved Environment from the password manager. **It must keep the same
   `APP_KEY`:** with a new one, two-factor sign-in and QuickBooks's connection
   cannot be read.
2. Download the newest backup from `banana-backoffice-production-backups`.
3. Load it as root: `gunzip -c banana_backoffice.sql.gz | mysql`.
4. Deploy, turn on the scheduler and the change log, set up hourly backups,
   and point `app.bananapainting.com` at the new server.
5. Follow "Before opening" and "Afterward" above.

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
