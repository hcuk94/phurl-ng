// Verify an offline Docker archive without extracting or loading anything.
// Only the ordinary tar records produced by Docker save are supported.
import { createHash } from 'node:crypto';
import { createReadStream, readFileSync, statSync } from 'node:fs';
import { Readable, Writable } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { createGunzip } from 'node:zlib';
import { pathToFileURL } from 'node:url';

function ensure(condition, message) {
  if (!condition) throw new Error(message);
}

const blockSize = 512;
const maxMetadata = 1024 * 1024;
const maxEntries = 4096;
const maxArchiveBytes = 8 * 1024 ** 3;
const maxEndPadding = 1024 * 1024;
const sha256 = data => createHash('sha256').update(data).digest('hex');
const validHash = value => typeof value === 'string' && /^sha256:[a-f0-9]{64}$/.test(value);
const zero = buffer => buffer.every(byte => byte === 0);

export function gunzipStream(input) {
  const decoded = createGunzip();
  input.once('error', error => decoded.destroy(error));
  decoded.once('close', () => input.destroy());
  return input.pipe(decoded);
}

class Reader {
  constructor(stream) {
    this.iterator = stream[Symbol.asyncIterator]();
    this.buffer = Buffer.alloc(0);
    this.position = 0;
  }
  async some(limit) {
    while (this.position === this.buffer.length) {
      const next = await this.iterator.next();
      if (next.done) return Buffer.alloc(0);
      this.buffer = Buffer.from(next.value);
      this.position = 0;
    }
    const chunk = this.buffer.subarray(this.position, this.position + limit);
    this.position += chunk.length;
    return chunk;
  }
  async exact(size) {
    const parts = [];
    let left = size;
    while (left > 0) {
      const chunk = await this.some(left);
      ensure(chunk.length > 0, 'truncated tar member or header');
      parts.push(chunk);
      left -= chunk.length;
    }
    return Buffer.concat(parts, size);
  }
}

function field(buffer) {
  const end = buffer.indexOf(0);
  ensure(end < 0 || zero(buffer.subarray(end)), 'invalid tar field padding');
  const value = end < 0 ? buffer : buffer.subarray(0, end);
  ensure(value.every(byte => byte >= 32 && byte <= 126), 'non-ASCII tar field');
  return value.toString('ascii');
}

function octal(buffer) {
  ensure(buffer.every(byte => byte === 0 || byte === 32 || (byte >= 48 && byte <= 55)),
    'unsupported tar number');
  const pad = byte => byte === 0 || byte === 32;
  let start = 0, end = buffer.length;
  while (start < end && pad(buffer[start])) start++;
  while (end > start && pad(buffer[end - 1])) end--;
  const digits = buffer.subarray(start, end);
  ensure(digits.length > 0 && digits.every(byte => byte >= 48 && byte <= 55), 'invalid tar number');
  const number = Number.parseInt(digits.toString('ascii'), 8);
  ensure(Number.isSafeInteger(number), 'invalid tar size');
  return number;
}

function header(buffer) {
  let checksum = 0;
  for (let i = 0; i < blockSize; i++) checksum += i >= 148 && i < 156 ? 32 : buffer[i];
  ensure(checksum === octal(buffer.subarray(148, 156)), 'tar header checksum mismatch');
  const magic = buffer.subarray(257, 263).toString('ascii');
  ensure(magic === 'ustar\0' || magic === 'ustar ', 'unsupported tar format');
  const type = buffer[156];
  const regular = type === 0 || type === 48;
  ensure(regular || type === 53, 'unsupported tar entry type (no special entries)');
  const size = octal(buffer.subarray(124, 136));
  ensure(regular || size === 0, 'invalid tar directory size');
  // USTAR may use a prefix. GNU's same bytes hold different metadata.
  const prefix = magic === 'ustar\0' ? field(buffer.subarray(345, 500)) : '';
  let name = (prefix ? prefix + '/' : '') + field(buffer.subarray(0, 100));
  if (!regular && name.endsWith('/')) name = name.slice(0, -1);
  ensure(name.length > 0 && name.length <= 255 && /^[A-Za-z0-9._/-]+$/.test(name) &&
    name.split('/').every(part => part !== '' && part !== '.' && part !== '..'),
    'unsupported or unsafe tar member name');
  return { name, size, regular };
}

