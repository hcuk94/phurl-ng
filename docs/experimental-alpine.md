# Experimental slim Alpine runtime (not production-ready)

This optional candidate compares PHP 8.4 FPM on supported Alpine 3.25 with an unprivileged nginx frontend from Alpine 3.25 main. The default Apache Compose remains unchanged. Only the nginx service publishes a host port (loopback by default). FPM and the database are never published, nginx cannot read PHP files or DB secrets, and the database lives on a separate internal network. Both app containers run non-root with a read-only root and temporary files in /tmp. Explicitly attach the existing production reverse proxy to the loopback port only after this experiment is independently reviewed; this PR does not deploy anything.

The candidate CI requires GitHub Actions, explicit disposable-fixture opt-in and a valid run/attempt/architecture. It reuses the baseline candidate fixture helper: collisions by project label/name are rejected immediately before startup, every resource is uniquely marked, and cleanup refuses to remove foreign resources or unrelated secrets. Native checks also verify the complete historical notice in all four built images and check fresh-schema readiness through the FPM migration CLI.

The PHP and Alpine base images are pinned to the exact immutable index digests qualified on both native architectures. Candidate CI reads those pins from the Dockerfiles, records them and the exact built image IDs, then scans both components and the current Apache and DB baseline with one Trivy DB snapshot on each native arch. Alpine package repositories are mutable; do not claim byte reproducibility, and note that distro vulnerability databases can differ. Local image size and compressed Docker archive measurements are not registry transfer sizes.

For **disposable development fixtures only**, using Docker Compose 2.24.4+ and a new project (never combine with an existing production volume), create test secrets as in existing CI and opt into both files:

    docker compose -p phurl-alpine-sandbox -f compose.yml -f compose.experimental-alpine.yml build
    docker compose -p phurl-alpine-sandbox -f compose.yml -f compose.experimental-alpine.yml up -d --no-build --pull never

The override includes the same DB fixture as the default stack. Do not point it at existing database data. For cleanup, use the same project/file arguments and `down -v` **only** for disposable test volumes.

The nginx route allowlist deliberately mirrors the existing Apache allowlist and permits PHP scripts by fixed names only. If routes change, both configurations need regression tests. The candidate invokes the existing HTTP/admin suite, concurrent quota/allocation/redirect checks, an explicit denied-route matrix and actual local reputation evaluation in the same FPM image. The browser test runs on AMD64, including charts, privacy scopes and password retry protection. Both native builds retain package inventory, SBOMs, raw scan results and image sizes. Report generation is not security approval.

Before any default-runtime change or publishing: use exact platform digest security gates (#44), review all reported findings and library versions, complete integrated backup/upgrade and migration tests (#37), verify headers and proxy edge cases including trusted proxies and opt-in offline country attribution, load/latency and cold-start benchmarking, review process lifecycle/restart behavior, and agree on deployment/rollback docs and release approvals. No registry push or deploy is implemented here.

## Same-volume transition rehearsal (synthetic CI only)

On both native architectures the isolated candidate now rehearses the
FPM/nginx → incumbent Apache → FPM/nginx sequence with the same verified
database image and exact named synthetic volume. It stops writers and
gracefully stops the database, removes **containers only** (not the volume),
then starts the other topology from already built exact images without
pulling or rebuilding. A complete deterministic logical database digest is
compared before and after each transition, the schema check passes, retained
protected, policy-blocked and ordinary links behave correctly, and only
the correct frontend publishes the loopback port. The final FPM topology
has a private back network; the DB and FPM have no published ports.

This measures cold transition/reversal, not zero downtime, a production
migration or a reason to re-use the disposable CI commands on real data.
A real cutover needs a verified independent backup, traffic maintenance
window, exact image/configuration evidence, and explicit operator approval.
Recreating the DB **container** for a network change is not the same as
deleting or migrating its named data volume. Never use down -v on a
retained deployment. The incumbent Apache image remains vulnerable in
reported comparison scans, so rollback to it is a distinct risk decision;
after supported-runtime promotion prefer an earlier verified FPM/web pair.
Schema-changing releases require their own separate backup/restore and
explicit migration plan; this rehearsal uses a single compatible schema.
