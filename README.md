## Phurl-ng
Maintenance continuation of the original Phurl PHP URL shortening system.
The original source, theme and Git history are retained.

**Development preview. Do not deploy publicly until the first supported release.**
The core login, shortening, redirects, password-protected links, API keys,
statistics and logout are being exercised on PHP 8.4/8.5 and MariaDB. The
legacy Flash bookmarklet, discontinued regional GeoIP downloader and external
page previews are disabled until safely repaired. A [data-only 2.4.2 import utility](docs/import-legacy-242.md) is available for
rehearsed migrations into a separately initialized Phurl-ng database.

### Isolated container test

For a complete step-by-step local setup, see the [expanded deployment quickstart](docs/deployment.md#expanded-local-quickstart).

Use a supported Docker Engine and Compose. On a trusted Linux test host,
create independent database secrets in a private directory:

    umask 077
    mkdir -m 700 secrets
    openssl rand -hex 32 > secrets/database_password
    openssl rand -hex 32 > secrets/database_root_password
    chmod 444 secrets/database_password secrets/database_root_password

The directory remains owner-only; file readability is needed by the
non-root container account. Keep these files out of version control.
Create a private .env containing your administrator username/email and
canonical HTTPS origin (example values only):

    PHURL_ADMIN_USER=admin
    PHURL_ADMIN_EMAIL=admin@example.invalid
    PHURL_SITE_URL=https://short.example

The supported Compose topology uses non-root, read-only Alpine PHP-FPM and
Nginx containers. Only the internal Nginx frontend binds to loopback by
default; PHP-FPM and MariaDB have no published ports, and the database is
on a private back network. The database image uses the official MariaDB 11.4 base with OS updates, an upstream gosu build using a patched Go toolchain, and the non-secret initialization schema embedded at build time. All three supported image scans review the resulting runtime packages. Run
`docker compose up -d --build --wait`, then create the first administrator
using a password entered locally (minimum 12 characters; never share it):

    read -r -s -p "Administrator password: " admin_password; echo
    printf '%s\n' "$admin_password" | docker compose exec -T app php /opt/phurl/create-admin.php
    unset admin_password

Use a trusted, rate-limiting HTTPS reverse proxy to the isolated backend.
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

### Maintenance and security

CI tests PHP syntax, bound SQL, authentication, link lifecycle, recovery
and the isolated supported containers on AMD64 and ARM64. GitHub CodeQL covers supported languages,
Semgrep covers PHP and JavaScript, Trivy scans all supported runtime images with strict gates, and
Dependabot monitors Actions and container dependencies. The results and retained Apache comparison evidence are reviewed before
releases. The Apache comparison files are not a supported deployment. The PHP development server router is for
isolated tests only. Never expose it to the public Internet.

### Compatibility with the last stable Phurl release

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

### Operator guides

- [Administrator and deployment](docs/deployment.md): HTTPS, configuration, recovery, backup and upgrade boundaries.
- [Using Phurl and its HTTP API](docs/api.md): browser workflow, permissions, API requests and errors.
- [Operator security and abuse controls](docs/operator-security.md): current defaults and limitations.
- [Database schema lifecycle](docs/schema-migrations.md): explicit modern schema adoption, separate from historical import.
- [Backup and restore rehearsal](docs/backup-restore-rehearsal.md): synthetic Compose CI verification, not a production restore utility.
- [Optional offline country attribution](docs/country-attribution.md): application-local database lookup; disabled by default.
- [Fair API quotas](docs/rate-limits.md): account, guest and instance limits and proxy guidance.
- [Local destination reputation](docs/local-reputation.md): optional DNS-host denylist, disabled by default.

Use fresh isolated volumes and synthetic data only. The data-only importer supports a separately initialized modern target, not in-place upgrades of legacy PHP installations. Neither its tests nor the backup rehearsal imply production readiness.