async function walkArchive(open, visit) {
  const stream = open();
  const reader = new Reader(stream);
  const members = new Map();
  let totalBytes = 0;
  try {
    for (;;) {
      const block = await reader.exact(blockSize);
      if (zero(block)) {
        ensure(zero(await reader.exact(blockSize)), 'incomplete tar end marker');
        let padding = 0;
        for (;;) {
          const chunk = await reader.some(64 * 1024);
          if (chunk.length === 0) break;
          ensure(zero(chunk), 'nonzero data after tar end marker');
          padding += chunk.length;
          ensure(padding <= maxEndPadding, 'excessive tar end padding');
        }
        ensure(padding % blockSize === 0, 'misaligned tar end padding');
        break;
      }
      const info = header(block);
      totalBytes += blockSize + Math.ceil(info.size / blockSize) * blockSize;
      ensure(totalBytes <= maxArchiveBytes, 'candidate archive exceeds size bound');
      ensure(members.size < maxEntries && !members.has(info.name), 'duplicate or excessive tar members');
      members.set(info.name, info);
      let remaining = info.size;
      const body = {
        async exact(n) {
          ensure(n >= 0 && n <= remaining, 'invalid tar member read');
          const bytes = await reader.exact(n);
          remaining -= n;
          return bytes;
        },
        async *chunks() {
          while (remaining > 0) {
            const bytes = await reader.some(Math.min(remaining, 64 * 1024));
            ensure(bytes.length > 0, 'truncated tar member body');
            remaining -= bytes.length;
            yield bytes;
          }
        },
      };
      await visit(info, body);
      // Unreferenced members are streamed past, not extracted or buffered.
      for await (const _ of body.chunks()) { /* discard */ }
      const padding = (blockSize - info.size % blockSize) % blockSize;
      ensure(zero(await reader.exact(padding)), 'nonzero tar member padding');
    }
  } finally {
    stream.destroy();
  }
  return members;
}

function parseManifest(manifest) {
  ensure(manifest?.format === 1 && manifest.kind === 'development-preview', 'invalid candidate manifest');
  const revision = manifest.source_revision;
  ensure(typeof revision === 'string' && /^[a-f0-9]{40}$/.test(revision), 'invalid source revision');
  ensure(['linux/amd64', 'linux/arm64'].includes(manifest.platform), 'unsupported platform');
  const arch = manifest.platform.slice(6);
  const version = manifest.version;
  ensure(typeof version === 'string' && version.length <= 70 &&
    /^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/.test(version), 'invalid version tag');
  const images = manifest.images;
  const kinds = images && typeof images === 'object' ? Object.keys(images).sort() : [];
  ensure(kinds.length === 3 && kinds.join(',') === 'app,db,web',
    'unsupported image set');
  const expected = new Map();
  const metadataNames = new Set(['manifest.json']);
  for (const [kind, image] of Object.entries(images)) {
    const tag = 'phurl-offline-' + kind + ':' + version + '-' + revision + '-' + arch;
    ensure(image?.tag === tag && validHash(image.image_id), 'invalid candidate tag or image ID');
    expected.set(tag, image.image_id);
    const hash = image.image_id.slice(7);
    metadataNames.add(hash + '.json');
    metadataNames.add('blobs/sha256/' + hash);
  }
  return { revision, arch, expected, metadataNames };
}

async function digestLayer(info, body, formats) {
  const leading = await body.exact(Math.min(info.size, 4));
  const hash = createHash('sha256');
  if (leading[0] === 0x1f && leading[1] === 0x8b) {
    formats.gzip++;
    try {
      const source = Readable.from((async function* () {
        yield leading;
        yield* body.chunks();
      })());
      let uncompressedBytes = 0;
      await pipeline(source, createGunzip(), new Writable({
        write(chunk, encoding, callback) {
          uncompressedBytes += chunk.length;
          if (uncompressedBytes > maxArchiveBytes) return callback(new Error('candidate layer exceeds size bound'));
          hash.update(chunk);
          callback();
        },
      }));
    } catch (error) {
      throw new Error('invalid gzip candidate layer', { cause: error });
    }
  } else {
    const zstd = leading.equals(Buffer.from([0x28, 0xb5, 0x2f, 0xfd]));
    const zstdSkip = leading.length === 4 && (leading[0] & 0xf0) === 0x50 &&
      leading.subarray(1).equals(Buffer.from([0x2a, 0x4d, 0x18]));
    ensure(!zstd && !zstdSkip, 'unsupported zstd candidate layer');
    formats.raw++;
    hash.update(leading);
    for await (const chunk of body.chunks()) hash.update(chunk);
  }
  return 'sha256:' + hash.digest('hex');
}

