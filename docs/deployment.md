# Administrator and deployment guide

Scope: the Phurl-ng 0.1.0 development series using the supplied
[Compose stack](../compose.yml). Do **not** make a preview public, import
historical/user data into it, or treat the following as a production support
statement. Start with the [README quickstart](../README).

## Install and first sign-in

- Use a trusted Linux test host, Docker Engine with the Compose plugin
  (including `docker compose up --wait`), OpenSSL and Git. Build from a
  reviewed revision. Inspect its `VERSION` and exact CI/security checks.
  Native CI covers PHP 8.4 and 8.5 with MariaDB 11.4; the provided app image
  is PHP 8.4 / Apache. Native AMD64 and ARM64 image builds are verified by
  the candidate workflow, not a general production support claim.
- Use an owner-only checkout/secret directory. Run the README commands once
  on a clean Compose project. Each deployment gets independent random
  database secrets. The files in the `secrets` directory need to be readable
  by the container accounts; the parent directory must remain mode 0700.
  The root database password is for the DB container only, not the app.
  Keep `.env`, secrets, database dumps and terminal traces out of Git and
  away from other local users. Do not turn on shell tracing around passwords.
- The app container runs as `www-data`, with a read-only root filesystem,
  disposable `/tmp`, dropped capabilities and no-new-privileges. The
  database is on the Compose network with no published SQL port. Do not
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
  home page succeeds after initialization. The container app health check
  is only a listening-socket check, not a complete application or TLS test.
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
| `PHURL_BIND_PORT` | `8080` | Host-side HTTP port; quickstart uses 18080. Container listens on 8080. |
| `PHURL_ADMIN_USER` | unset; `testadmin` example | First-admin CLI; valid username 1–45 ASCII letters, digits, underscore, dot or hyphen. |
| `PHURL_ADMIN_EMAIL` | unset; `admin@example.invalid` example | First-admin CLI email; keep within current 45-character schema column. |
| `PHURL_SITE_URL` | unset; `https://short.example.invalid` example | Initial absolute HTTPS origin saved by the CLI, not a runtime override. |
| `PHURL_DB_HOST` | `db` in Compose; `localhost` outside Compose | Database hostname provided to PHP. |
| `PHURL_DB_NAME` | `phurl3` | Database name; supplied Compose DB name is fixed at phurl3. |
| `PHURL_DB_USER` | `phurl` in Compose; unset in native config | App-specific account; not root. |
| `PHURL_DB_PASSWORD_FILE` | `/run/secrets/database_password` in Compose | App password file; recommended secret source. |
| `PHURL_DB_PASSWORD` | unset | Alternative for isolated native tests. Set this **or** the password-file setting, never both. |
| `PHURL_ALLOW_MAILTO` | `0` | Explicitly enable narrowly scoped mailto destinations. |
| `PHURL_REPUTATION_DENY_HOSTS` | empty | Local DNS denylist; malformed nonempty configuration fails closed. |
| `PHURL_RATE_GLOBAL_LIMIT` | `10000` | Fixed-hour instance quota. |
| `PHURL_RATE_GUEST_GLOBAL_LIMIT` | `1000` | Guest-global ceiling, less than instance quota. |
| `PHURL_RATE_GUEST_SOURCE_LIMIT` | `20` | Guest-source ceiling, no greater than guest-global; also capped by account limit. |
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
| `api_limit` | 250 | Account-level shared request quota per hour for create and authenticated API stats; allowed integer 1–10000. Anonymous browser creation, if enabled, uses a shared anonymous quota. |
| `user_sett` | `00` | Two flags: sign-up and anonymous browser creation. `10` sign-up only, `01` anonymous only, `11` both. Keep `00` for private evaluation. |
| `theme_path` | `includes/themes/default/` | Fixed supported theme. Do not change in the DB. |
| `pr_email` | empty | Valid password-reset From address, when configured with a working mail transport. |

The GitHub update check in Site Settings is explicit and informational. It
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
authentication/reset metadata, moderation history and abuse reports. A backup contains sensitive data even if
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
with migration/DDL activity. These are operator rehearsal commands, not yet
an automated, project-tested backup/restore facility. Consult
[MariaDB's dump/restore guide](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump)
for other deployments.

```bash
umask 077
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

Compare schema and expected fixture counts to the source, then rehearse the
original login/redirect/password/owner and deleted-alias behavior via an
isolated application/proxy pointed at the restored project. Use a different
host port (for example `PHURL_BIND_PORT=18081 docker compose -p "$restore_project" up -d --wait app`)
and the restored database's canonical HTTPS origin, with the test proxy
switched to that port. Don't bootstrap a second admin into the restored
database. Do not connect a real mail/reputation service to restored data.
Only after validation, securely dispose of the test stack and dump if they
are not needed. A verified dump import alone does not prove every feature
or an upgrade works.

## Registry images, upgrades and rollback

The current Compose file builds two local images. Native AMD64 and ARM64
candidate builds produce size, SBOM and vulnerability evidence (see
[container candidates](container-candidates.md)). No registry image is
published by that workflow. Do not guess an image name or use an unverified tag.

Fresh installs include modern schema versions 1–3. For a retained compatible
modern Phurl-ng database, stop application traffic, build the candidate,
verify a consistent backup/restore and perform explicit preflight:

```sh
docker compose run --rm --no-deps app php /opt/phurl/migrate.php --check
```

Exit 0 means current schema, 2 recognized upgrade required, and 1 refusal or
error. Apply only after verified rehearsal following [schema lifecycle](schema-migrations.md):
use `--apply` for a recognized versioned schema; `--apply --adopt-unversioned`
only for a verified compatible unversioned modern schema. No startup migration
or historical Phurl import is supported. Never replay initialization SQL on
a populated DB. Restore matching app and DB revisions together if rollback
is necessary; older code can ignore moderation, so do not blindly downgrade.

## Diagnostics and test coverage

- Readiness: `docker compose ps`; `docker compose logs --tail=100 app db`.
  Review logs privately and redact identifiers, credentials, destination
  query strings and reset URLs before sharing. Apache access logging is
  disabled by default; PHP errors and Apache errors go to container logs.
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
- Unexpected 404: check link spelling, expiry, protection and ownership; some
  private, quarantined or locally blocked links deliberately return the same
  response as missing links.

The repository [CI workflow](../.github/workflows/ci.yml) uses a fresh DB and
fixtures, verifies a private-file 404 and app non-root/read-only state,
exercises real HTTP endpoints and runs a browser over isolated HTTPS.
Its native mail capture is not proof of external mail delivery. The optional
Nginx and manual backup commands in this guide are not run by current CI.
For a supported release, independently verify the complete proxy, policy,
mail (if enabled), backup/restore and upgrade workflow on the exact deployed
environment. Never point regression scripts at an existing or live instance.
