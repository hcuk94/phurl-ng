# Offline candidate kit (development preview)

The [supported Alpine runtime qualification](experimental-alpine.md) workflow
builds, scans and tests the same three app, web and database image IDs on
native AMD64 and ARM64. After successful smoke and vulnerability gates, it now
constructs and verifies a local Docker image archive without another build or
scan. The Apache comparison image is never packed. Normal push and PR runs
validate packaging but do not retain a downloadable kit.

To retain downloadable artifacts, run **Supported Alpine runtime qualification**
manually in GitHub Actions, selecting a reviewed revision and enabling
**Retain the qualified offline development-preview kit (no publication)**.
Each successful architecture job retains its own kit, named for VERSION,
short source revision and architecture, for seven days. The manifest and local
image tags use the full revision. A kit is not a multi-architecture OCI index.
Do not dispatch on unreviewed source or interpret this one workflow's success
as a complete release qualification; check all other required exact-revision
workflows and the current preview restrictions.

Each kit contains:

- A gzip-compressed Docker image save archive containing only the three
  versioned candidate tags. The workflow verifies that the archive manifest
  contains those tags, config digests match the previously tested image IDs,
  source-revision labels and platforms match, and each referenced layer's
  uncompressed SHA-256 matches its image config diff ID. Shared members are
  hashed once without extraction (raw tar or gzip; other formats fail closed).
  The dependency-free Node verifier accepts the ordinary Docker-save tar
  records only; duplicate, malformed, truncated, unsafe-path and special entries
  are rejected. Bounds cover entry count (4096), archive/layer size (8 GiB),
  metadata (1 MiB) and end padding (1 MiB).
- The exact source Compose definition and an offline candidate override
  using those local tags with pull policy never. The merged configuration is
  checked before archiving. Nothing is built or pulled when starting with the
  documented no-build / pull-never options.
- VERSION, full commit, platform and workflow run/attempt metadata, the
  verbatim root and historical project licence notices, compiled gosu/Go
  licence and patent notices with source attribution exported directly from
  the qualified database image, and PHP source archive and verbatim
  licence, notice and patent texts from the qualified app image, smoke
  result, supported image sizes, package
  inventory, raw Trivy results, SBOMs, and exact security-exception policy.
- README.txt and SHA256SUMS covering the package's files. No environment file,
  database dump, test credentials, container export or named volume is retained.

Use the archive only in a separate matching-architecture Docker environment
with new synthetic volumes. Verify the SHA256SUMS, review the exact run,
check local tag collisions, load the archive and confirm loaded image IDs
against manifest.json before using the Compose instructions in README.txt.
Create fresh private secrets and a trusted local HTTPS proxy as described in
the [deployment guide](deployment.md); set PHURL_RELEASE_CHECK=0 if evaluating
without outbound connectivity.

This is a practical offline preview handoff, **not** a published registry
release, signed provenance, a production backup or support approval.
Checksums detect corruption, not authenticity; obtain the artifact from
the reviewed repository and matching workflow run. The source, version,
image config IDs and archive checksum identify what was evaluated, but
package repositories can change and subsequent builds need not be
byte-reproducible. GitHub owner governance, immutable registry distribution,
attestation, complete third-party and base-image notice review, and stable
release sign-off still require separate review.
