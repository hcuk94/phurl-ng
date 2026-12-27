# Abuse report capacity and explicit retention

The report queue retains at most 10,000 rows. Monitor the total in **Site
Administration → Abuse reports**. A valid report at capacity is refused (503);
there is no Retry-After promise because waiting alone does not free capacity.
Publish an alternative local abuse contact. Resolve reports manually and keep
outstanding pending/reviewed cases, even if old. Report resolution never changes
quarantine state and moderation events are independently retained.

There is **no scheduled deletion**. Set your own retention and access policy;
the example 90 days is not a default or recommendation applicable to every
public instance. The maintenance CLI accepts an explicit minimum age in days
(1–36,500), batches at most 250 fully resolved reports, and requires two
separate actions. Only an authorized database operator should perform this
after rehearsing on a restored copy and verifying a current backup.

1. Stop application writers for the maintenance window. Run the matching
   schema migration CLI's `--check`; the exact v3 schema must be current.
2. Prepare an owner-only private directory (mode 0700) on durable storage,
   outside every HTTP document root. On Compose, mount that directory into a
   **one-off** app CLI container with permissions for the non-root app user;
   never put the archive in the app's temporary filesystem, source checkout,
   published image, CI artifact or logs. Do not grant the normal web service
   access to the archive directory.
3. Run the CLI first with an explicit age and a new absolute filename:

   ```sh
   php scripts/report-retention.php --archive 90 /private/report-archive-001.json
   ```

   In the packaged Apache image the equivalent script is
   `/opt/phurl/report-retention.php`. Use the normal database environment or
   secret-file settings, never a credential on the command line. The command
   exclusively creates a 0600 JSON archive with the selected rows and full
   review/resolution audit; it does **not** delete any database records.
   Existing filenames are refused. No eligible rows is a successful no-op.
4. Verify the archive contains the expected rows and all required audit fields,
   and securely back it up on durable storage under your retention policy.
   Keep private archive copies restricted and encrypted at rest: free-text
   details may contain sensitive data despite warnings. Confirm the database
   and archive belong to the intended installation. Then explicitly prune:

   ```sh
   php scripts/report-retention.php --prune /private/report-archive-001.json --confirm-verified-backup-and-archive
   ```

   The command locks the same settings row used by intake capacity checks,
   validates the archive target, age, each report identity and **all**
   archived fields against its current resolved row, then deletes exactly
   those rows atomically. A missing, altered, duplicate or ineligible record
   refuses the entire batch. It does not remove pending/reviewed cases, alter
   links, or remove moderation events. Retain the archive and verified
   database backup; the CLI deliberately has no archive import/overwrite
   or automatic deletion option. An uncertain failure means inspect the
   database and audit file before retrying.
5. Check the queue count and service health, then resume traffic. Repeat using
   a fresh filename if more capacity is required. If the queue is full of
   unresolved cases, address the backlog rather than deleting them.

The isolated fixtures verify archive-only, unauthorized/mismatching prune
refusal, exact eligible-row removal, retention of younger/unresolved reports
and moderation, and the independent backup/restore rehearsal verifies report
and moderation audit persistence. Do not use real data during release testing.
