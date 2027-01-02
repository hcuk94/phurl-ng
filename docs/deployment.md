# Administrator and deployment guide

Scope: the Phurl-ng 0.1.0 development series using the supplied
[Compose stack](../compose.yml). Do **not** make a preview public, import
historical/user data into it, or treat the following as a production support
statement. Start with the [README](../README.md).

## Expanded local quickstart

On a trusted Linux test host with Docker Engine, Compose, OpenSSL and Git,
use a fresh directory. This example checks out the published dev.11 source
preview at its reviewed commit:

```sh
git clone https://github.com/hcuk94/phurl-ng.git &&
cd phurl-ng &&
git checkout --detach refs/tags/v0.1.0-dev.11 &&
test "$(git rev-parse HEAD)" = 'b7e5025262d31a0f0467278ff1302041c5157f29' &&
test "$(cat VERSION)" = '0.1.0-dev.11' &&
git rev-parse HEAD && cat VERSION
```

Stop if any command fails; do not build a different checkout. For another
reviewed tag, substitute its tag, independently verified commit SHA and expected
`VERSION` together. The remaining quickstart builds this source locally; it does not install
signed, immutable registry images. See the [dev.10 to dev.11 isolated source rehearsal](https://github.com/hcuk94/phurl-ng/blob/v0.1.0-dev.11/docs/dev11-upgrade-rehearsal.md)
for the exact revisions and limitations of the upgrade/rollback evidence.

Use a fresh database volume, not an existing Phurl database. Below,
`short.example.invalid` is a reserved example hostname; arrange trusted local
DNS/hosts resolution and HTTPS on your
test machine before signing in (see HTTPS and proxy configuration below).

```sh
umask 077
mkdir -m 700 secrets
openssl rand -hex 32 > secrets/database_password
openssl rand -hex 32 > secrets/database_root_password
chmod 444 secrets/database_password secrets/database_root_password

cat > .env <<'EOF'
PHURL_ADMIN_USER=testadmin
PHURL_ADMIN_EMAIL=admin@example.invalid
PHURL_SITE_URL=https://short.example.invalid
PHURL_BIND_ADDRESS=127.0.0.1
PHURL_BIND_PORT=18080
EOF
chmod 600 .env

docker compose up -d --build --wait
```

Create the first administrator locally using Bash and a new, strong password
(the server accepts 12–512 bytes; use a long one). The initializer reads stdin and refuses
to overwrite an existing administrator:

```bash
read -r -s -p "Administrator password: " admin_password; echo
printf '%s\n' "$admin_password" | docker compose exec -T app php /opt/phurl/create-admin.php
unset admin_password
```

Verify that the backend is responding, using HTTP only for this local,
unauthenticated readiness check:

```sh
curl -fsS http://127.0.0.1:18080/ > /dev/null
docker compose ps
```

Then visit `https://short.example.invalid/admin/login.php` through your
trusted local HTTPS proxy. Sign in, create a synthetic destination such as
`https://destination.example.invalid/test`, check its redirect without following it,
and view its stats. Do not disable secure cookies or bypass TLS verification.

The default installation does **not** allow public sign-up or anonymous
shortening. API keys are generated on your account's Developer page and are
sent in an Authorization header, never in a URL.

## Install and first sign-in

- Use a trusted Linux test host, Docker Engine with the Compose plugin
  (including `docker compose up --wait`), OpenSSL and Git. Build from a
  reviewed revision. Inspect its `VERSION` and exact CI/security checks.
  Native CI covers PHP 8.4 and 8.5 with MariaDB 11.4; the provided app image
  is PHP 8.4 FPM on Alpine with an unprivileged Alpine Nginx frontend.
  Native container CI tests AMD64 and ARM64; other CPU/platform
  combinations are not a general support claim.
- Use an owner-only checkout/secret directory. Run the quickstart commands once
  on a clean Compose project. Each deployment gets independent random
  database secrets. The files in the `secrets` directory need to be readable
  by the container accounts; the parent directory must remain mode 0700.
  The root database password is for the DB container only, not the app.
  Keep `.env`, secrets, database dumps and terminal traces out of Git and
  away from other local users. Do not turn on shell tracing around passwords.
- The app container runs as `www-data` and the internal web frontend as
  `nginx`, with read-only root filesystems, disposable `/tmp`, dropped
  capabilities and no-new-privileges. Only web publishes the HTTP port.
  The database is on an internal back network with no published SQL port;
  web cannot read source PHP or database secrets. Do not
  run the app privileged, publish the database, mount a writable source tree
  or bypass the entry-point allowlist. The small bootstrap CLI lives outside
  the HTTP document root.
- MariaDB initializes `phurl3db.sql` only when its data directory is new. The
  initializer creates the reserved anonymous sentinel and an administrator,
  and records the configured canonical HTTPS origin in the database. Supply
  the administrator password via stdin; subsequent runs are not a
  password-reset or configuration mechanism. After initialization, change
  the HTTPS origin in **Site Administration → Site Settings** if necessary.
  Recreating a container does not itself change a saved origin.
- Confirm `docker compose ps` is healthy and that a request to the backend
  home page succeeds after initialization. The FPM app health check is a listening-socket check; web also integrates
  an HTTP check. Neither replaces complete application or external TLS tests.
  For sign-in, use HTTPS through the proxy described below.

### HTTPS and proxy configuration

The app's session cookie is always Secure, HttpOnly, SameSite=Lax. Browsing
the HTTP app port is not the normal sign-in route. The backend port must
remain private (default bind `127.0.0.1`); do not open it in firewall/NAT rules.
Use the canonical origin exactly, including a non-default TLS port if used.
Choose a hostname you control or a private test hostname. The origin must
be HTTPS without any path except optional `/`, query, fragment or user info.
Keep host and certificate names consistent; do not ignore certificate errors.

Terminate TLS at a trusted local proxy. Use a certificate with the correct
name and a chain your test browser trusts, from a locally trusted private CA
for the reserved example hostname. Route requests for the canonical origin
to the app's local HTTP port, forwarding method, path, query, body, cookies
and Authorization header. Preserve returned status/Location/Set-Cookie and
security headers; don't cache dynamic pages or redirects. Ensure no proxy or
access logs record destination URLs, reset tokens, headers or form bodies.
Disable public access and apply request size/rate limits at the proxy.

Example Nginx fragment for a **local-only test**, if Nginx is already installed
on the same host. This is an operator example rather than a proxy shipped or
tested by the project. Map `short.example.invalid` to `127.0.0.1` in your
test machine's local resolver, and supply actual local certificate paths.
The rate limit is illustrative; tune it for your tests. See the official
[Nginx proxy](https://nginx.org/en/docs/http/ngx_http_proxy_module.html) and
[rate-limiting](https://nginx.org/en/docs/http/ngx_http_limit_req_module.html)
references for deployment-specific settings.

```nginx
# Place in the nginx http context.
limit_req_zone $binary_remote_addr zone=phurl_preview:10m rate=10r/s;

server {
    listen 127.0.0.1:443 ssl;
    server_name short.example.invalid;
    ssl_certificate     /path/to/trusted-test-cert.pem;
    ssl_certificate_key /path/to/trusted-test-key.pem;

    access_log off;
    client_max_body_size 32k;

    location / {
        limit_req zone=phurl_preview burst=40 nodelay;
        limit_req_status 429;
        proxy_pass http://127.0.0.1:18080;
        proxy_cache off;
        proxy_set_header Host $host;
        proxy_set_header Authorization $http_authorization;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-For "";
        proxy_set_header Forwarded "";
    }
}
```

Validate the proxy configuration with its own configuration checker before
starting it. Use your trusted local CA bundle if curl does not use the test
browser's trust store. Check a request with `curl -fsS https://short.example.invalid/`
(or `--cacert /path/to/test-ca.pem` if needed) before enabling login. Protect
TLS private keys and review proxy error-log handling as well.

**Trusted-proxy limitation:** the PHP rate-limit helpers use the server's
`REMOTE_ADDR`; the app does not trust forwarded client-IP headers or expose a
trusted-proxy configuration setting. Behind a proxy, different browsers can
therefore share an app-level source bucket. Don't set the app's client address
from an arbitrary forwarded header. Enforce suitable per-client limits at the
trusted outer proxy, using the actual source or a separately authenticated
trusted proxy chain. Do not weaken the app's limits to compensate for shared
buckets. Any future forwarded-address support requires explicit trust
configuration and spoofing tests.

## Configuration reference

The following names describe the 0.1.0 preview Compose/config code, not
future options. The full source of truth is [compose.yml](../compose.yml),
[includes/config.php](../includes/config.php) and
[phurl3db.sql](../phurl3db.sql). Restart/recreate an affected service when
changing environment variables.

| Setting | Default or example | Use |
| --- | --- | --- |
| `PHURL_BIND_ADDRESS` | `127.0.0.1` | Host-side Compose bind; keep loopback. |
| `PHURL_BIND_PORT` | `8080` | Host-side HTTP port; expanded quickstart uses 18080. Container listens on 8080. |
| `PHURL_ADMIN_USER` | unset; `testadmin` example | First-admin CLI; valid username 1–45 ASCII letters, digits, underscore, dot or hyphen. |
| `PHURL_ADMIN_EMAIL` | unset; `admin@example.invalid` example | First-admin CLI email; keep within current 45-character schema column. |
| `PHURL_SITE_URL` | unset; `https://short.example.invalid` example | Initial absolute HTTPS origin saved by the CLI, not a runtime override. |
| `PHURL_DB_HOST` | `db` in Compose; `localhost` outside Compose | Database hostname provided to PHP. |
| `PHURL_DB_NAME` | `phurl3` | Database name; supplied Compose DB name is fixed at phurl3. |
| `PHURL_DB_USER` | `phurl` in Compose; unset in native config | App-specific account; not root. |
| `PHURL_DB_PASSWORD_FILE` | `/run/secrets/database_password` in Compose | App password file; recommended secret source. |
| `PHURL_DB_PASSWORD` | unset | Alternative for isolated native tests. Set this **or** the password-file setting, never both. |
| `PHURL_SITE_ALIASES` | unset | Other exact names serving this instance, for loop prevention only; not multi-domain link support. See [operator security](operator-security.md#preventing-loops-through-alternate-local-names). |
| `PHURL_RELEASE_CHECK` | `1` | Set `0` to disable outbound release enquiries. See [release guidance](releasing.md). |
| `PHURL_ALLOW_MAILTO` | `0` | Set `1` for a single plain ASCII `mailto:` recipient; turning off disables resolution of existing mail links. HTTP(S) remains the default. |
| `PHURL_RATE_GLOBAL_LIMIT` | `10000` | Combined instance API and shortening quota per UTC hour. |
| `PHURL_RATE_GUEST_GLOBAL_LIMIT` | `1000` | Guest quota per UTC hour; strictly below instance limit. |
| `PHURL_RATE_GUEST_SOURCE_LIMIT` | `20` | Per-source guest quota, capped by `api_limit`. |
| `PHURL_COUNTRY_SOURCE` | unset | Optional `local_mmdb` (recommended) or compatibility `offline_proxy` mode; see [country attribution](country-attribution.md). |
| `PHURL_COUNTRY_DB` | unset | Absolute local country MMDB path (mount read-only in container). |
| `PHURL_COUNTRY_CLIENT_HEADER` | x-forwarded-for | Standard trusted proxy IP header; ignored without trusted peers. |
| `PHURL_COUNTRY_TRUSTED_PEERS` | unset | Exact trusted ingress transport addresses only; no CIDRs. |
| `PHURL_ANALYTICS_WRITES_PER_SECOND` | `100` | Per-app-instance best-effort click-write budget, 0 disables new counts, 1–1000 enables a bounded budget. See [operator security](operator-security.md#best-effort-click-accounting-under-load). |
| `PHURL_REPUTATION_DENY_HOSTS` | unset | Optional bounded comma-separated ASCII DNS host list, including subdomains; [local policy](local-reputation.md). |
| `PHURL_DB_PREFIX` | `phurl_` | Native config table-prefix override. The provided schema and Compose stack use phurl_; custom schema preparation is not part of quickstart. |

The Compose DB uses `MARIADB_DATABASE=phurl3`, `MARIADB_USER=phurl`,
`MARIADB_PASSWORD_FILE=/run/secrets/database_password` and
`MARIADB_ROOT_PASSWORD_FILE=/run/secrets/database_root_password`.
Changing the secret files for an already-initialized DB does not implement
database password rotation; coordinate credential changes with the database.

### Site Settings (saved database options)

Sign in as an administrator, open **Site Administration → Site Settings**.
Settings are changed using authenticated CSRF-protected forms.

| Option | Initial value | Meaning |
| --- | --- | --- |
| `site_url` | written by first-admin CLI | Canonical HTTPS origin. |
| `site_title` | Phurl-ng | Title of the site. |
| `site_slogan` | URLs made shorter, URLs made simpler. | Site subtitle. |
| `shortcode_type` | `r` (random) | Default short-code selection; `c` for consecutive. |
| `api_limit` | 250 | Account-level shared request quota per hour for create and authenticated API stats; allowed integer 1–10000. Guest browser creation, if enabled, has separate global/source ceilings and the source ceiling is also capped by this option. See [rate limits](rate-limits.md). |
| `user_sett` | `00` | Two flags: sign-up and anonymous browser creation. `10` sign-up only, `01` anonymous only, `11` both. Keep `00` for private evaluation. |
| `theme_path` | `includes/themes/phurl-ng/` | Selected using Site Settings; existing Classic v3 paths are retained on upgrade. |
| `show_powered_by` | `1` (including older installs with no saved value) | Show or hide the footer's Phurl-ng credit using Site Settings. This does not remove source or image distribution notices. |
| `pr_email` | empty | Valid password-reset From address, when configured with a working mail transport. |

The GitHub update check in Site Settings is automatic, cached and informational. It
does not install updates, transmit user link data or replace CI/release review.
See [releasing.md](releasing.md).

## Accounts and optional password recovery

Use the [user guide](api.md) for normal account and role workflows. Keep a
second authorized administrator available for recovery; never share an
administrator password/key. There is no web install wizard. The CLI refuses
to recreate an admin over initialized account data.

Recovery calls PHP `mail()` with the configured sender option; there is no
built-in SMTP service, relay configuration variable or verified live email
delivery in the default app image. Native CI exercises reset messages via
a synthetic local sendmail capture. Do not claim recovery works just because
the UI accepts a request. If an operator prepares a compatible mail transport
for a private test instance, validate delivery to a controlled test address
and correct canonical TLS origin (and prevent open relay), verify that the
one-time link expires after an hour and cannot be replayed. A password change
or successful reset revokes previous sessions/API key and other pending reset
tokens. See [operator-security.md](operator-security.md) for further boundaries.

## Persistence, backups and restore rehearsal

`db-data` is the database's named Compose volume. It includes destination
URLs, user records, link settings, click aggregates, reserved tombstones,
and authentication/reset metadata. A backup contains sensitive data even if
passwords/API credentials are hashed. Restrict and encrypt stored copies,
keep an independent copy, record exact app/database image versions and
configuration, retain according to a policy, and verify restores.

`docker compose down` normally stops/removes containers/networks while
retaining the named volume. **Do not use `down -v`, prune the volume, or
import `phurl3db.sql` again on a database you want to keep.** CI's
`down -v` is only for disposable test projects.

For a **synthetic preview database only**, the following manual example uses
a consistent InnoDB logical dump from the bundled MariaDB container. Run
from the Compose directory, using the original project; never combine this
with migration/DDL activity. Stop all application writers. The separate,
synthetic [backup and restore CI rehearsal](backup-restore-rehearsal.md)
compares full ordered source and restored schema/data dumps and validates
retained login, bearer token, link protection, counts, reserved aliases and
schema version. These manual commands are not that CI script; they remain
isolated operator examples, not a production restore utility. Consult
[MariaDB's dump/restore guide](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump)
for other deployments.

```bash
umask 077
# Stop application writers for an isolated consistent dump.
docker compose stop web app
# Keep backups outside the Git checkout; .gitignore does not cover SQL dumps.
backup_dir=$(mktemp -d "$HOME"/phurl-preview-backups.XXXXXX)
dump=$(mktemp "$backup_dir/phurl.XXXXXX.sql")
if docker compose exec -T db sh -eu -c '
    umask 077
    cfg=$(mktemp)
    trap '\''rm -f "$cfg"'\'' EXIT
    printf "[client]\nuser=root\npassword=%s\n" "$(cat /run/secrets/database_root_password)" > "$cfg"
    mariadb-dump --defaults-extra-file="$cfg" --single-transaction --skip-lock-tables --databases phurl3
' > "$dump"; then
    if test -s "$dump"; then printf 'Saved %s\n' "$dump"; else
        rm -f "$dump"; echo 'Dump was empty.' >&2; exit 1
    fi
else
    rm -f "$dump"
    echo 'Dump failed; no backup created.' >&2
    exit 1
fi
```

Practise restoring only into a **new, separate** Compose project, on the same
reviewed source version. The following starts only its database and imports
the synthetic dump; it does not change the source DB. This example assumes
the same synthetic DB secret files for both temporary projects. Use fresh
secret files for real independent deployments. Confirm the new project name
has no existing containers or volumes before proceeding.

```bash
restore_project="phurl-restore-$(date +%s)"
docker compose -p "$restore_project" ps -a
docker volume ls --filter "label=com.docker.compose.project=$restore_project"
# Continue only if this is a new, empty project and $dump is the verified test dump.
docker compose -p "$restore_project" up -d --build --wait db
docker compose -p "$restore_project" exec -T db sh -eu -c '
    umask 077
    cfg=$(mktemp)
    trap '\''rm -f "$cfg"'\'' EXIT
    printf "[client]\nuser=root\npassword=%s\n" "$(cat /run/secrets/database_root_password)" > "$cfg"
    mariadb --defaults-extra-file="$cfg"
' < "$dump"
docker compose -p "$restore_project" exec -T db sh -eu -c '
    umask 077
    cfg=$(mktemp)
    trap '\''rm -f "$cfg"'\'' EXIT
    printf "[client]\nuser=root\npassword=%s\n" "$(cat /run/secrets/database_root_password)" > "$cfg"
    mariadb --defaults-extra-file="$cfg" phurl3 -e "SHOW TABLES; SELECT COUNT(*) AS links FROM phurl_urls;"
'
```

Run the [schema preflight](schema-migrations.md) on the restored copy before
starting application traffic. Compare schema and expected fixture counts to the source, then rehearse the
original login/redirect/password/owner and deleted-alias behavior via an
isolated application/proxy pointed at the restored project. Use a different
host port (for example `PHURL_BIND_PORT=18081 docker compose -p "$restore_project" up -d --wait app web`)
and the restored database's canonical HTTPS origin, with the test proxy
switched to that port. Don't bootstrap a second admin into the restored
database. Do not connect a real mail/reputation service to restored data.
Only after validation, securely dispose of the test stack and dump if they
are not needed. A verified dump import alone does not prove every feature
or an upgrade works.

## Registry images, upgrades and rollback

The current Compose file builds three local images (PHP-FPM, Nginx and MariaDB). Published registry images
and architecture-level guarantees are planned in
[#39](https://github.com/hcuk94/phurl-ng/issues/39); do not guess image names
or use an unverified tag. Follow the exact supported release's instructions
once they exist. For now, use a fresh isolated database and build from a
reviewed Git revision.

### Switching an earlier Apache preview to the supported Alpine runtime

The new default `compose.yml` (also available as the identical standalone
`compose.alpine.yml`) replaces the old single application service with
private PHP-FPM and a non-root Nginx frontend. Do not apply the removed
experimental overlay to this file. Existing external TLS proxies can
continue targeting the same private host address and port. The old
Apache source and `compose.apache-comparison.yml` are retained only for
comparison/rehearsal; they are not a supported or security-approved runtime.

Before a real transition, record the exact running image IDs, existing
Compose project, database volume and secret sources. Rehearse on a separately
restored database; confirm the current schema and all tests against exact
target images. Schedule a maintenance window. Stop all writers and the
release-check scheduler, make and independently verify a protected logical
backup, and keep the original Compose files and exact rollback images.
Stop containers gracefully before changing their networks. Keep the existing
database image for a topology-only transition, preserve its named volume and
secrets, and never run `down -v` on retained data. Start the new web/app/db
topology, verify schema, digest/expected data, published port and both internal
and external HTTP routes, then resume traffic and the scheduler. If it fails,
restore the previous Compose topology and exact compatible images against
the unchanged volume. This is a cold transition; there is brief downtime.
Rehearse a schema-changing upgrade independently. After this transition,
prefer an earlier qualified Alpine image pair for rollback rather than
the unsupported vulnerable Apache comparison image.

Fresh installations record schema versions 1–3 (moderation and abuse reporting). The explicit [schema lifecycle CLI](schema-migrations.md)
checks modern Phurl-ng databases and can adopt only the recognized preceding
unversioned hardened schema. Stop traffic and other writers, build the candidate
image and rehearse with a verified backup on an isolated restored copy. Run
`docker compose run --rm --no-deps app php /opt/phurl/migrate.php --check`.
Exit 0 means current schema, 2 means recognized upgrade/adoption needed and 1 means refusal/error. Only after verifying backup and provenance, use `--apply` for a recognized versioned schema or `--apply --adopt-unversioned` for recognized unversioned modern schema and repeat the check. Version 1 adds metadata; version 2 adds moderation history and version 3 adds public abuse reporting; these are not a historic data conversion. No startup automatic migration. The v3 app startup performs a read-only schema check and refuses to serve until it passes. Perform explicit upgrade under maintenance first. Do not downgrade to old code that ignores quarantine.

The separate [historical 2.4.2 data-only importer](import-legacy-242.md)
supports bounded NDJSON (1–10,000 links per batch, up to 32 MiB), explicit
active target owner, read-only check and transactional apply into a separately
initialized modern database. It preserves supported codes, aliases, destinations
and valid timestamps, not historical credentials or executable config/SQL.
Conflicts and unsupported data are refused. Follow its source export and target
rehearsal instructions; never import a historic SQL dump directly into the
modern application DB.

These tested preview tools are not general in-place upgrade or production
support. Roll back the matching app and compatible verified database backup
together when a migration cannot be reversed. Do not retag or downgrade a
migrated volume blindly.

### Record the upgrade acceptance evidence

Before considering any retained-database upgrade, prepare a private record of
these items for the actual installation. The examples above and synthetic CI
are preparation, not a substitute for this installation-specific review.

- Exact preceding and candidate Git revisions, application versions, built
  app/web/database image IDs and architecture; record the Compose project and
  overrides separately without copying secrets into the record.
- The preceding schema version, independent protected backup location and
  digest, verified restore outcome, and the candidate preflight exit status
  on the isolated restored copy. Keep the original backup immutable and
  retain the previous compatible images; never use an existing retained
  volume as the restore target.
- The rehearsal result for the explicit migration and repeated read-only
  preflight, plus comparisons of retained data and normal authenticated,
  redirect, protected-link, statistics and moderation/reporting workflows.
  Use synthetic accounts and links in disposable tests; do not expose a
  restored copy publicly or connect it to real mail services.
- The planned maintenance window, how all writers will be stopped, who
  approves the cutover and criteria for resuming traffic. Record how a
  rollback will restore the matching prior release and independently
  verified backup while reconciling any intervening moderation decisions
  and data changes. A schema-changing upgrade is not a binary-only rollback.

Keep this record in the operator's private deployment documentation; do not
attach database dumps, credentials, site configuration or user data to public
issues. If any acceptance evidence is missing, stay on the prior qualified
version. See the [schema lifecycle](schema-migrations.md) and [release guidance](releasing.md).

## Diagnostics and test coverage

- Readiness: `docker compose ps`; `docker compose logs --tail=100 app web db`.
  Review logs privately and redact identifiers, credentials, destination
  query strings and reset URLs before sharing. Internal Nginx access logging is disabled by default; PHP and Nginx
  errors go to container logs.
  This is not a comprehensive audit trail. The proxy must also be reviewed
  for sensitive logging.
- "Database unavailable": check DB health/network, whether secret files are
  readable and have the correct values for this volume, and whether the app
  uses just one password source.
- "Configure an HTTPS site URL": initial administrator bootstrap has not
  completed or the stored origin is invalid. Check the DB and CLI setup;
  do not weaken origin validation.
- Loop/repeated login: use the canonical HTTPS host and a trusted TLS cert.
  The session cookie cannot be used over ordinary HTTP; app restarts can
  discard PHP session files in `/tmp`. Sign in again.
- 429: account quota, authentication limit, or proxy limit may have been
  reached. Do not circumvent the restriction.
- Unexpected 404: check link spelling, expiry, quarantine, protection and ownership; some
  private statistics deliberately return the same response as missing links.

The repository [CI workflow](../.github/workflows/ci.yml) uses a fresh DB and
fixtures, verifies a private-file 404 and app non-root/read-only state,
exercises real HTTP endpoints and runs a browser over isolated HTTPS.
Its native mail capture is not proof of external mail delivery. Separate
workflows exercise [legacy import](import-legacy-242.md), [schema adoption](schema-migrations.md)
and [backup/restore](backup-restore-rehearsal.md) with synthetic data. The optional
Nginx and these manual backup commands are not themselves CI scripts.
For a supported release, independently verify the complete proxy, policy,
mail (if enabled), backup/restore and upgrade workflow on the exact deployed
environment. Never point regression scripts at an existing or live instance.


### Themes

Phurl-ng has three bundled choices in Site Settings: **Phurl Classic v3**
(the simpler transitional 2011 Phurl presentation, with current functionality), **Phurl Classic v2**
(the compact, left-aligned historical 2.4.2 presentation adapted to all current
features), and **Phurl-ng** (the simple modern default for fresh databases).
Existing installations keep their stored theme. Removing a theme falls back
to Classic v3 without changing the database; choose an installed theme to
save a new setting.

To add a trusted local theme, create a directory in `includes/themes/`, with
a lower-case identifier beginning with a letter (letters, digits and hyphens,
at most 40 characters), a regular `theme.json` file containing a display
name (for example `{"name":"Local theme"}`), and a regular `style.css`.
Build the application image with these files, or include them at installation
for the native deployment. The dropdown discovers valid directories; symlinks
and arbitrary configured paths are excluded. CSS is loaded after the
maintained Classic v3 base; its URL is fingerprinted by exact bytes. Themes
share the same PHP markup, form handling and local JavaScript. Do not place
PHP, credentials or other private files in a theme; PHP templates in additional
themes are not executed. Keep theme files operator-controlled and read-only.
There is no web upload or theme-code editor.

Classic v2 is based on the verified Phurl 2.4.2 release and uses its
[historical licence notice](Phurl-2.4.2-LICENSE.txt). Current functionality,
responsive controls and security requirements take precedence over recreating
unsafe legacy form actions or inaccessible behaviour.
