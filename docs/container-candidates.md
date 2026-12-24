# Native container candidate evidence

This is a candidate workflow, **not a release or publication workflow**. It uses
native GitHub-hosted Linux amd64 and arm64 runners, never pushes a registry
image, never accesses production data, and uses a read-only repository token.
It builds from the exact checked-out revision with the existing pinned base
images and source/version labels, fresh package downloads and no build cache.
OS package repositories are mutable, so re-running a build is not guaranteed
to produce the same digest.

The script refuses to run without GitHub Actions, an explicit disposable-fixture
flag, and valid run/attempt/platform identifiers. Smoke tests derive a fresh
Compose project from these identifiers and reject pre-existing matching
containers, volumes or networks before startup. Every fixture resource has a
unique ownership label; cleanup refuses to remove resources with another owner
and deletes only the generated secret files and their empty directory. This
remains intended exclusively for disposable hosted runners, not operator systems.

For each architecture the workflow retains a short-lived artifact with:

- checked-out revision, version, platform and tool versions;
- local image IDs, local image sizes and lengths of streamed gzip-compressed
  Docker archives (consistent measurement, **not** OCI registry transfer sizes);
- complete sorted Debian-format package inventories and Trivy JSON
  HIGH/CRITICAL findings, including unfixed findings, with an OS inventory and
  exact-image ID validated;
- CycloneDX SBOMs produced from those same image-scan inventories;
- verbatim historical notice checks, explicit fresh-schema readiness checks,
  and successful hardening and HTTP lifecycle fixture evidence when tests pass.

Trivy version 0.69.3 download checksums are pinned to the upstream release.
The same vulnerability database is used for both images on each architecture.
Results are report-only: a green candidate job indicates a successful
inventory/build/smoke test, **not** that all vulnerabilities are accepted.
The planned gate from #44 must approve exact release-image scan reports before
publication. Do not promote the old aggregate warning count to an allowlist.

Before any registry publishing or signing, compare this baseline with
candidate slim runtimes using measured sizes, packages and vulnerabilities
on both architectures; preserve non-root and read-only runtime and all
HTTP/HTTPS and upgrade tests. Coordinate schema compatibility and explicit
migration ownership with #37. Review version and source commit, build once,
test and scan the exact OCI digests, retain signed provenance and attest SBOM,
then publish immutable release digests only after all required checks and
maintainer approval. Rebuilds require new checks. A green candidate job alone
does not authorise a supported production release or deployment.

The GitHub-hosted runner labels and Trivy reporting format are documented
upstream: [runner labels](https://docs.github.com/en/actions/reference/runners/github-hosted-runners),
[Trivy reporting](https://trivy.dev/docs/latest/guide/configuration/reporting/).
