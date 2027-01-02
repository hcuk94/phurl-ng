import { createHash } from 'node:crypto';
import { lstat, readFile, writeFile } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const assert=(condition,message)=>{if(!condition)throw Error(message);};
const names=['source.txt','smoke.txt','runtime.txt','trivy-version.txt',...['app','web','db'].flatMap(k=>['image-id','packages.txt','trivy.json','sbom.cdx.json','findings.json'].map(x=>k+'.'+x))].sort();
const digest=b=>createHash('sha256').update(b).digest('hex');
function context(c){
  assert(c?.repository==='hcuk94/phurl-ng'&&/^[1-9][0-9]*$/.test(c.runId)&&/^[1-9][0-9]*$/.test(c.attempt)&&
    /^[a-f0-9]{40}$/.test(c.revision)&&['amd64','arm64'].includes(c.arch),'invalid exact qualification context');
  return {repository:c.repository,runId:c.runId,attempt:c.attempt,revision:c.revision,arch:c.arch};
}
export async function buildEvidenceStamp(root,c){
  const expected=context(c),files={};
  for(const name of names){
    const path=join(root,name),info=await lstat(path);
    assert(info.isFile()&&info.size>0&&info.size<=4*1024**2,'missing, unsafe or oversized evidence file');
    const data=await readFile(path);assert(data.length===info.size,'evidence file changed while reading');
    files[name]=digest(data);
  }
  const lines=(await readFile(join(root,'source.txt'),'utf8')).split('\n');
  assert(lines.filter(x=>x.startsWith('revision=')).length===1&&lines.includes('revision='+expected.revision)&&lines.filter(x=>x.startsWith('platform=')).length===1&&lines.includes('platform=linux/'+expected.arch),'evidence source/platform mismatch');
  return {schema:1,...expected,files};
}
export async function verifyEvidenceStamp(root,c){
  const info=await lstat(join(root,'qualification.json'));
  assert(info.isFile()&&info.size<=16384,'unsafe qualification stamp');
  const actual=JSON.parse(await readFile(join(root,'qualification.json'),'utf8'));
  const want=await buildEvidenceStamp(root,c);
  assert(actual.schema===want.schema&&Object.keys(actual).length===Object.keys(want).length,'invalid qualification record');
  for(const k of ['repository','runId','attempt','revision','arch'])assert(actual[k]===want[k],'qualification context mismatch: '+k);
  assert(Object.keys(actual.files||{}).length===names.length&&names.every(k=>actual.files[k]===want.files[k]),'qualification evidence hash mismatch');
  return want;
}

if(process.argv[1]&&pathToFileURL(process.argv[1]).href===import.meta.url){
  assert(process.env.GITHUB_ACTIONS==='true'&&process.env.RUNNER_TEMP,'GitHub Actions qualification only');
  const [,,mode,root,arch]=process.argv;
  assert(resolve(root).startsWith(resolve(process.env.RUNNER_TEMP)+'/'),'runner scratch required');
  const c={repository:process.env.GITHUB_REPOSITORY,runId:process.env.GITHUB_RUN_ID,attempt:process.env.GITHUB_RUN_ATTEMPT,revision:process.env.GITHUB_SHA,arch};
  if(mode==='record')await writeFile(join(root,'qualification.json'),JSON.stringify(await buildEvidenceStamp(root,c),null,2)+'\n',{flag:'wx',mode:0o444});
  else if(mode==='verify')await verifyEvidenceStamp(root,c);
  else throw Error('expected record or verify');
}
