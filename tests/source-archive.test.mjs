import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile,mkdtemp,rm,writeFile,symlink } from 'node:fs/promises';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { gzipSync,gunzipSync } from 'node:zlib';
import { collectSourceSet } from '../scripts/package-source-set.mjs';
import { archiveInventory,verifySourceArchive } from '../scripts/archive-source-set.mjs';
import {fixtureTree} from './alpine-tree-fixture.mjs';
const rev='a'.repeat(40),sha256=createHash('sha256').update('abc').digest('hex');
const r={family:'alpine',source:'fixture',version:'1-r0',files:[{path:'recipe/'+rev+'/APKBUILD',url:'https://raw.githubusercontent.com/alpinelinux/aports/'+rev+'/main/fixture/APKBUILD',size:3,sha256}]};
const alpineEvidence=fixtureTree(r);
async function setup(fn){
 const tmp=await mkdtemp(join(tmpdir(),'source-archive-'));
 try{
  const tree=join(tmp,'tree');
  await collectSourceSet({schema:1,sources:[r]},'alpine',tree,{fetcher:async()=>new Response('abc'),alpineEvidence});
  const expected=await archiveInventory(tree,alpineEvidence);
  const list=join(tmp,'paths');
  await writeFile(list,[...expected.keys()].sort().join('\n')+'\n');
  const make=path=>{
   const proc=spawnSync('tar',['--format=ustar','--mtime=@0','--owner=0','--group=0','--numeric-owner','--mode=0444','--no-recursion','--verbatim-files-from','-C',tree,'-cf','-','-T',list],{maxBuffer:1024**2});
   assert.equal(proc.status,0,proc.stderr.toString());
   return writeFile(path,gzipSync(proc.stdout,{mtime:0}));
  };
  const path=join(tmp,'archive.tar.gz');await make(path);
  return await fn({tmp,tree,expected,path,make});
 }finally{await rm(tmp,{recursive:true,force:true});}
}
test('exact source archive; deterministic output on second build',()=>setup(async ({tmp,expected,path,make})=>{
 const result=await verifySourceArchive(path,expected);assert.equal(result.files,4);
 const second=join(tmp,'again.tar.gz');await make(second);
 assert.deepEqual(await readFile(path),await readFile(second));
 assert.deepEqual(await verifySourceArchive(second,expected),result);
}));
test('archive contents corrupted',()=>setup(async({path,expected})=>{
 const buf=gunzipSync(await readFile(path)),i=buf.indexOf(Buffer.from('abc'));
 assert(i>=0);buf[i]=120;await writeFile(path,gzipSync(buf));await assert.rejects(verifySourceArchive(path,expected));
}));
test('truncated archive',()=>setup(async({path,expected})=>{
 const buf=await readFile(path);await writeFile(path,buf.subarray(0,buf.length-10));await assert.rejects(verifySourceArchive(path,expected));
}));
test('unlisted file rejected',()=>setup(async({tree})=>{
 await writeFile(join(tree,'unexpected'),'not covered');await assert.rejects(archiveInventory(tree,alpineEvidence),/extra or missing/);
}));
test('symbolic link rejected',()=>setup(async({tree})=>{
 await symlink('SOURCE-SET.json',join(tree,'unexpected'));await assert.rejects(archiveInventory(tree,alpineEvidence),/symbolic link/);
}));
test('missing expected file rejected',()=>setup(async({tree})=>{
 await rm(join(tree,'alpine','fixture','1-r0',r.files[0].path));await assert.rejects(archiveInventory(tree,alpineEvidence),/extra or missing|ENOENT|missing or unsafe/);
}));
test('appended content rejected',()=>setup(async({path,expected})=>{
 let data=gunzipSync(await readFile(path));data=Buffer.concat([data,Buffer.from('x')]);await writeFile(path,gzipSync(data));await assert.rejects(verifySourceArchive(path,expected));
}));
test('retained authenticated tree record is required in the archive',()=>setup(async({tree})=>{
 await rm(join(tree,'ALPINE-TREES.json'));
 await assert.rejects(archiveInventory(tree,alpineEvidence));
}));
test('altered retained tree record is rejected independently',()=>setup(async({tree})=>{
 const f=join(tree,'ALPINE-TREES.json');await rm(f);await writeFile(f,'{}');
 await assert.rejects(archiveInventory(tree,alpineEvidence),/differs from independently pinned record/);
}));
