import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { Readable } from 'node:stream';
import { test } from 'node:test';
import { gzipSync } from 'node:zlib';
import { gunzipStream, verify } from '../scripts/verify-candidate-archive.mjs';

const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const block = 512;

function tarHeader(name, size, type = '0') {
  const h = Buffer.alloc(block);
  h.write(name, 0, 100, 'ascii');
  h.write('0000644\0', 100, 'ascii');
  h.write('0000000\0', 108, 'ascii');
  h.write('0000000\0', 116, 'ascii');
  h.write(size.toString(8).padStart(11, '0') + '\0', 124, 'ascii');
  h.write('00000000000\0', 136, 'ascii');
  h.fill(32, 148, 156);
  h[156] = type.charCodeAt(0);
  h.write('ustar\0', 257, 'ascii');
  h.write('00', 263, 'ascii');
  h.write(h.reduce((sum, value) => sum + value, 0).toString(8).padStart(6, '0') + '\0 ', 148, 'ascii');
  return h;
}

function tar(entries) {
  return Buffer.concat([
    ...entries.flatMap(([name, bytes, type = '0']) => [
      tarHeader(name, bytes.length, type), bytes, Buffer.alloc((block - bytes.length % block) % block),
    ]),
    Buffer.alloc(2 * block),
  ]);
}

function layer(payload) {
  return tar([['fixture.txt', Buffer.from(payload)]]);
}

function fixture(kind = 'valid') {
  const revision = 'a'.repeat(40);
  const version = '0.1.0-dev.10';
  const arch = 'amd64';
  const manifest = { format: 1, kind: 'development-preview', source_revision: revision,
    platform: 'linux/' + arch, version, images: {} };
  const raw = layer('synthetic raw layer');
  const uncompressedGzip = layer('synthetic gzip layer');
  const paths = ['shared/raw.tar', 'shared/gzip.blob'];
  const diffIds = [raw, uncompressedGzip].map(bytes => 'sha256:' + digest(bytes));
  const files = new Map([
    [paths[0], raw],
    [paths[1], gzipSync(uncompressedGzip)],
  ]);
  if (kind === 'corrupt_raw') files.set(paths[0], layer('different raw layer'));
  if (kind === 'corrupt_gzip') files.set(paths[1], gzipSync(layer('different gzip layer')));
  if (kind === 'invalid_gzip') files.set(paths[1], Buffer.from([0x1f, 0x8b, 0, 1]));
  if (kind === 'unsupported_zstd') files.set(paths[1], Buffer.from([0x28, 0xb5, 0x2f, 0xfd, 0]));
  if (kind === 'missing_layer') files.delete(paths[0]);
  const entries = [];
  for (const component of ['app', 'web', 'db']) {
    const config = Buffer.from(JSON.stringify({
      architecture: kind === 'wrong_arch' && component === 'app' ? 'arm64' : arch,
      os: 'linux', config: { Labels: { 'org.opencontainers.image.revision':
        kind === 'wrong_revision' && component === 'app' ? 'b'.repeat(40) : revision } },
      rootfs: { diff_ids: kind === 'conflicting_shared_id' && component === 'app' ?
        ['sha256:' + 'b'.repeat(64), diffIds[1]] : diffIds },
      fixture: component,
    }));
    const hash = digest(config);
    const tag = 'phurl-offline-' + component + ':' + version + '-' + revision + '-' + arch;
    const configName = component === 'db' ? hash + '.json' : 'blobs/sha256/' + hash;
    manifest.images[component] = { tag, image_id: 'sha256:' + hash };
    files.set(configName, kind === 'tampered' && component === 'app' ?
      Buffer.concat([config, Buffer.from(' ')]) : config);
    entries.push({ Config: configName, RepoTags: [tag], Layers: paths });
  }
  if (kind === 'duplicate_tag') entries[1].RepoTags = entries[0].RepoTags;
  if (kind === 'extra_tag') entries[0].RepoTags.push('phurl-experimental-baseline:local');
  if (kind === 'wrong_config_path') entries[0].Config = '../etc/config.json';
  if (kind === 'extra_image') entries.push(entries[0]);
  if (kind === 'unsupported_component') manifest.images.baseline = manifest.images.app;
  files.set('manifest.json', kind === 'oversize_metadata' ?
    Buffer.alloc(1024 * 1024 + 1) : Buffer.from(JSON.stringify(entries)));
  const members = [['shared/', Buffer.alloc(0), '5'], ...files];
  if (kind === 'duplicate_member') members.push(['manifest.json', files.get('manifest.json')]);
  if (kind === 'unsafe_path') members.push(['../escape', Buffer.from('no')]);
  if (kind === 'unsupported_type') members.push(['symlink', Buffer.alloc(0), '2']);
  let archive = tar(members);
  if (kind === 'bad_header_checksum') archive[0] ^= 1;
  if (kind === 'truncated_archive') archive = archive.subarray(0, archive.length - 500);
  if (kind === 'truncated_body') archive = archive.subarray(0, block * 2 + 11);
  if (kind === 'trailing_data') archive = Buffer.concat([archive, Buffer.alloc(block, 1)]);
  const compressed = gzipSync(archive);
  const open = () => gunzipStream(Readable.from((function* () {
    // Deliberately split outer compressed bytes across ordinary stream chunks.
    for (let i = 0; i < compressed.length; i += 31) yield compressed.subarray(i, i + 31);
  })()));
  return { open, manifest };
}

test('raw and gzip shared layers are hashed exactly once', async () => {
  const { open, manifest } = fixture();
  assert.deepEqual(await verify(open, manifest), { raw: 1, gzip: 1 });
});

const cases = {
  wrong_arch: /platform mismatch/,
  wrong_revision: /source-revision label mismatch/,
  tampered: /config digest/,
  missing_layer: /missing or non-file layer/,
  duplicate_tag: /duplicate Docker archive tag/,
  extra_tag: /Docker archive tag/,
  wrong_config_path: /config path/,
  extra_image: /image set/,
  unsupported_component: /unsupported image set/,
  duplicate_member: /duplicate or excessive tar members/,
  corrupt_raw: /layer bytes do not match/,
  corrupt_gzip: /layer bytes do not match/,
  invalid_gzip: /invalid gzip/,
  unsupported_zstd: /unsupported zstd/,
  conflicting_shared_id: /conflicting diff IDs/,
  unsafe_path: /unsafe tar member name/,
  unsupported_type: /unsupported tar entry type/,
  bad_header_checksum: /checksum mismatch/,
  truncated_archive: /truncated tar/,
  truncated_body: /truncated tar/,
  trailing_data: /nonzero data after tar end/,
  oversize_metadata: /oversized JSON/,
};
for (const [kind, message] of Object.entries(cases)) {
  test('refuses ' + kind, async () => {
    const { open, manifest } = fixture(kind);
    await assert.rejects(verify(open, manifest), message);
  });
}

test('refuses a layer changed between the metadata and hashing passes', async () => {
  const first = fixture();
  const changed = fixture('corrupt_raw');
  let calls = 0;
  await assert.rejects(verify(() => (++calls === 1 ? first.open() : changed.open()), first.manifest),
    /member changed|layer bytes do not match/);
});
