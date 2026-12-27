# Redirect benchmark (synthetic development preview)

This optional workflow measures the supported Alpine PHP-FPM / Nginx /
MariaDB runtime on a fresh hosted runner. It is a reproducible diagnostic
for incremental architecture work (#45), not a production capacity claim,
load-testing service, stable-release gate or substitute for security tests.

## Run

After reviewing the exact branch, manually run **Bounded redirect benchmark
(synthetic only)** in GitHub Actions. It also runs on PRs changing the
benchmark harness itself. Existing mandatory CI workflows are unchanged.
Only the hosted AMD64 runner is selected to keep the workload bounded.
Artifacts are retained for seven days. Check the exact revision's ordinary
security, compatibility and supported-container checks separately.

The script requires explicit CI fixture markers. It refuses pre-existing
matching container, volume and network names, secrets, or image tags.
It creates an isolated, labelled disposable Compose project, publishes only
Nginx to fixed loopback `127.0.0.1:18280`, verifies image IDs, ownership and
database network isolation, seeds a single new synthetic alias, and cleans
up only its own resources. The build can contact fixed package/image
sources; the measurement client makes no external requests. Do not run
the harness against an existing or public instance.

## What is measured

- The preflight HEAD must return 302 and the fixed synthetic Location
  without incrementing analytics. There is no redirect following.
- Ten warmup GETs, then 100 single-connection and 100 four-connection GETs. The PHP cURL multi client dispatches batches of up to four.
  All target the same freshly generated fixture alias; only status 302
  with exactly the expected Location counts as success. There is no
  configurable target, request count or concurrency.
- Each GET uses a new direct loopback HTTP connection, no TLS/proxy/DNS
  measurement, and a two-second total transfer timeout. A 30-second phase
  deadline prevents starting new requests beyond the deadline. A failed
  warmup or measured phase prevents later phases.
- Report successful requests per second over phase wall time; nearest-rank
  p50, p95 and p99 milliseconds for successful response headers,
  successful/attempted/scheduled counts and categorized failures (including
  skipped requests). Any incorrect response fails the workflow.
- Read the click count after the run. This includes warmup and may be less
  than the GET count under the existing best-effort analytics write
  budget. It is not a lossless analytics measurement.
- Report exact source revision, VERSION, run/attempt, UTC time, CPU count
  and model where available, RAM, kernel, architecture, PHP, Nginx,
  MariaDB client, benchmark PHP/libcurl and Docker versions, and all three local image IDs.
  Release checks and country lookups are disabled in this fixture.

Use the attached `redirect-benchmark.json` to compare repeated runs at the
same concurrency, client implementation, runtime and runner class. Shared hosted runner and
package variation, short sample size, new-connection overhead, analytics
budget and single hot alias all affect the result. Do not extrapolate these
numbers to internet latency, peak sustained traffic, multi-instance
throughput or a scalability SLA. Report the exact run with any numbers,
repeat before drawing conclusions, and benchmark the next architecture
slice on equivalent synthetic infrastructure.