// The factory opens the same gzip archive each time. First pass validates
// names and reads bounded manifest/config metadata; second pass streams each
// distinct referenced layer in tar order, avoiding per-layer decompression.
export async function verify(open, manifest) {
  const { revision, arch, expected, metadataNames } = parseManifest(manifest);
  const payloads = new Map();
  const members = await walkArchive(open, async (info, body) => {
    if (!metadataNames.has(info.name)) return;
    ensure(info.regular && info.size > 0 && info.size <= maxMetadata, 'missing or oversized JSON archive member');
    payloads.set(info.name, await body.exact(info.size));
  });
  ensure(payloads.has('manifest.json'), 'missing Docker manifest');
  const entries = JSON.parse(payloads.get('manifest.json').toString('utf8'));
  ensure(Array.isArray(entries) && entries.length === 3, 'unexpected Docker manifest image set');
  const seen = new Set();
  const wantedLayers = new Map();
  for (const entry of entries) {
    const tags = entry?.RepoTags;
    ensure(Array.isArray(tags) && tags.length === 1 && expected.has(tags[0]) && !seen.has(tags[0]),
      'unexpected or duplicate Docker archive tag');
    const tag = tags[0];
    seen.add(tag);
    const imageHash = expected.get(tag).slice(7);
    const configName = entry.Config;
    ensure(configName === imageHash + '.json' || configName === 'blobs/sha256/' + imageHash,
      'unexpected image config path');
    const data = payloads.get(configName);
    ensure(data && sha256(data) === imageHash, 'config digest does not match tested image');
    const config = JSON.parse(data.toString('utf8'));
    ensure(config?.os === 'linux' && config.architecture === arch, 'image platform mismatch');
    ensure(config.config?.Labels?.['org.opencontainers.image.revision'] === revision, 'image source-revision label mismatch');
    const layers = entry.Layers;
    const diffIds = config.rootfs?.diff_ids;
    ensure(Array.isArray(layers) && Array.isArray(diffIds) && layers.length > 0 && layers.length === diffIds.length,
      'image layer count mismatch');
    for (const [i, layer] of layers.entries()) {
      ensure(typeof layer === 'string' && members.get(layer)?.regular && !metadataNames.has(layer),
        'missing or non-file layer');
      ensure(validHash(diffIds[i]), 'invalid layer diff ID');
      if (wantedLayers.has(layer)) ensure(wantedLayers.get(layer) === diffIds[i], 'shared layer has conflicting diff IDs');
      else wantedLayers.set(layer, diffIds[i]);
    }
  }
  ensure(seen.size === expected.size, 'missing candidate image');

  const formats = { raw: 0, gzip: 0 };
  const verifiedLayers = new Set();
  const secondMembers = await walkArchive(open, async (info, body) => {
    const previous = members.get(info.name);
    ensure(previous && previous.size === info.size && previous.regular === info.regular, 'archive member changed');
    if (payloads.has(info.name)) {
      ensure((await body.exact(info.size)).equals(payloads.get(info.name)), 'archive metadata changed');
    }
    if (wantedLayers.has(info.name)) {
      ensure(await digestLayer(info, body, formats) === wantedLayers.get(info.name),
        'layer bytes do not match config diff ID');
      verifiedLayers.add(info.name);
    }
  });
  ensure(secondMembers.size === members.size && verifiedLayers.size === wantedLayers.size, 'archive member missing on second pass');
  return formats;
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  if (process.argv.length !== 4) throw new Error('Usage: verify-candidate-archive.mjs ARCHIVE MANIFEST');
  ensure(statSync(process.argv[3]).size <= maxMetadata, 'oversized candidate manifest');
  const manifest = JSON.parse(readFileSync(process.argv[3], 'utf8'));
  const formats = await verify(() => gunzipStream(createReadStream(process.argv[2])), manifest);
  console.log('Verified exactly three versioned supported image tags, config identities and uncompressed layer digests.');
  console.log('Distinct verified layers: ' + formats.raw + ' raw, ' + formats.gzip + ' gzip.');
}
