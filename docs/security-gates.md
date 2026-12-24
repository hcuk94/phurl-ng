# Merge and release security gates

The **Security scanning** workflow runs on candidate PRs, master, maintenance
branches, version tags, a weekly schedule and manual requests, and is reusable
with `workflow_call`. The repository owner must require its stable named checks
**Semgrep gate**, **Application image gate**, and **Database image gate** in branch
protection/rulesets. This workflow does not modify repository rules or publish anything.
The ordinary compatibility and integration tests must also pass.

- Semgrep runs with `--strict --error` and validates its SARIF output. Active findings,
  operational errors and missing/malformed reports fail the job. Existing narrow
  source-level suppressions need explicit code review.
- Each runtime image is built from the candidate revision and scanned with Trivy
  for OS and library HIGH/CRITICAL findings, including those for which no fix is
  offered. The exact JSON report is converted to SARIF for code scanning; raw JSON
  and SARIF remain available as workflow artifacts on findings-related failures.
  The scanner must exit successfully and produce the expected container identity
  and nonempty OS package inventory; missing/malformed reports fail the gate.
- A candidate image gate validates the specific image report. Release publishing
  must independently enforce the same gate against the exact images/digests
  it intends to distribute, not rely solely on a green earlier source build.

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

## Experimental native Alpine candidate checks

The experimental comparison workflow runs independently on native AMD64 and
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

These checks do not select Alpine as the supported runtime, waive findings in
the existing Apache Application image gate, publish images, or authorize any
deployment. The Apache comparison inside the experimental workflow remains
report-only; the separate Apache security workflow remains authoritative.
