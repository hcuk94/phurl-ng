import test from 'node:test';
import assert from 'node:assert/strict';
import { verifySourceInventory } from '../scripts/verify-source-inventory.mjs';
const revision = 'a'.repeat(40);
const evidence = ['amd64','arm64'].flatMap((arch,i)=>['app','web','db'].map((kind,j)=>{
 const dockerKind = {app:'fpm',web:'nginx',db:'db'}[kind],family=kind==='db'?'ubuntu':'alpine';
 const imageId='sha256:'+String(i*3+j+1).repeat(64),name=family==='ubuntu'?'libc6':'musl';
 const version=family==='ubuntu'?'2.39-0ubuntu1':'1.2.5-r0';
 const packageText=family==='ubuntu'?name+':'+arch+'\t'+version+'\n':name+'-'+version+'\n';
 const row={Name:name,Version:version,SrcName:family==='ubuntu'?'glibc':'musl',SrcVersion:version,Arch:family==='ubuntu'?arch:arch==='amd64'?'x86_64':'aarch64'};
 return {arch,kind,imageId,sourceText:'revision='+revision+'\nplatform=linux/'+arch+'\n',packageText,report:{
  SchemaVersion:2,ArtifactType:'container_image',ArtifactName:'phurl-experimental-'+dockerKind+':local',
  Metadata:{ImageID:imageId,ImageConfig:{os:'linux',architecture:arch,config:{Labels:{'org.opencontainers.image.revision':revision}}},OS:{Family:family}},
  Results:[{Class:'os-pkgs',Type:family,Packages:[row]}]
 }};
}));
const manifest=[{family:'alpine',source:'musl',version:'1.2.5-r0'},{family:'ubuntu',source:'glibc',version:'2.39-0ubuntu1'}];
test('six native image fixtures reconcile all installed rows',()=>{
 assert.deepEqual(verifySourceInventory(revision,evidence,manifest),{revision,binaryRows:6,sourceIdentities:2});
});
const cases=[
 ['missing architecture evidence',e=>e.pop(),null],
 ['duplicate image role/architecture',e=>e[5]=structuredClone(e[0]),null],
 ['wrong candidate revision',e=>e[0].sourceText=e[0].sourceText.replace(revision,'b'.repeat(40)),null],
 ['wrong scan image identity',e=>e[0].report.Metadata.ImageID='sha256:'+'f'.repeat(64),null],
 ['wrong image revision label',e=>e[0].report.Metadata.ImageConfig.config.Labels['org.opencontainers.image.revision']='b'.repeat(40),null],
 ['scanner omitted installed package',e=>e[0].report.Results.find(r=>r.Class==='os-pkgs').Packages.pop(),null],
 ['unmatched package version',e=>e[0].report.Results.find(r=>r.Class==='os-pkgs').Packages[0].Version='999.0-r0',null],
 ['incorrect architecture',e=>e[0].report.Results.find(r=>r.Class==='os-pkgs').Packages[0].Arch='aarch64',null],
 ['source omitted',null,m=>m.pop()],
 ['unneeded source',null,m=>m.push({family:'alpine',source:'unneeded',version:'1-r0'})],
 ['duplicate manifest identity',null,m=>m.push(m[0])],
 ['unsafe manifest path',null,m=>m[0].source='../escape'],
 ['malformed inventory',e=>e[2].packageText=e[2].packageText.replace('libc6:amd64','libc6:arm64'),null]
];
for(const [name,mutateE,mutateM] of cases){
 test(name,()=>{
  const e=structuredClone(evidence),m=structuredClone(manifest);
  mutateE?.(e);mutateM?.(m);
  assert.throws(()=>verifySourceInventory(revision,e,m));
 });
}
