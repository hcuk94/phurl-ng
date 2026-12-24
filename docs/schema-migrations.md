# Database schema lifecycle

Schema versions are independent of the application `VERSION`. The fresh-install
SQL records version 1 in `phurl_schema_migrations`: it represents the current
Phurl-ng table layout, not the historic Phurl database.

## Preflight and upgrade

Only adopt a retained **modern Phurl-ng** database initialized from the
immediately preceding, hardened schema. This command is not an import utility
for historical Phurl installations, and does not alter or migrate their data.
Legacy import work is tracked separately (#5).

1. Verify the exact application revision producing the retained volume. Stop
   public traffic and other application/worker processes before applying schema
   changes. Take a consistent database backup using MariaDB's supported backup
   tools, record its matching application revision, and verify restore to an
   isolated database. Keep the backup and its credentials private.
2. Use an isolated restored copy first. The migration CLI reads the same
   `PHURL_DB_*` configuration (including password-file support) as the app.
   A dedicated operator can use temporary appropriately privileged DB credentials.
   It needs permission to read table metadata and data, create the migration
   table, and insert its marker. Never pass credentials as CLI arguments.

   Native: `php scripts/migrate.php --check`

   Docker (after building the candidate app image, with DB available but public
   traffic stopped): `docker compose run --rm --no-deps app php /opt/phurl/migrate.php --check`

   Exit status **0** means current schema, **2** means recognized unversioned
   schema needs explicit adoption, **1** means a refusal or error. The check
   compares expected tables, column types/nullability, case-sensitive identifier
   collations, indexes and unsupported constraints/triggers. It is not proof of
   data provenance or proof that an arbitrary historical database is compatible.
3. Only after verified backup, rehearsal and explicit confirmation of its
   provenance, adopt a recognized unversioned schema:

   Native: `php scripts/migrate.php --apply --adopt-unversioned`

   Docker: `docker compose run --rm --no-deps app php /opt/phurl/migrate.php --apply --adopt-unversioned`

   This writes only a metadata table and version 1 row; existing application
   records are unchanged. Run `--check` again and verify login, create/redirect,
   password-protected links, retained statistics and reserved deleted aliases
   before allowing traffic. Repeating `--apply` succeeds without changes once
   version 1 is present.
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
