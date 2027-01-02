import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp,writeFile,rm,readFile } from 'node:fs/promises';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { buildEvidenceStamp,verifyEvidenceStamp } from '../scripts/release-source-evidence.mjs';
const context={repository:'hcuk94/phurl-ng',runId:'12345',attempt:'1',revision:'b'.repeat(40)};
async function fixture(arch,fn){
 const root=await mkdtemp(join(tmpdir(),'source-evidence-'));
 try{
  const names=['smoke.txt','runtime.txt','trivy-version.txt',...['app','web','db'].flatMap(k=>['image-id','packages.txt','trivy.json','sbom.cdx.json','findings.json'].map(x=>k+'.'+x))];
  for(const name of names) await writeFile(join(root,name),'fixture '+name);
  await writeFile(join(root,'source.txt'),'revision='+context.revision+'\nplatform=linux/'+arch+'\n');
  const c={...context,arch},stamp=await buildEvidenceStamp(root,c);
  await writeFile(join(root,'qualification.json'),JSON.stringify(stamp));
  await fn(root,c);
 }finally{await rm(root,{recursive:true,force:true});}
}
for(const arch of ['amd64','arm64'])test('exact fixture '+arch+' candidate evidence',()=>fixture(arch,async(root,c)=>{const s=await verifyEvidenceStamp(root,c);assert.equal(s.arch,arch);}));
for(const [k,v] of [['runId','123'],['attempt','2'],['revision','a'.repeat(40)],['arch','arm64'],['repository','elsewhere/project']]){
 test('reject '+k+' mismatch',()=>fixture('amd64',async(root,c)=>assert.rejects(verifyEvidenceStamp(root,{...c,[k]:v}))));
}
test('reject altered evidence',()=>fixture('amd64',async(root,c)=>{await writeFile(join(root,'smoke.txt'),'changed');await assert.rejects(verifyEvidenceStamp(root,c));}));
test('reject missing record',()=>fixture('amd64',async(root,c)=>{await rm(join(root,'qualification.json'));await assert.rejects(verifyEvidenceStamp(root,c));}));
test('reject extra stamp hash',()=>fixture('amd64',async(root,c)=>{let p=join(root,'qualification.json'),s=JSON.parse(await readFile(p,'utf8'));s.files.extra='a'.repeat(64);await writeFile(p,JSON.stringify(s));await assert.rejects(verifyEvidenceStamp(root,c));}));
