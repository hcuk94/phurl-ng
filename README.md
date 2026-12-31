# Phurl-ng
Maintenance continuation of the original Phurl PHP URL shortening system.
The original source, theme and Git history are retained.
New Phurl-ng contributions are licensed under [BSD-3-Clause](LICENSE); see
[licensing and attribution](docs/licensing.md) for the original Phurl notice,
the scope of contributor grants and third-party material.

**Development preview. Do not deploy publicly until the first supported release.**
The core login, shortening, redirects, password-protected links, API keys,
statistics and logout are being exercised on PHP 8.4/8.5 and MariaDB. The
legacy Flash bookmarklet, discontinued regional GeoIP downloader and external
page previews are retired or disabled. Optional country estimates now use a
local operator-supplied MMDB, without remote lookups. A [data-only 2.4.2 import utility](docs/import-legacy-242.md) is available for
rehearsed migrations into a separately initialized Phurl-ng database.

## Isolated container test

For a complete step-by-step local setup, see the [expanded deployment quickstart](docs/deployment.md#expanded-local-quickstart).

### Choose your environment

| Environment | Intended use |
| --- | --- |
| Default `compose.yml` | Supported development-preview stack: non-root Alpine PHP-FPM and Nginx, MariaDB 11.4; CI on AMD64 and ARM64. |
| `compose.alpine.yml` | Equivalent explicit Alpine Compose definition for existing configurations. |
| `compose.apache-comparison.yml` | Historical comparison only; not a supported deployment. |
| Native PHP 8.4/8.5 + MariaDB 11.4 | Isolated development and regression tests. The PHP development server is not a public deployment option. |

### Start the default stack

On a trusted Linux test host with Git, Docker Engine, Compose and OpenSSL,
use a fresh directory and check out an explicitly reviewed source-preview tag.
This example selects the published dev.11 preview:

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

Create independent database secrets in a private directory:

    umask 077
    mkdir -m 700 secrets
    openssl rand -hex 32 > secrets/database_password
    openssl rand -hex 32 > secrets/database_root_password
    chmod 444 secrets/database_password secrets/database_root_password

The directory remains owner-only; file readability is needed by the
non-root container account. Keep these files out of version control.
Create a private `.env` (mode 0600) containing your administrator username/email and
canonical HTTPS origin (example values only; arrange private DNS and trusted TLS):

    PHURL_ADMIN_USER=admin
    PHURL_ADMIN_EMAIL=admin@example.invalid
    PHURL_SITE_URL=https://short.example.invalid
    PHURL_BIND_ADDRESS=127.0.0.1
    PHURL_BIND_PORT=18080

The supported Compose topology uses non-root, read-only Alpine PHP-FPM and
Nginx containers. Only the internal Nginx frontend binds to loopback by
default; PHP-FPM and MariaDB have no published ports, and the database is
on a private back network. The database image uses the official MariaDB 11.4 base with OS updates, an upstream gosu build using a patched Go toolchain, and the non-secret initialization schema embedded at build time. All three supported image scans review the resulting runtime packages. Run
`docker compose up -d --build --wait`, then create the first administrator
using a password entered locally (minimum 12 characters; never share it):

    read -r -s -p "Administrator password: " admin_password; echo
    printf '%s\n' "$admin_password" | docker compose exec -T app php /opt/phurl/create-admin.php
    unset admin_password

Check readiness with `curl -fsS http://127.0.0.1:18080/` and `docker compose ps`.
Use a trusted, rate-limiting HTTPS reverse proxy to the isolated backend,
then sign in at `https://short.example.invalid/admin/login.php`. Do not use
plain HTTP for login or bypass certificate validation. See the deployment
quickstart for a private TLS proxy example.
The default installation has anonymous link creation and registration
disabled. API credentials are displayed only when generated; protect
them like passwords and send as Authorization: Bearer, not URL parameters.
A password reset or change invalidates old sessions and API credentials.
Password recovery uses a configured sender/mail transport; the default
container does not ship an SMTP relay. Native CI tests mail delivery using
an isolated local capture only.

Do not reuse a previous database volume without the documented schema preflight,
or import a historical SQL dump into the modern app. Use the separate bounded
data-only importer with an explicit dry run and apply. Back up MariaDB using standard native
database tooling and verify restore independently before live use.

## Configure optional country statistics

Country attribution is **off by default** and not required to shorten or redirect links.
For optional offline country counts, obtain a country MMDB from a suitable provider,
verify its checksum where available, and respect its licence. Set these values
in the private `.env`:

```dotenv
PHURL_COUNTRY_SOURCE=local_mmdb
PHURL_COUNTRY_DB=/opt/phurl/geo/country.mmdb
```

For example, put the database in a private `../phurl-geo/` directory outside
the checkout and add a local `compose.geo.yml` override. Keep the override
and database out of version control:

```yaml
services:
  app:
    volumes:
      - ../phurl-geo:/opt/phurl/geo:ro
```

The app must be able to read the file, but not modify it. Keep the database
outside the web root. The app image already contains the locked PHP reader.
Apply the override when recreating the app:

```sh
docker compose -f compose.yml -f compose.geo.yml up -d --no-deps --force-recreate app
```

Continue to include the override in later Compose commands. No schema change
is needed. On native
installations, install locked dependencies with
`composer install --no-dev --no-interaction --no-scripts --no-plugins` and
use an absolute private path for the MMDB.

Direct installations use the connection address. Behind a proxy, configure
only exact trusted ingress transport peers and a standard header that your
trusted ingress supplies; do not blindly trust forwarded addresses. Country
estimates do not alter rate-limit identity. Missing/unresolvable database
lookups remain Unknown. Only aggregate country counts are retained by this
feature, not raw visitor IPs. See the [complete country attribution guide](docs/country-attribution.md)
for the read-only mount, proxy configuration, privacy and licensing details.

## Maintenance and security

CI tests PHP syntax, bound SQL, authentication, link lifecycle, recovery
and the isolated supported containers on AMD64 and ARM64. GitHub CodeQL covers supported languages,
Semgrep covers PHP and JavaScript, Trivy scans all supported runtime images with strict gates, and
Dependabot monitors Actions and container dependencies. The results and retained Apache comparison evidence are reviewed before
releases. The Apache comparison files are not a supported deployment. The PHP development server router is for
isolated tests only. Never expose it to the public Internet.

## Compatibility with the last stable Phurl release

See [the Phurl 2.4.2 compatibility review](docs/legacy-gap-analysis.md)
for the recovered features, intentional security differences and remaining
historical import boundaries. Search, pagination and confirmed link deletion
are available in the administration panel; deleted links' identifiers
remain reserved to prevent reassignment. HTTP and HTTPS are supported by
default. Deployments migrating legacy mail links may explicitly set
`PHURL_ALLOW_MAILTO=1` in their environment (including private Compose
`.env`). Only a single plain ASCII email address is accepted, with no
percent escapes, additional recipients or message headers; turning the
setting off also disables resolution of existing mail links. Phurl never
sends email or contacts a destination when resolving these links. Old
FTP, media and custom-app schemes remain unsupported.

Project versions use [Phurl-ng SemVer and release guidance](docs/releasing.md).

## Operator guides

- [Administrator and deployment](docs/deployment.md): HTTPS, configuration, recovery, backup and upgrade boundaries.
- [Using Phurl and its HTTP API](docs/api.md): browser workflow, permissions, API requests and errors.
- [Operator security and abuse controls](docs/operator-security.md): current defaults and limitations.
- [Database schema lifecycle](docs/schema-migrations.md): explicit modern schema adoption, separate from historical import.
- [Backup and restore rehearsal](docs/backup-restore-rehearsal.md): synthetic Compose CI verification, not a production restore utility.
- [Optional offline country attribution](docs/country-attribution.md): application-local database lookup; disabled by default.
- [Fair API quotas](docs/rate-limits.md): account, guest and instance limits and proxy guidance.
- [Local destination reputation](docs/local-reputation.md): optional DNS-host denylist, disabled by default.

Use fresh isolated volumes and synthetic data only. The data-only importer supports a separately initialized modern target, not in-place upgrades of legacy PHP installations. Neither its tests nor the backup rehearsal imply production readiness.
