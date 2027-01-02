import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile,mkdtemp,readdir,rm } from 'node:fs/promises';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { createHash } from 'node:crypto';
import { validateSourceSet,fetchSourceFile,collectSourceSet,verifyDescriptor } from '../scripts/package-source-set.mjs';
import {fixtureTree} from './alpine-tree-fixture.mjs';
const m=JSON.parse(await readFile(new URL('../scripts/release-source-set.json',import.meta.url),'utf8'));
const hash=(s,algo='sha256')=>createHash(algo).update(s).digest('hex');
test('real manifest validates all 132 source identities and 653 files',()=>assert.deepEqual(validateSourceSet(m),{identities:132,files:653}));
for(const [label,mutate] of [
 ['duplicate identity',x=>x.sources.push(x.sources[0])],
 ['missing file',x=>x.sources[0].files=[]],
 ['invalid path',x=>x.sources[0].files[0].path='../foo'],
 ['invalid hash',x=>x.sources[0].files[0].sha256='123'],
 ['unapproved host',x=>x.sources[0].files[0].url='https://example.com/abc'],
 ['HTTP URL',x=>x.sources[0].files[0].url=x.sources[0].files[0].url.replace('https','http')],
 ['duplicate path',x=>x.sources[0].files.push(x.sources[0].files[0])],
 ['missing recipe',x=>x.sources[0].files=x.sources[0].files.filter(f=>!f.path.endsWith('APKBUILD'))],
 ['invalid size',x=>x.sources[0].files[0].size=2**31],
]){
 test(label,()=>{let x=structuredClone(m);mutate(x);assert.throws(()=>validateSourceSet(x));});
}
const rev='a'.repeat(40);
const f={path:'recipe/'+rev+'/APKBUILD',url:'https://raw.githubusercontent.com/alpinelinux/aports/'+rev+'/main/fixture/APKBUILD',size:3,sha256:hash('abc')};
const r={family:'alpine',source:'fixture',version:'1-r0',files:[f]};
const alpineEvidence=fixtureTree(r);
const mock=(value,status=200,headers={})=>async()=>new Response(value,{status,headers});
test('exact bytes retained, manifest and checksums generated',async()=>{
 const root=await mkdtemp(join(tmpdir(),'source-bundle-test-'));
 try{
  const out=join(root,'new');
  const result=await collectSourceSet({schema:1,sources:[r]},'alpine',out,{fetcher:mock('abc'),alpineEvidence});
  assert.deepEqual(result,{family:'alpine',files:1,bytes:3});
  const data=await readFile(join(out,'alpine','fixture','1-r0',f.path),'utf8');
  assert.equal(data,'abc');
  assert.match(await readFile(join(out,'SHA256SUMS'),'utf8'),new RegExp(hash('abc')));
  await assert.rejects(collectSourceSet({schema:1,sources:[r]},'alpine',out,{fetcher:mock('abc'),alpineEvidence}));
 }finally{await rm(root,{recursive:true,force:true});}
});
for(const [label,fetcher,match] of [
 ['bad contents',mock('abd'),/checksum/],
 ['truncated file',mock('ab'),/checksum/],
 ['excess bytes',mock('abcd'),/byte limit/],
 ['redirect to unrelated host',mock(null,302,{location:'https://example.com/abc'}),/unapproved/],
 ['redirect path changed',mock(null,302,{location:'https://raw.githubusercontent.com/other'}),/unapproved/],
 ['404 source',mock('not found',404),/failed/],
]){
 test(label,async()=>{
  const root=await mkdtemp(join(tmpdir(),'source-bundle-test-'));
  try{
   await assert.rejects(collectSourceSet({schema:1,sources:[r]},'alpine',join(root,'out'),{fetcher,alpineEvidence}),match);
   assert.deepEqual(await readdir(root),[]);
  }finally{await rm(root,{recursive:true,force:true});}
 });
}
const desc='Source: fixture\nVersion: 1.0\nChecksums-Sha256:\n '+hash('a')+' 1 a.tar.xz\n';
const ub={source:'fixture',version:'1.0',files:[{path:'fixture.dsc'},{path:'a.tar.xz',size:1,sha256:hash('a')}]};
test('exact dsc payload manifest',()=>verifyDescriptor(desc,ub));
for(const [label,bad] of [
 ['wrong descriptor version',desc.replace('1.0','2.0')],
 ['wrong payload hash',desc.replace(hash('a'),hash('b'))],
 ['extra payload',desc+' '+hash('b')+' 1 b.tar.xz\n'],
 ['missing payload',desc.replace(/Checksums-Sha256:[\s\S]+/, 'Files:\n')]
]){
 test(label,()=>assert.throws(()=>verifyDescriptor(bad,ub)));
}

