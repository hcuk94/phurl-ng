import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const images = Object.freeze({
  app: { family: 'alpine', tag: 'phurl-experimental-fpm:local' },
  web: { family: 'alpine', tag: 'phurl-experimental-nginx:local' },
  db: { family: 'ubuntu', tag: 'phurl-experimental-db:local' },
});
const arches = ['amd64', 'arm64'];
const fail = msg => { throw new Error(msg); };
const assert = (condition, msg) => { if (!condition) fail(msg); };
const namePattern = /^[a-zA-Z0-9][a-zA-Z0-9.+_-]*$/;
const versionPattern = /^[0-9][a-zA-Z0-9.:+~_-]*$/;
const validName = x => typeof x === 'string' && x.length <= 160 && namePattern.test(x);
const validVersion = x => typeof x === 'string' && x.length <= 160 && versionPattern.test(x);
const validRevision = x => typeof x === 'string' && /^[a-f0-9]{40}$/.test(x);
const validId = x => typeof x === 'string' && /^sha256:[a-f0-9]{64}$/.test(x);

function version(p, source = false) {
  const prefix = source ? 'Src' : '';
  const base = p[prefix + 'Version'], release = p[prefix + 'Release'], epoch = p[prefix + 'Epoch'];
  assert(validVersion(base), 'invalid or missing package version');
  assert(release == null || (typeof release === 'string' && /^[a-zA-Z0-9.+~_-]+$/.test(release)), 'invalid package release');
  assert(epoch == null || (Number.isSafeInteger(epoch) && epoch >= 0), 'invalid package epoch');
  // A binary epoch need not be the source epoch. Use the scanner's source
  // metadata separately, and later require the exact signed source record.
  return (epoch ? epoch + ':' : '') + base + (release ? '-' + release : '');
}
function uniqueLines(text) {
  assert(typeof text === 'string' && text.length <= 500000, 'invalid inventory text');
  const lines = text.trimEnd().split('\n');
  assert(lines.length && lines.every(x => x && !x.includes('\r')) && new Set(lines).size === lines.length, 'missing or duplicate inventory rows');
  return lines;
}
const sourceKey = (family, source, ver) => [family, source, ver].join('\t');

export function verifySourceInventory(revision, evidence, manifest) {
  assert(validRevision(revision), 'invalid candidate revision');
  assert(Array.isArray(manifest) && manifest.length > 0 && manifest.length <= 2000, 'invalid source manifest');
  const expected = new Set();
  for (const r of manifest) {
    assert(r && ['alpine', 'ubuntu'].includes(r.family) && validName(r.source) && validVersion(r.version), 'invalid source identity');
    const k = sourceKey(r.family, r.source, r.version);
    assert(!expected.has(k), 'duplicate source identity');
    expected.add(k);
  }
  assert(Array.isArray(evidence) && evidence.length === 6, 'expected six supported image reports');
  const seen = new Set(), ids = new Set(), found = new Set();
  let total = 0;
  for (const e of evidence) {
    const { arch, kind, report, imageId, sourceText, packageText } = e;
    assert(arches.includes(arch) && Object.hasOwn(images, kind), 'unexpected image or platform');
    const k = arch + '/' + kind;
    assert(!seen.has(k), 'duplicate image/platform');
    seen.add(k);
    const {family, tag} = images[kind];
    const headers = uniqueLines(sourceText).filter(x=>x.startsWith('revision=') || x.startsWith('platform='));
    assert(headers.length === 2 && headers.includes('revision=' + revision) && headers.includes('platform=linux/' + arch), 'wrong candidate evidence revision or platform');
    assert(validId(imageId) && !ids.has(imageId), 'invalid or reused image identity');
    ids.add(imageId);
    assert(report?.SchemaVersion === 2 && report.ArtifactType === 'container_image' && report.ArtifactName === tag &&
      report.Metadata?.ImageID === imageId && report.Metadata?.ImageConfig?.os === 'linux' &&
      report.Metadata?.ImageConfig?.architecture === arch &&
      report.Metadata?.ImageConfig?.config?.Labels?.['org.opencontainers.image.revision'] === revision &&
      report.Metadata?.OS?.Family === family && Array.isArray(report.Results), 'report does not match exact supported image');
    const os = report.Results.filter(x=>x.Class === 'os-pkgs');
    assert(os.length === 1 && os[0].Type === family && Array.isArray(os[0].Packages) && os[0].Packages.length > 0, 'missing or ambiguous OS inventory');
    const actual = uniqueLines(packageText).map(line => {
      if (family !== 'ubuntu') return line;
      const fields = line.split('\t');
      assert(fields.length === 2,'malformed dpkg inventory');
      const [pkg, v] = fields;
      const parts = pkg.split(':');
      assert(parts.length <= 2 && validName(parts[0]) && (parts.length === 1 || parts[1] === arch) && validVersion(v), 'malformed dpkg package/architecture');
      return parts[0] + '\t' + v;
    });
    const actualSet = new Set(actual);
    assert(actualSet.size === actual.length, 'duplicate normalised package row');
    const scanned = new Set();
    for (const p of os[0].Packages) {
      assert(validName(p.Name) && validName(p.SrcName), 'missing package or source identity');
      const allowedArch = family === 'ubuntu' ? [arch, 'all'] : [arch === 'amd64' ? 'x86_64' : 'aarch64', 'noarch'];
      assert(allowedArch.includes(p.Arch), 'package architecture mismatch');
      const row = p.Name + (family === 'ubuntu' ? '\t' : '-') + version(p);
      assert(!scanned.has(row) && actualSet.has(row), 'duplicate or unmatched scanned package');
      scanned.add(row);
      const sk = sourceKey(family,p.SrcName,version(p,true));
      assert(expected.has(sk), 'source manifest does not cover installed package: ' + sk);
      found.add(sk);
      total++;
    }
    assert(scanned.size === actualSet.size, 'scanner omitted installed packages');
  }
  assert(found.size === expected.size, 'source manifest contains unused identities');
  return { revision, binaryRows: total, sourceIdentities: found.size };
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  const [, , revision, manifestPath, amd64, arm64] = process.argv;
  assert(amd64 && arm64 && manifestPath, 'usage: verify-source-inventory REV MANIFEST AMD64-EVIDENCE ARM64-EVIDENCE');
  const evidence = [amd64,arm64].flatMap((dir,i)=>Object.keys(images).map(kind=>{
    const read = name => readFileSync(join(dir,name),'utf8');
    return {arch: arches[i],kind,sourceText:read('source.txt'),packageText:read(kind + '.packages.txt'),imageId:read(kind + '.image-id').trim(),report:JSON.parse(read(kind + '.trivy.json'))};
  }));
  console.log(JSON.stringify(verifySourceInventory(revision,evidence,JSON.parse(readFileSync(manifestPath,'utf8'))), null, 2));
}
