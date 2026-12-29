# Contributing to Phurl-ng

Phurl-ng is a maintained continuation of the historical PHP Phurl project. We welcome focused fixes and contributions that preserve its familiar, straightforward workflows while improving security, reliability, usability and maintainability.

## Licensing

Submit new contributions under [BSD-3-Clause](LICENSE) only if you have the
right to license the material. Preserve existing copyright and third-party
notices; identify new bundled material and its provenance in
[licensing and attribution](docs/licensing.md). Do not assume that historical
material can be relicensed on another author's behalf.

## Coordinate first

- Search the existing issues and PRs before starting. Create or claim one issue with an expected outcome and scope; assign it to the contributor doing the work. Coordinate with the other maintainer before changing shared areas, especially database schemas, authentication, routing, release workflows and common UI assets.
- Use a short-lived branch from the **current** `master`, e.g. `fix/123-expiry-form` or `feature/123-versioned-migrations`. Do not commit directly to `master`, force-push shared branches, or bypass CI.
- Open a draft PR early (link the issue and use `Fixes #N` only when it will be fully resolved). Keep changes focused. Comment on the issue when starting, encountering a blocker or handing off work; avoid duplicate parallel implementations.
- Review each other’s PRs for correctness, security and compatibility. The release coordinator merges against the latest reviewed exact commit after CI and security review. Consequential authentication, authorization, privacy, schema, or public API changes require independent review and explicit migration/rollback reasoning. Routine small fixes can be reviewed promptly without unnecessary process.
- Use issues and PRs as the durable record of decisions, ownership and tests. Keep private deployment information and personal information out of public discussions.

## Engineering and UI standards

- Keep the product PHP-native, retain original Phurl features and identity where practical, and use incremental changes rather than wholesale rewrites. PHP 8.4/8.5 and the supported MariaDB container are the current test targets. Avoid unnecessary dependencies or external services.
- Follow existing code conventions; write clear typed, single-purpose helpers, bound PDO statements and strict input validation. Validate at the request/authorization boundary and escape output for its actual context. Keep API response compatibility unless a deliberate documented version change is needed.
- Prefer simple semantic HTML, progressive enhancement with native JavaScript, accessible labels, keyboard-friendly controls and responsive layouts. Normal form operations should work without JavaScript where practical. Test desktop and mobile behavior, empty/error states and the original user workflow.
- Use prepared statements; no plaintext secrets, default credentials, unsafe URL schemes, arbitrary server-side destination fetching, or logging of credentials, reset tokens, user URLs, or unnecessary personal data. State changes must require the intended authenticated role, CSRF protection for browser sessions, and appropriate confirmation. Check ownership, permission changes, session invalidation and denial cases.
- Treat all external links, issue content, PR source and provider responses as untrusted. Do not run arbitrary code with credentials, broaden external permissions, or disable security protections to make tests pass. Report suspected vulnerabilities privately via [SECURITY.md](SECURITY.md); never put exploit details or real user data in a public issue.

## Tests and releases

- Test the smallest relevant change first, then the affected public entry points. All tests use synthetic fixture accounts and destinations (such as `example.org`) in disposable isolated environments; never use production credentials, real links, personal data, or shared live databases.
- CI covers PHP 8.4/8.5 syntax, security and regression tests, Compose lifecycle, and real Chrome over HTTPS. Run the relevant tests locally if possible; the CI workflow is `.github/workflows/ci.yml`. For isolated containers use the repository's Compose instructions with fresh test secrets and a separate project/volume; the HTTP/browser scripts in `tests/` exercise real workflows. Never run them against a live service. `tests/admin-users-fixture.php` is an isolated CI fixture only.
- An exact PR head must pass required tests and security workflows. Review actual static-analysis findings and container vulnerabilities: green upload status alone is not evidence of zero findings. Fix all newly introduced findings; document genuinely unavoidable applicability and upstream patches without blanket suppression. Update tests, docs and relevant compatibility notes with each behavior change.
- Review the exact diff and current base again before merging; rerun tests after substantive rebases. Use a regression test that fails before the change and passes afterward where feasible.
- Schema changes need an explicit version, forward migration and retained-data test, preflight and backup/restore guidance, idempotent reruns and a clear rollback boundary. MariaDB DDL can commit independently, so do not assume an entire migration is transactional. Preserve aliases, owners, tombstones, statistics and credentials. No silent destructive or historical imports; test only on disposable data.
- Releases are versioned independently in `VERSION`. The release coordinator advances the version for a tested cumulative release and publishes a tag matching that revision; do not change `VERSION` in parallel feature branches unless agreed. Do not retag a published release. Pre-releases remain labelled as such until the supported product, migrations and security gates are ready.
- Product code, CI and public examples are deployment-neutral. The release coordinator validates the exact candidate in a separate environment, verifies compatibility and rollback, then handles any explicitly authorized real deployment. Contributors must not access operating credentials or change production infrastructure as part of a PR.

## Pull request checklist

Explain what changed, why, which issues are resolved, before/after behavior, exact tests and any risk or upgrade implications. Make remaining gaps explicit. Thank other contributors for useful feedback and use review to collaborate, not to race.
