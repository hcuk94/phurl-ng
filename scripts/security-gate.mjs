// Fail closed on malformed scan results. No implicit baseline is accepted.
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

const DAY = 24 * 60 * 60 * 1000;
const SEVERITIES = new Set(['UNKNOWN', 'LOW', 'MEDIUM', 'HIGH', 'CRITICAL']);
const BLOCKING = new Set(['HIGH', 'CRITICAL']);
const IMAGES = new Set(['app', 'web', 'db']);
const object = value => value !== null && typeof value === 'object' && !Array.isArray(value);
const nonempty = value => typeof value === 'string' && value.trim().length > 0 && value === value.trim();
const exact = value => nonempty(value) && !/[\x00-\x20\x7f*?]/.test(value);
const fail = message => { throw new Error(message); };

function requireArray(value, description) {
    if (!Array.isArray(value)) fail(description + ' must be an array');
    return value;
}

function dateValue(value) {
    if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) fail('Invalid exception expiresOn; use YYYY-MM-DD (UTC)');
    const time = Date.parse(value + 'T00:00:00Z');
    if (!Number.isFinite(time) || new Date(time).toISOString().slice(0, 10) !== value) fail('Invalid exception date: ' + value);
    return time;
}

function identity(image, id, pkg, version) {
    return JSON.stringify([image, id, pkg, version]);
}

function exceptionMap(policy, image, now) {
    if (!object(policy) || policy.schemaVersion !== 1 || Object.keys(policy).sort().join(',') !== 'exceptions,schemaVersion') {
        fail('Invalid exception policy schema');
    }
    const entries = requireArray(policy.exceptions, 'Exceptions');
    const map = new Map();
    const seen = new Set();
    for (const e of entries) {
        if (!object(e) || Object.keys(e).sort().join(',') !== 'expiresOn,image,installedVersion,owner,package,reason,review,vulnerabilityId'
            || !IMAGES.has(e.image) || !exact(e.vulnerabilityId) || !exact(e.package) || !exact(e.installedVersion)
            || !nonempty(e.reason) || e.reason.length < 10
            || !nonempty(e.owner) || !/^[A-Za-z0-9][A-Za-z0-9-]{0,38}$/.test(e.owner)
            || !nonempty(e.review) || !/^https:\/\/github\.com\/hcuk94\/phurl-ng\/(?:issues|pull)\/[1-9]\d*$/.test(e.review)) {
            fail('Malformed exception: exact image, vulnerability, package, installed version, owner, justification, review and expiry are required');
        }
        const expires = dateValue(e.expiresOn);
        const key = identity(e.image, e.vulnerabilityId, e.package, e.installedVersion);
        if (seen.has(key)) fail('Duplicate exception: ' + key);
        seen.add(key);
        if (e.image !== image) continue;
        if (expires <= now) fail('Expired exception: ' + key + ' (expired ' + e.expiresOn + ' UTC)');
        if (expires - now > 30 * DAY) fail('Exception exceeds maximum 30-day review window: ' + key);
        map.set(key, e);
    }
    return map;
}

export function evaluateTrivy(report, policy, image, artifactName, now = Date.now(), expectedImage = undefined) {
    if (!IMAGES.has(image) || !nonempty(artifactName)) fail('Expected an app, web or db image scope and the exact scanned artifact name');
    const approved = exceptionMap(policy, image, now);
    if (!object(report) || report.SchemaVersion !== 2 || report.ArtifactType !== 'container_image' || report.ArtifactName !== artifactName
        || !object(report.Metadata) || !/^sha256:[a-f0-9]{64}$/.test(report.Metadata.ImageID || '')) {
        fail('Malformed Trivy container report or wrong artifact identity');
    }
    if (expectedImage !== undefined) {
        if (!object(expectedImage) || !/^sha256:[a-f0-9]{64}$/.test(expectedImage.id || '')
            || !['amd64', 'arm64'].includes(expectedImage.architecture)) fail('Invalid expected image ID or architecture');
        if (report.Metadata.ImageID !== expectedImage.id || report.Metadata.ImageConfig?.os !== 'linux'
            || report.Metadata.ImageConfig?.architecture !== expectedImage.architecture) {
            fail('Trivy report does not match the expected exact image ID and Linux architecture');
        }
    }
    const targets = requireArray(report.Results, 'Trivy Results');
    if (targets.length === 0) fail('Trivy report contains no scanned targets');
    let osInventory = false;
    const blocking = [];
    const accepted = [];
    let total = 0;
    for (const target of targets) {
        if (!object(target) || !nonempty(target.Target) || !nonempty(target.Type) || !nonempty(target.Class)) fail('Invalid Trivy target');
        if (target.Packages !== undefined && !Array.isArray(target.Packages)) fail('Malformed Trivy package inventory');
        if (target.Class === 'os-pkgs' && Array.isArray(target.Packages) && target.Packages.length > 0) {
            if (target.Packages.some(pkg => !object(pkg) || !nonempty(pkg.Name) || !nonempty(pkg.Version))) fail('Incomplete Trivy OS package inventory');
            osInventory = true;
        }
        // The Trivy JSON writer omits Vulnerabilities when there are no findings.
        const findings = target.Vulnerabilities === undefined ? [] : requireArray(target.Vulnerabilities, 'Trivy Vulnerabilities');
        for (const v of findings) {
            if (!object(v) || !exact(v.VulnerabilityID) || !exact(v.PkgName) || !exact(v.InstalledVersion)
                || !SEVERITIES.has(v.Severity) || (v.FixedVersion !== undefined && typeof v.FixedVersion !== 'string')) {
                fail('Malformed Trivy vulnerability record');
            }
            if (!BLOCKING.has(v.Severity)) continue;
            total++;
            const key = identity(image, v.VulnerabilityID, v.PkgName, v.InstalledVersion);
            const exception = approved.get(key);
            const finding = { image, id: v.VulnerabilityID, package: v.PkgName, installedVersion: v.InstalledVersion, severity: v.Severity, target: target.Target };
            if ((v.FixedVersion || '').trim() !== '') {
                blocking.push({ ...finding, why: 'fix available', fixedVersion: v.FixedVersion });
            } else if (!exception) {
                blocking.push({ ...finding, why: 'no reviewed exception' });
            } else {
                accepted.push({ ...finding, owner: exception.owner, expiresOn: exception.expiresOn, review: exception.review });
            }
        }
    }
    if (!osInventory) fail('Trivy report has no populated OS package inventory; scan with --list-all-pkgs');
    return { total, blocking, accepted };
}

