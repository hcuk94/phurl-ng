// Validate scan evidence rather than treating an empty or wrong-image report as clean.
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

export function candidateFindings(report, tag, imageId, arch) {
  if (!/^sha256:[a-f0-9]{64}$/.test(imageId) || !['amd64', 'arm64'].includes(arch)) {
    throw new Error('Invalid expected image identity');
  }
  if (report?.SchemaVersion !== 2 || report.ArtifactType !== 'container_image' ||
      report.ArtifactName !== tag || report.Metadata?.ImageID !== imageId ||
      report.Metadata?.ImageConfig?.architecture !== arch || report.Metadata?.ImageConfig?.os !== 'linux' ||
      !Array.isArray(report.Results) ||
      !report.Results.some(result => result.Class === 'os-pkgs' && Array.isArray(result.Packages) && result.Packages.length > 0)) {
    throw new Error('Missing inventory or report identity does not match the exact candidate');
  }
  let high = 0, critical = 0, fixable = 0;
  for (const result of report.Results) {
    if (result.Vulnerabilities == null) continue;
    if (!Array.isArray(result.Vulnerabilities)) throw new Error('Malformed vulnerabilities');
    for (const vulnerability of result.Vulnerabilities) {
      if (!vulnerability.VulnerabilityID || !vulnerability.PkgName || !vulnerability.InstalledVersion ||
          !['HIGH', 'CRITICAL'].includes(vulnerability.Severity)) {
        throw new Error('Malformed or unexpected severity in vulnerability report');
      }
      if (vulnerability.Severity === 'HIGH') high++;
      else critical++;
      if (vulnerability.FixedVersion) fixable++;
    }
  }
  return { image: tag, imageId, arch, high, critical, fixable };
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  const [, , file, tag, imageId, arch] = process.argv;
  const result = candidateFindings(JSON.parse(readFileSync(file, 'utf8')), tag, imageId, arch);
  console.log(JSON.stringify(result, null, 2));
}
