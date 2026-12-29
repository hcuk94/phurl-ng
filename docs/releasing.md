# Phurl-ng releases

Phurl-ng starts its own version sequence at 0.1.0-dev.1, rather than
continuing the unfinished historical Phurl 3.0 number. The root
`VERSION` file is the sole current application version. It is displayed
in the footer and site administration panel and is not database-controlled.

Use [Semantic Versioning](https://semver.org/). During 0.x development,
use descriptive prerelease identifiers (e.g. `0.1.0-alpha.1`,
`0.1.0-rc.1`) before a supported stable release. For each published
release, set VERSION to the intended exact version in a reviewed PR,
verify the exact revision's PHP, browser, container and security workflows,
including native AMD64/ARM64 gates for all three supported runtime images,
and tag it `v<version>` (e.g. `v0.1.0-rc.1`). Publish a matching
GitHub Release with compatibility/security notes and mark preview releases
as prereleases. Do not reuse a version number or retag a published release.
GitHub CI checks the tag against VERSION.

The administration area automatically refreshes release status in the background
on entry and periodically while open. Site Settings also has a manual refresh
button. A shared database lock and cache limit outbound requests to once every
six hours (15 minutes after an unsuccessful attempt, or once a minute on manual
refresh). Failed checks preserve the last known successful release; the panel
shows the failure inline and highlights available updates.

For unattended installations, schedule the CLI every 15 minutes (it uses the
same cache and rate limit). With Docker Compose, run from the deployment directory:

```sh
docker compose exec -T app php /opt/phurl/check-releases.php
```

For non-container installs, use `php scripts/check-releases.php` with the
same database configuration as the app. Set `PHURL_RELEASE_CHECK=0` to disable
outbound release enquiries. For restricted networks permit HTTPS to
`api.github.com` or configure an appropriate HTTPS proxy in the PHP runtime's
environment (standard `HTTPS_PROXY` / `https_proxy`); retain verified TLS.
Only the fixed public Releases API is contacted; no site configuration,
credentials, URL data, or user identifiers are sent. No redirects are followed,
and response and connection/run times are bounded. Stable installs ignore
prereleases. The checker never installs updates; always review releases, back
up, and stage before upgrading.

## Licensing and historical attribution

Preserve the verbatim historical Phurl notice in source distributions:
[docs/Phurl-2.4.2-LICENSE.txt](Phurl-2.4.2-LICENSE.txt). The application, web and
DB images include the same full notice at
`/usr/share/doc/phurl-ng/Phurl-2.4.2-LICENSE.txt`, outside the HTTP document root.
Release notes and other accompanying distribution materials should point to
this notice and retain its copyright, conditions and disclaimer.

Verify candidate images with `bash tests/container-notices.sh <app-image> <web-image> <db-image>`
(and any additional supported Phurl-built runtime images). The test uses
already-built local images and verifies the contents byte-for-byte. No registry
or database is needed. The root [BSD-3-Clause licence](../LICENSE) records grants for new
Phurl-ng contributions; [licensing and attribution](licensing.md) records
the scope, original notice and separately licensed bundled material.
Source preview releases and binary distribution are distinct. Before
publishing built images or offline kits, verify all applicable notices,
licences and source/revision identifiers in the actual delivery materials.
No licence or attribution implies endorsement.
