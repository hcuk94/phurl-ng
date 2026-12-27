# Merge and release security gates

The supported container runtime is Alpine PHP-FPM plus internal Nginx and
MariaDB. Development previews are still not stable release approvals.
The native AMD64 and ARM64 jobs must scan and exercise the exact supported
app, web and database images. The previous Debian/Apache application is
retained only as a separately labelled comparison/reversal fixture; its
reported findings are not suppressed, but it is not a supported release image.

- The source workflow uploads the full Semgrep SARIF report and fails closed
  on active findings or missing/malformed input.
- The supported security workflow builds FPM, Nginx and DB, applies strict
  Trivy HIGH/CRITICAL gates without ignoring unfixed findings, using exact
  local image identities and the same vulnerability database. Stable SARIF
  categories trivy-app, trivy-web and trivy-db represent the current supported
  components (no manual dismissal of historic Apache findings).
- Native qualification independently builds, scans and tests the same
  image IDs on AMD64 and ARM64. Package inventories, raw JSON and SBOMs
  are retained. The Apache comparison evidence remains separate.
- A future registry distribution must run the same gate against the exact
  image digests distributed. An earlier successful source build is not
  sufficient. No registry publication or production deployment is triggered
  by these workflows.

## Temporary, reviewed exceptions

Default policy is empty: **no findings are pre-approved**. A passing gate with
exceptions is not evidence of zero known vulnerabilities. Existing unavoidable
HIGH/CRITICAL findings remain blockers until actually remediated or individually
reviewed and approved. Never generate an allowlist from a scan automatically.
Do not add a global Trivy ignorefile, ignore-unfixed or a broad baseline.

`.github/security-exceptions.json` is a versioned review policy, not a scanner
configuration. Every entry requires all of these exact fields (example only,
not a real vulnerability or approved exception):

```json
{
  "schemaVersion": 1,
  "exceptions": [
    {
      "image": "app",
      "vulnerabilityId": "CVE-2099-12345",
      "package": "fixture-package",
      "installedVersion": "1.0-1",
      "reason": "Document the actual exposure, mitigation and why remediation is unavailable.",
      "owner": "reviewing-maintainer",
      "review": "https://github.com/hcuk94/phurl-ng/issues/44",
      "expiresOn": "2099-01-10"
    }
  ]
}
```

Use `app`, `web` or `db` for the image; exact vulnerability, package and installed version
are matched, without wildcards. An exception expires at midnight UTC at the
start of its stated date, with at most 30 days remaining. The example date is
illustrative and would fail the live policy. Link to the actual reviewed issue
or PR recording the explicit acceptance of the risk (use private disclosure for
sensitive security details). A named owner must monitor the upstream fix and
remove/renew the exception only after fresh review. Having a review URL is not
itself approval: a maintainer must verify that approval when merging.
An expired exception fails its image gate, even if the finding has disappeared;
remove obsolete entries. Any finding for which Trivy now reports a fixed
version blocks irrespective of an exception. A version change or new finding
needs its own review, not automatic reuse.

Local policy verification uses only synthetic fixtures:

```sh
node --test tests/security-gate.test.mjs
```

