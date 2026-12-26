# Database schema lifecycle

Schema versions are independent of the application `VERSION`. The fresh-install
SQL records versions 1 and 2 in `phurl_schema_migrations`: version 1 is the foundational modern Phurl-ng schema, version 2 adds moderation history. Neither is the historic Phurl database.

## Preflight and upgrade

Only adopt a retained **modern Phurl-ng** database initialized from the
immediately preceding, hardened schema. This command is not an import utility
for historical Phurl installations, and does not alter or migrate their data.
Use the separate [data-only historical import](import-legacy-242.md) for archived Phurl 2.4.2 records; it is not schema adoption.

1. Verify the exact application revision producing the retained volume. Stop
   public traffic and other application/worker processes before applying schema
   changes. Take a consistent database backup using MariaDB's supported backup
   tools, record its matching application revision, and verify restore to an
   isolated database. Keep the backup and its credentials private.
2. Use an isolated restored copy first. The migration CLI reads the same
   `PHURL_DB_*` configuration (including password-file support) as the app.
   A dedicated operator can use temporary appropriately privileged DB credentials.
   It needs permission to read table metadata and data, create migration tables, and insert their markers. Never pass credentials as CLI arguments.

   Native: `php scripts/migrate.php --check`

   Docker (after building the candidate app image, with DB available but public
   traffic stopped): `docker compose run --rm --no-deps app php /opt/phurl/migrate.php --check`

   Exit status **0** means current schema, **2** means recognized schema needs an upgrade (unversioned requires explicit adoption), **1** means a refusal or error. The check
   compares expected tables, column types/nullability, case-sensitive identifier
   collations, indexes and unsupported constraints/triggers. It is not proof of
   data provenance or proof that an arbitrary historical database is compatible.
3. Only after verified backup, rehearsal and explicit confirmation of its
   provenance, adopt a recognized unversioned schema:

   Native: `php scripts/migrate.php --apply --adopt-unversioned`

   Docker: `docker compose run --rm --no-deps app php /opt/phurl/migrate.php --apply --adopt-unversioned`

   For an already-versioned schema, use `--apply` without `--adopt-unversioned`. This creates only additive migration tables and version rows; existing application records are unchanged. Run `--check` again and verify login, create/redirect,
   password-protected links, retained statistics and reserved deleted aliases
   before allowing traffic. Repeating `--apply` succeeds without changes once
   the current version is present.
4. New installations use the provided fresh SQL; no adoption is needed. Do
   not replay the initialization SQL over a populated database.

There is no startup auto-migration. MariaDB DDL commits implicitly: if a
migration is interrupted, check again and inspect results before retrying. An
empty migration table from interruption of version 1 can be adopted explicitly
after the same preflight. A newer, unknown or inconsistent version, changed
schema or missing table is refused rather than silently repaired. Do not edit
version rows to bypass validation. If an error cannot be understood, stop,
restore the matched application revision and verified database backup, and
rehearse a corrected migration. A binary rollback alone cannot guarantee a
database rollback.

## Adding subsequent migrations

Keep a frozen prior-schema fixture, use monotonic ordered identifiers and
validate each migration's source/target version. Prefer small additive changes
that are safe to retry across DDL implicit commits; explicitly document
backfill, verification and rollback procedures. Record a version only after
validating its expected postconditions; do not discard or renumber history.
Update both the fresh schema and runner contract together and cover retained
data, fresh initialization, reruns, interruption and mismatch refusal in CI.
Existing application records (identifiers, ownership, credentials, alias
tombstones and statistics) must survive synthetic upgrade tests.

### Runner and migration files

The CLI is a thin adapter for `scripts/schema/runner.php`; the immutable
version definitions are in `scripts/schema/migrations/NNNN-name.php`.
The immutable file `0001-baseline-phurl-ng.php` preserves the original v1
application table and metadata contract. Do not edit an already released
version: add the next contiguous version with a new descriptive name.
The fresh SQL must still match the latest target exactly.

Each file returns a `Phurl\Schema\Migration` with:
- Version and name matching the filename. The runner validates contiguous
  catalogue and stored history before trusting any stamp.
- A target-manifest closure using the previous immutable target contract.
- A pending-state verification closure that distinguishes valid source
  schema and explicitly recognized interrupted DDL from unknown drift. For
  purely additive migrations, `Inspector::verifyAdditivePending()` accepts
  new tables only when they match the target and are empty. Altering a
  table or backfilling data requires a dedicated precondition and restart
  strategy rather than the additive helper.
- An explicit apply closure with retry-safe, bounded changes. The shared
  runner verifies the full target and stamps the version after it succeeds;
  migration definitions must never stamp their own version.

The shared runner accepts a dedicated, exception-mode PDO connection, database
and table prefix; it returns status, current/target versions and a message,
or throws on refusal/error. Default invocation is read-only. No request data
controls the migration catalogue or SQL identifiers. UI callers must
independently enforce operator authorization, explicit maintenance and backup
confirmation, avoid showing database exception details, and never invoke a
shell. There is no automatic startup migration.

Both container app images package these files outside the document root at
`/opt/phurl/schema/`; the normal CLI location remains unchanged. Synthetic
catalogue tests and an isolated multi-step fixture exercise real ordered DDL
without introducing test-only versions into the shipped catalogue.

## Version 2: reversible administrator moderation

The numbered file `0002-link-moderation-events.php` preserves the original
version 2 table and stamp. The shared runner verifies the exact v1 or
recognized empty partial-v2 contract, stamps v2 only after full schema
verification, and never changes the baseline migration.

Version 2 adds only `link_moderation`, an append-only event table. It upgrades recognized version 1 with `--apply` after backup and stopping application traffic. Unversioned modern installations require `--apply --adopt-unversioned` and advance through both versions. An empty table created during an interrupted v2 migration can be resumed; an unexpected populated table without the v2 stamp is refused. Do not downgrade to an earlier app: it does not enforce quarantine. Restore a verified backup only under maintenance and account for moderation events created after the backup.

Use Site Administration → Link moderation and enter an exact code or alias. Review the destination as plain text, enter a reason and confirm quarantine or reactivation. Both operations leave the original owner, password, expiry and click count untouched. Quarantine hides destination access and statistics for both alias and code; expired and deleted links do not become active merely from reactivation. A permanent deletion preserves the previously recorded moderation audit while preventing reactivation. Do not include personal information or secrets in audit reasons; establish a local access/retention policy before public deployment. The latest 100 events for a link are displayed to administrators; no automatic deletion is introduced. Public report intake, appeals, automatic provider-based moderation, and audit retention controls remain open in #32. Quarantine is link-specific, not a site-wide destination ban. Default duplicate reuse of a matching, quarantined unprotected link returns HTTP 403 / code 12 rather than reporting a successful short link. Explicit new aliases/modes remain separate links, subject to other configured controls.

### Runtime startup guard

This v2 app image refuses to serve until the read-only schema preflight
returns 0. An unversioned or v1 database needs an explicit migration with
traffic stopped and a verified backup; absent or inconsistent moderation
history is a blocker, not an invitation to bypass the guard. Use a one-off
Compose app command overriding the default server CMD to run the documented
migration CLI. Restart only the matching app after the check passes. Do not
downgrade to an app that ignores moderation events or expose a restored
instance before reconciling any later moderation decisions.
