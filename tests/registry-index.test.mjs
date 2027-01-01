import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { verifyIndex } from '../scripts/verify-registry-index.mjs';

const H = bytes => 'sha256:' + createHash('sha256').update(bytes).digest('hex');
const rev = 'a'.repeat(40);
const types = { index: 'application/vnd.oci.image.index.v1+json', manifest: 'application/vnd.oci.image.manifest.v1+json', config: 'application/vnd.oci.image.config.v1+json', layer: 'application/vnd.oci.image.layer.v1.tar+gzip' };
function fixture(change = {}) {
  const blobs = new Map(), qualified = {}, manifests = [];
  function blob(o, mediaType) {
    const bytes = Buffer.from(JSON.stringify(o));
    const digest = H(bytes);
    blobs.set(digest, bytes);
    return { mediaType, digest, size: bytes.length };
  }
  for (const arch of ['amd64','arm64']) {
    let conf = {os:'linux',architecture:arch,config:{Labels:{'org.opencontainers.image.revision':rev}},rootfs:{type:'layers',diff_ids:['sha256:'+'1'.repeat(64)]}};
    if (change.config) change.config(conf, arch);
    const config = blob(conf,types.config);
    qualified[arch] = config.digest;
    if (change.qualified) change.qualified(qualified, arch);
    const m = {schemaVersion:2,mediaType:types.manifest,config,layers:[{mediaType:types.layer,digest:'sha256:'+'2'.repeat(64),size:123}]};
    if (change.manifest) change.manifest(m,arch);
    manifests.push({...blob(m,types.manifest),platform:{os:'linux',architecture:arch}});
  }
  if (change.index) change.index(manifests);
  const root = {schemaVersion:2,mediaType:types.index,manifests};
  if (change.root) change.root(root);
  const bytes=Buffer.from(JSON.stringify(root));
  return {indexBytes:bytes,indexDigest:H(bytes),blobs,qualified,revision:rev};
}
test('exactly two independently qualified native configurations bind to index',()=>{
  const result=verifyIndex(fixture()); assert.deepEqual(Object.keys(result).sort(),['amd64','arm64']);
});
test('index digest mismatch',()=>{let f=fixture();f.indexDigest='sha256:'+'0'.repeat(64);assert.throws(()=>verifyIndex(f),/digest mismatch/);});
test('missing architecture',()=>assert.throws(()=>verifyIndex(fixture({index:m=>m.pop()})),/exactly two/));
test('duplicate architecture',()=>assert.throws(()=>verifyIndex(fixture({index:m=>m[1].platform.architecture='amd64'})),/duplicate platform/));
test('unexpected architecture',()=>assert.throws(()=>verifyIndex(fixture({index:m=>m[1].platform.architecture='riscv64'})),/unsupported platform/));
test('unexpected variant',()=>assert.throws(()=>verifyIndex(fixture({index:m=>m[0].platform.variant='v7'})),/unexpected architecture/));
test('incorrect native evidence digest',()=>assert.throws(()=>verifyIndex(fixture({qualified:(q,a)=>{if(a==='arm64')q[a]='sha256:'+'0'.repeat(64);}})),/not the qualified/));
test('wrong revision label',()=>assert.throws(()=>verifyIndex(fixture({config:(c,a)=>{if(a==='amd64')c.config.Labels['org.opencontainers.image.revision']='b'.repeat(40);}})),/revision mismatch/));
test('mislabelled native config',()=>assert.throws(()=>verifyIndex(fixture({config:(c,a)=>{if(a==='arm64')c.architecture='amd64';}})),/platform mismatch/));
test('mismatched manifest descriptor size',()=>assert.throws(()=>verifyIndex(fixture({index:m=>m[0].size++})),/size mismatch/));
test('layer count mismatch',()=>assert.throws(()=>verifyIndex(fixture({manifest:m=>m.layers=[]})),/layer count mismatch/));
test('disallow external descriptor link',()=>assert.throws(()=>verifyIndex(fixture({manifest:m=>m.layers[0].urls=['https://example.invalid/blob']})),/external or embedded/));
test('modified native manifest bytes',()=>{let f=fixture();const d=JSON.parse(f.indexBytes).manifests[0].digest;f.blobs.set(d,Buffer.from('{}'));assert.throws(()=>verifyIndex(f),/digest mismatch/);});
test('missing qualified evidence',()=>{let f=fixture();delete f.qualified.arm64;assert.throws(()=>verifyIndex(f),/exact native evidence required/);});
test('unexpected signature artifact in runnable index',()=>assert.throws(()=>verifyIndex(fixture({manifest:m=>m.artifactType='application/vnd.example.signature'})),/invalid runnable manifest/));


test('runnable index excludes artifact metadata',()=>assert.throws(()=>verifyIndex(fixture({root:r=>r.artifactType='application/vnd.example.metadata'})),/invalid OCI index/));
test('runnable index excludes subject metadata',()=>assert.throws(()=>verifyIndex(fixture({root:r=>r.subject=null})),/invalid OCI index/));
test('runnable manifest excludes empty artifact metadata',()=>assert.throws(()=>verifyIndex(fixture({manifest:m=>m.artifactType=''})),/invalid runnable manifest/));
test('runnable manifest excludes absent-equivalent subject metadata',()=>assert.throws(()=>verifyIndex(fixture({manifest:m=>m.subject=null})),/invalid runnable manifest/));
test('native config variant must be supported',()=>assert.throws(()=>verifyIndex(fixture({config:(c,a)=>{if(a==='arm64')c.variant='v9';}})),/unexpected configuration architecture variant/));
test('amd64 config does not accept arm variants',()=>assert.throws(()=>verifyIndex(fixture({config:(c,a)=>{if(a==='amd64')c.variant='v8';}})),/unexpected configuration architecture variant/));
test('default arm64 config accepts explicit descriptor variant v8',()=>assert.ok(verifyIndex(fixture({index:m=>m[1].platform.variant='v8'})).arm64));
test('explicit arm64 v8 config accepts omitted descriptor variant',()=>assert.ok(verifyIndex(fixture({config:(c,a)=>{if(a==='arm64')c.variant='v8';}})).arm64));
test('explicit supported arm64 variants agree',()=>assert.ok(verifyIndex(fixture({config:(c,a)=>{if(a==='arm64')c.variant='v8';},index:m=>m[1].platform.variant='v8'})).arm64));

