import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { test } from 'node:test';
import { evaluateSemgrep, evaluateTrivy } from '../scripts/security-gate.mjs';

const image = 'app';
const artifact = 'phurl-security:local';
const now = Date.parse('2026-01-01T12:00:00Z');
const cleanPolicy = () => ({ schemaVersion: 1, exceptions: [] });
const vuln = {
    VulnerabilityID: 'CVE-2099-12345', PkgName: 'fixture-package', InstalledVersion: '1.0-1',
    Severity: 'HIGH', FixedVersion: '',
};
const report = (...findings) => ({
    SchemaVersion: 2, ArtifactType: 'container_image', ArtifactName: artifact,
    Metadata: { ImageID: 'sha256:' + '0'.repeat(64) },
    Results: [{
        Target: artifact + ' (debian fixture)', Class: 'os-pkgs', Type: 'debian',
        Packages: [{ Name: vuln.PkgName, Version: vuln.InstalledVersion }],
        ...(findings.length ? { Vulnerabilities: findings } : {}),
    }],
});
const exception = (fields = {}) => ({
    image, vulnerabilityId: vuln.VulnerabilityID, package: vuln.PkgName,
    installedVersion: vuln.InstalledVersion, reason: 'Synthetic fixture for temporary exception.',
    owner: 'test-owner', review: 'https://github.com/hcuk94/phurl-ng/issues/44',
    expiresOn: '2026-01-10', ...fields,
});
const policy = (...exceptions) => ({ schemaVersion: 1, exceptions });
const run = (data, approved = cleanPolicy()) => evaluateTrivy(data, approved, image, artifact, now);

test('clean populated Trivy report passes, including omitted Vulnerabilities', () => {
    assert.deepEqual(run(report()), { total: 0, blocking: [], accepted: [] });
});
test('HIGH and CRITICAL block while lower severities do not', () => {
    const result = run(report(vuln, { ...vuln, Severity: 'CRITICAL', VulnerabilityID: 'CVE-2099-12346' }, { ...vuln, Severity: 'MEDIUM' }));
    assert.equal(result.total, 2);
    assert.equal(result.blocking.length, 2);
    assert.equal(result.accepted.length, 0);
});
test('reviewed unexpired exact exception permits only its exact match', () => {
    const result = run(report(vuln, { ...vuln, InstalledVersion: '1.0-2' }, { ...vuln, PkgName: 'fixture-other' }), policy(exception()));
    assert.equal(result.accepted.length, 1);
    assert.equal(result.blocking.length, 2);
    assert.equal(result.accepted[0].expiresOn, '2026-01-10');
    assert.equal(run(report(vuln), policy(exception({ image: 'db' }))).blocking.length, 1);
});
test('expiry is exclusive at midnight UTC, and >30-day exceptions are prohibited', () => {
    assert.throws(() => run(report(vuln), policy(exception({ expiresOn: '2026-01-01' }))), /Expired exception/);
    assert.throws(() => run(report(), policy(exception({ expiresOn: '2025-12-31' }))), /Expired exception/);
    assert.throws(() => run(report(vuln), policy(exception({ expiresOn: '2026-02-01' }))), /30-day/);
    assert.throws(() => run(report(vuln), policy(exception({ expiresOn: '2026-02-30' }))), /Invalid exception/);
});
test('fix available blocks previously excepted vulnerability', () => {
    assert.equal(run(report({ ...vuln, FixedVersion: '1.0-2' }), policy(exception())).blocking[0].why, 'fix available');
});
test('wildcards, missing review, duplicates and malformed policy fail closed', () => {
    assert.throws(() => run(report(vuln), policy(exception({ package: '*' }))), /Malformed exception/);
    assert.throws(() => run(report(vuln), policy(exception({ review: '' }))), /Malformed exception/);
    assert.throws(() => run(report(vuln), policy(exception(), exception())), /Duplicate exception/);
    assert.throws(() => run(report(vuln), { exceptions: [] }), /Invalid exception policy/);
});
test('missing, malformed, wrong-image and incomplete reports fail closed', () => {
    assert.throws(() => run({}), /Malformed Trivy/);
    assert.throws(() => run({ ...report(), ArtifactName: 'other:local' }), /wrong artifact/);
    assert.throws(() => run({ ...report(), Results: [] }), /no scanned targets/);
    const missingInventory = report();
    delete missingInventory.Results[0].Packages;
    assert.throws(() => run(missingInventory), /no populated OS package inventory/);
    const malformedFindings = report();
    malformedFindings.Results[0].Vulnerabilities = {};
    assert.throws(() => run(malformedFindings), /must be an array/);
    assert.throws(() => run(report({ ...vuln, Severity: '' })), /Malformed Trivy vulnerability/);
});
const finding = {
    ruleId: 'fixture.rule',
    locations: [{ physicalLocation: { artifactLocation: { uri: 'fixture.php' }, region: { startLine: 1 } } }],
};
const sarif = (...findings) => ({
    version: '2.1.0',
    runs: [{ tool: { driver: { name: 'Semgrep' } }, results: findings }],
});
test('Semgrep gate counts active versus source-suppressed findings', () => {
    assert.equal(evaluateSemgrep(sarif()).blocking.length, 0);
    const result = evaluateSemgrep(sarif(finding,
        { ...finding, suppressions: [{ kind: 'inSource' }] },
        { ...finding, suppressions: [{ kind: 'inSource', status: 'underReview' }] },
        { ...finding, suppressions: [{ kind: 'external', status: 'accepted' }] }));
    assert.equal(result.blocking.length, 3);
    assert.equal(result.suppressed, 1);
});
test('Semgrep reports must contain results and successful invocations if supplied', () => {
    assert.throws(() => evaluateSemgrep({ version: '2.1.0', runs: [] }), /no completed scan/);
    const malformed = sarif();
    delete malformed.runs[0].results;
    assert.throws(() => evaluateSemgrep(malformed), /must be an array/);
    const failed = sarif();
    failed.runs[0].invocations = [{ executionSuccessful: false }];
    assert.throws(() => evaluateSemgrep(failed), /invocation failed/);
    assert.throws(() => evaluateSemgrep(sarif({ ruleId: 'incomplete' })), /Malformed Semgrep finding/);
});

