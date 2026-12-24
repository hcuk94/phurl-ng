import test from 'node:test';
import assert from 'node:assert/strict';
import { candidateFindings } from '../scripts/candidate-report.mjs';

const tag = 'phurl-candidate-app:local';
const id = 'sha256:' + 'a'.repeat(64);
function report() {
  return {
    SchemaVersion: 2, ArtifactType: 'container_image', ArtifactName: tag,
    Metadata: { ImageID: id, ImageConfig: { architecture: 'arm64', os: 'linux' } },
    Results: [{ Class: 'os-pkgs', Packages: [{ Name: 'sample', Version: '1' }] }]
  };
}
test('valid empty vulnerability inventory is not conflated with empty scan', () => {
  assert.deepEqual(candidateFindings(report(), tag, id, 'arm64'),
    { image: tag, imageId: id, arch: 'arm64', high: 0, critical: 0, fixable: 0 });
});
test('reports finding counts including unfixed vulnerabilities', () => {
  const r = report();
  r.Results[0].Vulnerabilities = [
    { VulnerabilityID: 'CVE-fixture-1', PkgName: 'sample', InstalledVersion: '1', Severity: 'CRITICAL' },
    { VulnerabilityID: 'CVE-fixture-2', PkgName: 'sample', InstalledVersion: '1', Severity: 'HIGH', FixedVersion: '2' }
  ];
  assert.deepEqual(candidateFindings(r, tag, id, 'arm64'),
    { image: tag, imageId: id, arch: 'arm64', high: 1, critical: 1, fixable: 1 });
});
test('rejects wrong image, platform, missing identity or empty package inventory', () => {
  assert.throws(() => candidateFindings(report(), 'wrong', id, 'arm64'));
  assert.throws(() => candidateFindings(report(), tag, 'sha256:'+'b'.repeat(64), 'arm64'));
  assert.throws(() => candidateFindings(report(), tag, id, 'amd64'));
  assert.throws(() => candidateFindings({}, tag, id, 'arm64'));
  const r = report();
  r.Results[0].Packages = [];
  assert.throws(() => candidateFindings(r, tag, id, 'arm64'));
});
test('malformed vulnerability results fail instead of becoming clean', () => {
  const r = report();
  r.Results[0].Vulnerabilities = {};
  assert.throws(() => candidateFindings(r, tag, id, 'arm64'));
  r.Results[0].Vulnerabilities = [{ Severity: 'LOW' }];
  assert.throws(() => candidateFindings(r, tag, id, 'arm64'));
});