test('actual acl source tarball cannot be omitted from pinned Alpine inventory',()=>{
 const x=structuredClone(m),r=x.sources.find(r=>r.family==='alpine'&&r.source==='acl');
 const file=r.files.find(f=>f.path==='distfiles/acl-2.3.2.tar.gz');
 assert(file);r.files=r.files.filter(f=>f!==file);
 assert.throws(()=>validateSourceSet(x),/incomplete or extra Alpine source files/);
});
test('actual BusyBox local patch cannot be omitted from pinned tree inventory',()=>{
 const x=structuredClone(m),r=x.sources.find(r=>r.family==='alpine'&&r.source==='busybox');
 const file=r.files.find(f=>f.path.startsWith('recipe/')&&f.path.endsWith('.patch'));
 assert(file);r.files=r.files.filter(f=>f!==file);
 assert.throws(()=>validateSourceSet(x),/incomplete or extra Alpine source files/);
});
test('actual architecture-specific brotli recipe variant cannot be omitted',()=>{
 const x=structuredClone(m),r=x.sources.find(r=>r.family==='alpine'&&r.source==='brotli');
 const variant=r.files.find(f=>f.path.startsWith('recipe/')&&f.path.endsWith('/APKBUILD')).path.split('/')[1];
 r.files=r.files.filter(f=>!f.path.startsWith('recipe/'+variant+'/'));
 assert.throws(()=>validateSourceSet(x),/incomplete or extra Alpine source files/);
});
test('actual acl source checksum cannot be changed',()=>{
 const x=structuredClone(m),r=x.sources.find(r=>r.family==='alpine'&&r.source==='acl');
 r.files.find(f=>f.path.startsWith('distfiles/')).sha512='b'.repeat(128);
 assert.throws(()=>validateSourceSet(x),/differs from authenticated tree evidence/);
});

import {pinnedAlpineTrees,recipeTreeHash,recipeChecksums,verifyRecipeBlob} from '../scripts/alpine-recipe-evidence.mjs';
test('every authenticated Alpine directory reconstructs its exact Git tree',()=>{
 assert.equal(pinnedAlpineTrees.recipes.length,33);
 assert.equal(pinnedAlpineTrees.recipes.reduce((n,r)=>n+r.files.length,0),266);
 for(const r of pinnedAlpineTrees.recipes)assert.equal(recipeTreeHash(r.files),r.packageTree);
});
test('deleting real BusyBox tree entry from both inventories still fails pinned tree identity',()=>{
 const proof=structuredClone(pinnedAlpineTrees),r=proof.recipes.find(t=>t.name==='busybox');
 const patch=r.files.find(f=>f.name.endsWith('.patch'));assert(patch);
 r.files=r.files.filter(f=>f!==patch);
 const x=structuredClone(m),s=x.sources.find(p=>p.source==='busybox');
 s.files=s.files.filter(f=>f.path!=='recipe/'+r.commit+'/'+patch.name);
 assert.throws(()=>validateSourceSet(x,proof),/incomplete or altered pinned recipe tree/);
});
test('literal checksum parser rejects unreviewed dynamic form',()=>{
 assert.throws(()=>recipeChecksums('sha512sums=$(compute)'));
 assert.throws(()=>recipeChecksums('source="test.tar.gz"'));
});
test('literal APKBUILD checksum manifest is reconciled with independently pinned records',()=>{
 const data=Buffer.from('sha512sums="'+('a'.repeat(128))+'  archive.tar.gz"\n');
 const e={name:'APKBUILD',mode:'100644',size:data.length,gitBlob:createHash('sha1').update('blob '+data.length+'\0').update(data).digest('hex'),sha256:hash(data),sha512:null};
 const recipe={files:[e],distfiles:[{name:'archive.tar.gz',sha512:'a'.repeat(128)}]};
 assert.doesNotThrow(()=>verifyRecipeBlob(recipe,e,data));
 assert.throws(()=>verifyRecipeBlob({...recipe,distfiles:[]},e,data),/APKBUILD checksums differ/);
 assert.throws(()=>verifyRecipeBlob({...recipe,distfiles:[{name:'archive.tar.gz',sha512:'b'.repeat(128)}]},e,data),/APKBUILD checksums differ/);
});