test('CLI succeeds for clean scans and exits nonzero for findings, missing and invalid reports', () => {
    const dir = mkdtempSync(join(tmpdir(), 'phurl-security-gate-'));
    try {
        const reportPath = join(dir, 'report.json');
        const policyPath = join(dir, 'policy.json');
        const scriptPath = fileURLToPath(new URL('../scripts/security-gate.mjs', import.meta.url));
        const trivy = (...args) => spawnSync(process.execPath, [scriptPath, 'trivy', image, reportPath, policyPath, artifact, ...args], { encoding: 'utf8' });
        const semgrep = () => spawnSync(process.execPath, [scriptPath, 'semgrep', reportPath], { encoding: 'utf8' });
        writeFileSync(policyPath, JSON.stringify(cleanPolicy()));
        assert.equal(trivy().status, 2);
        writeFileSync(reportPath, 'not json');
        assert.equal(trivy().status, 2);
        writeFileSync(reportPath, JSON.stringify(report()));
        assert.equal(trivy().status, 0);
        writeFileSync(reportPath, JSON.stringify(report(vuln)));
        assert.equal(trivy().status, 1);
        const future = new Date(Date.now() + 5 * 86400000).toISOString().slice(0, 10);
        writeFileSync(policyPath, JSON.stringify(policy(exception({ expiresOn: future }))));
        const accepted = trivy();
        assert.equal(accepted.status, 0);
        assert.match(accepted.stdout, /PASS WITH REVIEWED EXCEPTIONS/);
        writeFileSync(reportPath, JSON.stringify(sarif()));
        assert.equal(semgrep().status, 0);
        writeFileSync(reportPath, JSON.stringify(sarif(finding)));
        assert.equal(semgrep().status, 1);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('web gate accepts only exact Linux image ID and platform', () => {
    const expected = { id: 'sha256:' + '0'.repeat(64), architecture: 'arm64' };
    const webReport = (...findings) => {
        const data = report(...findings);
        data.Metadata.ImageConfig = { os: 'linux', architecture: 'arm64' };
        return data;
    };
    const web = (data, approved = cleanPolicy(), identity = expected) =>
        evaluateTrivy(data, approved, 'web', artifact, now, identity);
    assert.equal(web(webReport()).total, 0);
    assert.equal(web(webReport(vuln)).blocking.length, 1);
    assert.equal(web(webReport(vuln), policy(exception())).blocking.length, 1);
    assert.equal(web(webReport(vuln), policy(exception({ image: 'web' }))).accepted.length, 1);
    assert.throws(() => web(report()), /does not match/);
    assert.throws(() => web(webReport(), cleanPolicy(), { ...expected, architecture: 'amd64' }), /does not match/);
    assert.throws(() => web(webReport(), cleanPolicy(), { ...expected, id: 'sha256:' + '1'.repeat(64) }), /does not match/);
    assert.throws(() => web(webReport(), cleanPolicy(), { ...expected, id: '' }), /Invalid expected/);
    const damaged = webReport();
    damaged.Results[0].Packages = [];
    assert.throws(() => web(damaged), /no populated OS package inventory/);
});
