// Non-publishing OCI identity validation. Inputs are exact OCI JSON bytes
// and previously independently qualified native image configuration digests.
// This does not verify signatures, download content, or run images.
import { createHash } from 'node:crypto';

const OCI_INDEX = 'application/vnd.oci.image.index.v1+json';
const OCI_MANIFEST = 'application/vnd.oci.image.manifest.v1+json';
const OCI_CONFIG = 'application/vnd.oci.image.config.v1+json';
const LAYER_TYPES = new Set([
  'application/vnd.oci.image.layer.v1.tar',
  'application/vnd.oci.image.layer.v1.tar+gzip',
  'application/vnd.oci.image.layer.v1.tar+zstd',
]);
const ARCH = ['amd64', 'arm64'];
const hash = data => 'sha256:' + createHash('sha256').update(data).digest('hex');
const goodDigest = value => typeof value === 'string' && /^sha256:[a-f0-9]{64}$/.test(value);
function requireThat(condition, message) {
  if (!condition) throw new Error(message);
}
function decode(bytes, expectedDigest, expectedSize) {
  requireThat(Buffer.isBuffer(bytes) && bytes.length > 0 && bytes.length <= 1024 * 1024, 'invalid metadata bytes');
  requireThat(goodDigest(expectedDigest) && hash(bytes) === expectedDigest, 'digest mismatch');
  if (expectedSize !== undefined) requireThat(bytes.length === expectedSize, 'descriptor size mismatch');
  return JSON.parse(bytes.toString('utf8'));
}
function runnable(o, media) {
  return o?.schemaVersion === 2 && o.mediaType === media && !Object.hasOwn(o, 'artifactType') && !Object.hasOwn(o, 'subject');
}
function supportedVariant(arch, variant) {
  return variant === undefined || (arch === 'arm64' && variant === 'v8');
}
function descriptor(d, media) {
  requireThat(d && goodDigest(d.digest) && Number.isSafeInteger(d.size) && d.size > 0 && d.mediaType === media, 'invalid descriptor');
  requireThat(!Object.hasOwn(d, 'urls') && !Object.hasOwn(d, 'data'), 'external or embedded descriptor not supported');
}
// The caller must independently verify provenance and consume exact trusted native evidence.
export function verifyIndex({ indexBytes, indexDigest, blobs, qualified, revision }) {
  requireThat(typeof revision === 'string' && /^[a-f0-9]{40}$/.test(revision), 'invalid revision');
  requireThat(qualified && Object.keys(qualified).sort().join(',') === 'amd64,arm64', 'exact native evidence required');
  requireThat(ARCH.every(arch => goodDigest(qualified[arch])), 'invalid qualified config digest');
  const index = decode(indexBytes, indexDigest);
  requireThat(runnable(index, OCI_INDEX), 'invalid OCI index');
  requireThat(Array.isArray(index.manifests) && index.manifests.length === 2, 'exactly two native platforms required');
  const seen = new Set();
  const result = {};
  for (const entry of index.manifests) {
    descriptor(entry, OCI_MANIFEST);
    const platform = entry.platform;
    requireThat(platform?.os === 'linux' && ARCH.includes(platform.architecture), 'unsupported platform');
    const arch = platform.architecture;
    requireThat(!seen.has(arch), 'duplicate platform');
    requireThat(supportedVariant(arch, platform.variant), 'unexpected architecture variant');
    seen.add(arch);
    const manifest = decode(blobs.get(entry.digest), entry.digest, entry.size);
    requireThat(runnable(manifest, OCI_MANIFEST), 'invalid runnable manifest');
    descriptor(manifest.config, OCI_CONFIG);
    requireThat(manifest.config.digest === qualified[arch], 'not the qualified native image');
    const config = decode(blobs.get(manifest.config.digest), manifest.config.digest, manifest.config.size);
    requireThat(config.os === 'linux' && config.architecture === arch, 'configuration platform mismatch');
    requireThat(supportedVariant(arch, config.variant), 'unexpected configuration architecture variant');
    requireThat(platform.variant === undefined || config.variant === undefined || platform.variant === config.variant, 'configuration variant mismatch');
    requireThat(config.config?.Labels?.['org.opencontainers.image.revision'] === revision, 'configuration revision mismatch');
    requireThat(config.rootfs?.type === 'layers' && Array.isArray(config.rootfs.diff_ids) && config.rootfs.diff_ids.every(goodDigest), 'invalid rootfs');
    requireThat(Array.isArray(manifest.layers) && manifest.layers.length > 0 && manifest.layers.length === config.rootfs.diff_ids.length, 'layer count mismatch');
    for (const layer of manifest.layers) {
      requireThat(LAYER_TYPES.has(layer?.mediaType), 'unsupported layer type');
      descriptor(layer, layer.mediaType);
    }
    result[arch] = { manifestDigest: entry.digest, configDigest: manifest.config.digest };
  }
  requireThat(seen.size === ARCH.length, 'missing native platform');
  return result;
}


