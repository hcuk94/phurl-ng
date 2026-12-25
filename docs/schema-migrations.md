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

### Runner and migration files

The CLI is a thin adapter for `scripts/schema/runner.php`; the immutable
version definitions are in `scripts/schema/migrations/NNNN-name.php`.
The current file `0001-baseline-phurl-ng.php` preserves the original v1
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

## Optional administrator migration screen (supported Compose only)

The supported runtime refuses to start normal PHP-FPM when the read-only
schema preflight does not pass. Site Administration also displays the schema
status when the normal application is running. The offline CLI remains the
recommended path for diagnosing drift or unfamiliar history.

A special **operator-enabled, private** maintenance screen is available for
known pending versions. This is not an online upgrade endpoint and is never
reachable through the normal site's routes. It requires Docker Compose
2.24.4 or newer (for the explicit override of ports and secrets). Do not use
this mode on a publicly exposed host port or via the site's public proxy.

1. Stop public/reverse-proxy traffic, normal app/web containers and any
   other writers (workers, scheduled jobs or external application instances).
   Take and verify the backup and rehearse the upgrade as above. Use the same
   reviewed code revision, directory, Compose project and retained database
   volume. Do not initialize a fresh volume or replay fresh schema SQL.
2. On the isolated installation, arrange a short-lived database account
   with the permissions required by the reviewed migration and authentication
   checks, limited to this database. It needs read access to all app metadata (including visibility of triggers)
   and tables, the auth-attempt counter's normal read/write permissions, and
   the specific DDL/DML privileges needed by the pending version. For the
   baseline it needs to create and insert into the migration metadata table.
   Do not use the root account or the normal app account, or grant extra
   migration privileges to the normal app account as part of enabling the UI. Supply the username and path to
   the secret file locally; keep it outside the build context or under the
   ignored secrets/ directory, in an owner-only directory and readable
   by the unprivileged container user (the same secret-file protection as the
   normal Compose stack). Never put the password in the browser, shell
   arguments or repository.

   ```sh
   # Set these locally to your actual temporary account and protected file:
   export PHURL_MIGRATION_DB_USER=phurl_upgrade_operator
   export PHURL_MIGRATION_DB_PASSWORD_FILE=/absolute/protected/migration-password
   # Use the same Compose project and DB volume as your isolated installation.
   docker compose stop web app
   docker compose -f compose.yml -f compose.migration.yml up -d --build --no-deps --wait app web
   ```

   The overlay **replaces** the ordinary app/web services with restricted
   maintenance services on a separate frontend network (no normal proxy
   network attachment). The database service and its volume are untouched.
   Inspect `docker compose -f compose.yml -f compose.migration.yml ps` and
   verify only the maintenance backend is bound to 127.0.0.1 on the chosen
   port (default 18081, configurable with PHURL_MIGRATION_BIND_PORT).
   Use `http://localhost:18081/` on the host, or a trusted SSH local port
   forward from your workstation (for example
   `ssh -N -L 18081:127.0.0.1:18081 operator@your-private-host`).
   Do not expose this port to your LAN/Internet or proxy it publicly.
   The maintenance UI accepts only localhost/127.0.0.1 hosts, uses an
   independent short-lived Secure, HttpOnly session and CSRF-protected forms.
   Loopback HTTP is solely for the local/SSH-tunnel endpoint, not normal sign-in.
3. Sign in using an existing non-suspended Phurl administrator. The screen
   displays only a known schema's version and whether migration is needed.
   Confirm the backup, restore rehearsal, stopped writers and (for
   unversioned adoption) modern schema provenance, and re-enter the current
   administrator password to explicitly run pending migrations. This uses
   the very same in-process runner and database advisory lock as the CLI;
   no shell command, arbitrary migration selection or automatic DDL on a GET.
   If a check refuses, the backend is unavailable, or the request is
   interrupted, leave ordinary traffic stopped and use the read-only CLI
   to inspect before retrying. The screen cannot establish whether the
   operator's backup or stopped-worker confirmation is true.
4. After the screen reports the current version, sign out and stop/remove
   the maintenance services **without** deleting any volume. Revoke the
   temporary migration database user's privileges and remove its protected
   password file. Return to the original Compose configuration.

   ```sh
   docker compose -f compose.yml -f compose.migration.yml stop web app
   docker compose -f compose.yml -f compose.migration.yml rm -f web app
   # Revoke temporary credentials and securely remove their file separately.
   unset PHURL_MIGRATION_DB_USER PHURL_MIGRATION_DB_PASSWORD_FILE
   docker compose run --rm --no-deps app php /opt/phurl/migrate.php --check
   docker compose up -d --build --no-deps --wait app web
   ```

   Verify ordinary login, shortening, redirects, protected links and stats
   before restoring traffic. Never use `docker compose down -v` on a retained
   database. A binary-only rollback cannot guarantee a safe schema rollback.

The comparison Apache image and native development server do not expose the
maintenance UI. Use their offline CLI after stopping writers.
