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
and tag it `v<version>` (e.g. `v0.1.0-rc.1`). Publish a matching
GitHub Release with compatibility/security notes and mark preview releases
as prereleases. Do not reuse a version number or retag a published release.
GitHub CI checks the tag against VERSION.

The site administrator may request an update check under **Site Settings**.
Only that explicit authenticated, CSRF-protected POST contacts the fixed
public GitHub Releases API. The request sends no site configuration,
credentials, URL data, or user identifiers. It has a bounded response and
timeout, follows no redirects, and validates HTTPS. Results are cached as
version metadata; a failed request never impedes the rest of the service.
Stable installations ignore prereleases; development installations may
see preview releases. The checker is informational and never installs
an update automatically. Always review release notes, back up and stage
before updating.

## Historical attribution notice

Preserve the verbatim historical Phurl notice in source distributions:
[docs/Phurl-2.4.2-LICENSE.txt](Phurl-2.4.2-LICENSE.txt). The application and
DB images include the same full notice at
`/usr/share/doc/phurl-ng/Phurl-2.4.2-LICENSE.txt`, outside the HTTP document root.
Release notes and other accompanying distribution materials should point to
this notice and retain its copyright, conditions and disclaimer.

Verify candidate images with `bash tests/container-notices.sh <app-image> <db-image>`
(and any additional supported Phurl-built runtime images). The test uses
already-built local images and verifies the contents byte-for-byte. No registry
or database is needed. The notice does not select a licence for new
contributions or imply endorsement; maintainers must review licensing and
branding separately before a public release.