export function evaluateSemgrep(report) {
    if (!object(report) || report.version !== '2.1.0') fail('Malformed Semgrep SARIF report');
    const runs = requireArray(report.runs, 'Semgrep runs');
    if (runs.length === 0) fail('Semgrep SARIF contains no completed scan');
    const blocking = [];
    let suppressed = 0;
    for (const run of runs) {
        if (!object(run) || !object(run.tool) || !object(run.tool.driver)
            || !nonempty(run.tool.driver.name) || !/semgrep/i.test(run.tool.driver.name)) fail('Unexpected SARIF scanner');
        if (run.invocations !== undefined) {
            for (const invocation of requireArray(run.invocations, 'Semgrep invocations')) {
                if (!object(invocation) || invocation.executionSuccessful === false) fail('Semgrep invocation failed');
                for (const notification of requireArray(invocation.toolExecutionNotifications ?? [], 'Semgrep execution notifications')) {
                    if (!object(notification) || notification.level === 'error') fail('Semgrep scanner error');
                }
            }
        }
        for (const finding of requireArray(run.results, 'Semgrep results')) {
            if (!object(finding) || !nonempty(finding.ruleId) || !Array.isArray(finding.locations) || finding.locations.length === 0) fail('Malformed Semgrep finding');
            const location = finding.locations[0]?.physicalLocation;
            if (!object(location) || !nonempty(location.artifactLocation?.uri) || !Number.isInteger(location.region?.startLine) || location.region.startLine < 1) fail('Malformed Semgrep finding location');
            const suppressions = finding.suppressions === undefined ? [] : requireArray(finding.suppressions, 'Semgrep suppressions');
            if (suppressions.some(s => !object(s) || !['inSource', 'external'].includes(s.kind)
                || (s.status !== undefined && !['accepted', 'underReview', 'rejected'].includes(s.status)))) fail('Malformed Semgrep suppression');
            // Only source suppressions accepted by the scanner are permitted. Never
            // treat a pending/rejected suppression or external dismissal as approval.
            if (suppressions.some(s => s.kind === 'inSource' && (s.status === undefined || s.status === 'accepted'))) {
                suppressed++;
            } else {
                blocking.push({ rule: finding.ruleId, path: location.artifactLocation.uri, line: location.region.startLine });
            }
        }
    }
    return { blocking, suppressed };
}

function readJson(path) {
    if (!nonempty(path)) fail('Missing report or exception policy path');
    return JSON.parse(readFileSync(path, 'utf8'));
}

function main(args) {
    try {
        const [kind, ...parts] = args;
        if (kind === 'semgrep' && parts.length === 1) {
            const result = evaluateSemgrep(readJson(parts[0]));
            for (const b of result.blocking) console.error('BLOCKING Semgrep: ' + JSON.stringify(b));
            console.log('Semgrep: ' + result.blocking.length + ' active finding(s), ' + result.suppressed + ' source suppression(s).');
            return result.blocking.length === 0 ? 0 : 1;
        }
        if (kind === 'trivy' && [4, 6].includes(parts.length)) {
            const [image, reportPath, policyPath, artifactName, id, architecture] = parts;
            const expectedImage = parts.length === 6 ? { id, architecture } : undefined;
            const result = evaluateTrivy(readJson(reportPath), readJson(policyPath), image, artifactName, Date.now(), expectedImage);
            for (const b of result.blocking) console.error('BLOCKING Trivy: ' + JSON.stringify(b));
            for (const a of result.accepted) console.log('TEMPORARY EXCEPTION: ' + JSON.stringify(a));
            console.log('Trivy ' + image + ': ' + result.total + ' HIGH/CRITICAL finding(s), ' + result.blocking.length + ' blocking, ' + result.accepted.length + ' temporarily excepted.');
            if (!result.blocking.length && result.accepted.length) console.log('PASS WITH REVIEWED EXCEPTIONS (not zero findings).');
            else if (!result.total) console.log('PASS: zero HIGH/CRITICAL findings in this report.');
            return result.blocking.length === 0 ? 0 : 1;
        }
        fail('Usage: security-gate.mjs semgrep report.sarif | trivy app|web|db report.json exceptions.json artifact-name [image-id architecture]');
    } catch (error) {
        console.error('Security gate failed (scanner report or policy could not be validated): ' + error.message);
        return 2;
    }
}
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) process.exitCode = main(process.argv.slice(2));