For the release workflow (#39), run this same verifier on the real Trivy JSON
produced for each exact candidate image (scan using `--list-all-pkgs`,
`--scanners vuln`, `--severity HIGH,CRITICAL`, no ignores, and fail on scanner exit):

```sh
node scripts/security-gate.mjs trivy app app-scan.json .github/security-exceptions.json "$APP_IMAGE_REF"
node scripts/security-gate.mjs trivy db db-scan.json .github/security-exceptions.json "$DB_IMAGE_REF"
node scripts/security-gate.mjs semgrep semgrep.sarif
```

Use the exact artifact name reported by Trivy. Verifier exit status 0 means
the policy passed, 1 denotes blocking findings, and 2 denotes invalid or
unavailable input. Scanner execution itself must also succeed. The gate logs
blocking findings and every accepted exception separately so release notes
can report the real state.

## Native supported Alpine checks

The supported qualification workflow runs independently on native AMD64 and
ARM64. Its named **Alpine candidate gate (linux/amd64)** and **Alpine candidate
gate (linux/arm64)** checks require scanning and smoke-testing the same FPM,
nginx and database image IDs, and enforce the above policy under scopes
`app`, `web`, and `db` respectively. Scanner version, artifact name,
image ID and Linux architecture are validated. Raw JSON, CycloneDX SBOM and
comparison evidence are retained even if a finding blocks a candidate.
For example, the strict identity form is:

```sh
node scripts/security-gate.mjs trivy web web-scan.json .github/security-exceptions.json "$WEB_IMAGE_REF" "$WEB_IMAGE_ID" arm64
```

These checks do not waive prior Apache findings, publish images or authorise
deployment. The Apache comparison evidence is report-only and is retained
separately, with the same exact-image scanner results. The supported app
and web must pass even if the comparison image has unfixed findings.

## Required check contexts for master

This is the repository-owner follow-up to [#43](https://github.com/hcuk94/phurl-ng/issues/43)
and [#44](https://github.com/hcuk94/phurl-ng/issues/44). Successful CI alone does
not configure branch protection. The repository owner must enable and verify
the relevant protection or ruleset separately.

GitHub Actions job display names are the check contexts, independent of the
internal YAML job IDs. GitHub [recommends unique job names](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches)
when requiring status checks. The former `container` context appeared in two
different workflows, so it must not be used as a required context.

### Proposed mandatory checks

For pull requests targeting `master`, require each context below from its
expected GitHub Actions source. Confirm the actual check-run names on a fresh
PR against the current master after this change merges; a workflow name or
a step name is not the check context.

| Workflow | Required check-run names |
| --- | --- |
| PHP compatibility and security | `php (8.4)`, `php (8.5)`, `Supported container lifecycle and HTTPS browser` |
| Security scanning | `semgrep`, `Supported runtime vulnerability gate` |
| Supported Alpine runtime qualification | `Alpine candidate gate (linux/amd64)`, `Alpine candidate gate (linux/arm64)` |
| Authentication concurrency | `Concurrent authentication and protected links` |
| Schema migrations | `migration (8.4)`, `migration (8.5)` |
| Legacy 2.4.2 data import | `legacy-import (8.4)`, `legacy-import (8.5)` |
| Backup and restore rehearsal | `restore`, `ARM64 supported Alpine backup and restore` |
| Administrator database maintenance | `maintenance`, `static` |

The two renamed jobs retain their former YAML IDs (`container`) and all
steps and failure semantics. The security policy above remains unchanged.
Both native architectures and all three supported image gates remain mandatory.

The Apache comparison workflow (`Candidate (linux/amd64)` and
`Candidate (linux/arm64)`) remains report-only for vulnerability findings;
it does **not** qualify supported runtime images and must not replace the
native supported gates. Review its retained evidence separately. The
attribution-notice job is path-filtered: review it whenever applicable,
but do not globally require it as a status context on every PR because a
skipped workflow can leave a required check pending indefinitely. Review
code-scanning, secret-scanning and dependency alerts separately in GitHub;
do not configure an assumed CodeQL PHP check.

### Owner-only rollout and verification

1. Merge this narrow naming change only after its exact PR checks pass and
   the other maintainer approves it. Confirm the new contexts have appeared
   on the current master and a fresh master-targeted PR.
2. Under **Settings → Rules → Rulesets** (or branch protection settings),
   target the default branch `master`. Require a pull request, approval
   from the other maintainer, conversation resolution, and successful
   status checks listed above on the up-to-date candidate. Restrict bypass,
   force-push and deletion; do not permit routine administrator bypasses.
   Select the expected GitHub Actions integration when offered.
3. If an existing rule refers to the legacy `container` context, replace
   that ambiguous entry with **both** distinct checks together, coordinated
   with the merge. Do not temporarily remove security checks to obtain a
   green PR. Check every affected open PR's current-base CI again.
4. Record the actual active ruleset/protection readback in #43. In a
   controlled test PR, demonstrate that a failed mandatory context blocks
   merging and a clean reviewed PR qualifies; no deliberate failure on
   master, no bypass, and no production deployment. A missing, cancelled,
   skipped or ambiguous mandatory check is not acceptable release evidence,
   even if the interface would permit it.
5. If enabling merge queue later, first update and qualify the appropriate
   workflow triggers for `merge_group`; otherwise the required checks
   may not run for that candidate. Do not enable it as part of this change.

If additional required workflows are integrated later, review their
actual triggers and contexts before updating the protection list. These
checks do not publish images or tags, approve a stable release, or authorise
deployment.
