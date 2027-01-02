import { createHash } from 'node:crypto';
import { createWriteStream } from 'node:fs';
import { lstat, mkdir, mkdtemp, readFile, rename, rm, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { Readable, Transform } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { pathToFileURL } from 'node:url';
import { verifySourceInventory } from './verify-source-inventory.mjs';
import { pinnedAlpineTrees, verifyRecipeTreeEvidence, verifyRecipeBlob } from './alpine-recipe-evidence.mjs';

const assert = (condition,message)=>{if(!condition)throw Error(message);};
const name=/^[A-Za-z0-9][A-Za-z0-9.+_-]*$/;
const version=/^[0-9][A-Za-z0-9.:+~_-]*$/;
const component=/^[A-Za-z0-9_][A-Za-z0-9._+@~-]*$/;
const sha256=/^[a-f0-9]{64}$/;
const sha512=/^[a-f0-9]{128}$/;
const maxFile=512*1024**2;
const maxFamily=1500*1024**2; // each source archive must stay within release asset limits
const digest=(bytes,algorithm='sha256')=>createHash(algorithm).update(bytes).digest('hex');
const good=(x,regex,max=180)=>typeof x==='string'&&x.length<=max&&regex.test(x);
const safePath=x=>typeof x==='string'&&x.length<=512&&x.split('/').every(p=>good(p,component)&&p!=='.'&&p!=='..');
const baseFor=(r)=>[r.family,r.source,encodeURIComponent(r.version)].join('/');

function sourceUrl(r,f){
  const u=new URL(f.url);
  assert(u.protocol==='https:'&&!u.username&&!u.password&&!u.port&&!u.search&&!u.hash,'invalid source URL');
  const enc=x=>encodeURIComponent(x);
  const filename=f.path.split('/').at(-1);
  if(r.family==='alpine'){
    const parts=f.path.split('/');
    if(parts.length===3&&parts[0]==='recipe'&&/^[a-f0-9]{40}$/.test(parts[1])){
      assert(u.hostname==='raw.githubusercontent.com'&&['main','community'].some(repo=>
        u.pathname==='/alpinelinux/aports/'+parts[1]+'/'+repo+'/'+r.source+'/'+enc(filename)),'unrecognised pinned recipe URL');
      assert(Number.isSafeInteger(f.size)&&good(f.sha256,sha256,64),'missing pinned recipe size or SHA256');
    }else{
      assert(parts.length===2&&parts[0]==='distfiles'&&u.hostname==='distfiles.alpinelinux.org'&&u.pathname==='/distfiles/v3.25/'+enc(filename)&&good(f.sha512,sha512,128),'unrecognised Alpine distfile URL');
    }
  }else if(r.source==='galera-4'){
    assert(r.version==='26.4.29-ubu2404'&&f.path==='galera-26.4.29.tar.gz'&&u.hostname==='archive.mariadb.org'&&u.pathname==='/mariadb-11.4.14/galera-26.4.29/src/'+enc(filename),'unrecognised Galera source URL');
  }else if(r.source==='mariadb'){
    assert(!f.path.includes('/')&&u.hostname==='archive.mariadb.org'&&u.pathname==='/mariadb-11.4.14/repo/ubuntu/pool/main/m/mariadb/'+enc(filename),'unrecognised MariaDB source URL');
  }else{
    assert(!f.path.includes('/')&&u.hostname==='archive.ubuntu.com'&&/^\/ubuntu\/pool\/(main|universe)\/[A-Za-z0-9+.-]+\/[A-Za-z0-9+.-]+\//.test(u.pathname)&&u.pathname.endsWith('/'+enc(filename)),'unrecognised Ubuntu source URL');
    assert(u.pathname.split('/').at(-2)===r.source,'source directory mismatch');
  }
  return u;
}

export function validateSourceSet(manifest,alpineEvidence=pinnedAlpineTrees){
  assert(manifest?.schema===1&&Array.isArray(manifest.sources)&&manifest.sources.length>0&&manifest.sources.length<=2000,'invalid source set');
  const keys=new Set(),paths=new Set();let count=0;
  for(const r of manifest.sources){
    assert(['alpine','ubuntu'].includes(r.family)&&good(r.source,name)&&good(r.version,version),'invalid source identity');
    const base=baseFor(r);assert(!keys.has(base),'duplicate source identity');keys.add(base);
    assert(Array.isArray(r.files)&&r.files.length>0&&r.files.length<=1000,'empty or excessive source inventory');
    for(const f of r.files){
      assert(safePath(f.path),'invalid source file path');
      const path=base+'/'+f.path;assert(!paths.has(path),'duplicate source file destination');paths.add(path);
      assert((good(f.sha256,sha256,64)||good(f.sha512,sha512,128))&&
        (f.sha256==null||good(f.sha256,sha256,64))&&(f.sha512==null||good(f.sha512,sha512,128)),'missing or invalid source hash');
      assert(f.size==null||(Number.isSafeInteger(f.size)&&f.size>=0&&f.size<=maxFile),'invalid source size');
      if(r.family==='ubuntu')assert(Number.isSafeInteger(f.size)&&good(f.sha256,sha256,64),'missing signed Ubuntu-family size/hash');
      sourceUrl(r,f);count++;
    }
    if(r.family==='ubuntu'&&r.source!=='galera-4')assert(r.files.filter(f=>f.path.endsWith('.dsc')).length===1,'missing or ambiguous source descriptor');
    if(r.family==='alpine'){
      const recipes=r.files.filter(f=>/^recipe\/[a-f0-9]{40}\/APKBUILD$/.test(f.path)).map(f=>f.path.split('/')[1]);
      assert(recipes.length>0&&r.files.filter(f=>f.path.startsWith('recipe/')).every(f=>recipes.includes(f.path.split('/')[1])),'missing complete pinned recipe');
    }
  }
  assert(count<=4000,'source file count exceeds limit');
  verifyRecipeTreeEvidence(manifest.sources,alpineEvidence);
  return {identities:keys.size,files:count};
}
async function request(url,fetcher,signal){
  let current=url;
  for(let i=0;i<4;i++){
    const response=await fetcher(current,{redirect:'manual',signal,headers:{'accept':'application/octet-stream'}});
    if([301,302,303,307,308].includes(response.status)){
      const location=response.headers.get('location');
      assert(location,'missing redirect destination');
      const next=new URL(location,current);
      // The public MariaDB archive uses its own hasky mirror. No arbitrary
      // host, URL credentials, query, unexpected path or HTTP downgrade.
      assert(next.protocol==='https:'&&!next.username&&!next.password&&!next.port&&!next.search&&!next.hash&&
        next.pathname===current.pathname&&
        (next.hostname===current.hostname||(current.hostname==='archive.mariadb.org'&&next.hostname==='hasky.mariadb.org')),
        'unapproved source redirect');
      await response.body?.cancel();
      current=next;continue;
    }
    if([408,429,500,502,503,504].includes(response.status)){
      await response.body?.cancel();
      const error=Error('temporary source server response '+response.status);error.retryable=true;throw error;
    }
    assert(response.ok&&response.body,'source download failed '+response.status);
    return response;
  }
  throw Error('too many redirects');
}

export async function fetchSourceFile(r,f,destination,{fetcher=fetch,budget={bytes:0},limit=maxFamily}={}){
  const url=sourceUrl(r,f);
  let response;
  for(let attempt=0;attempt<2;attempt++){
    try {response=await request(url,fetcher,AbortSignal.timeout(180000));break;}
    catch(error){if(!error.retryable||attempt===1)throw error;await new Promise(r=>setTimeout(r,1000));}
  }
  const h256=createHash('sha256'),h512=createHash('sha512');let size=0;
  const max=f.size??maxFile;
  const check=new Transform({transform(chunk,_,callback){
    size+=chunk.length;
    if(size>max||budget.bytes+size>limit){callback(Error('source byte limit exceeded'));return;}
    h256.update(chunk);h512.update(chunk);callback(null,chunk);
  }});
  await mkdir(dirname(destination),{recursive:true});
  await pipeline(Readable.fromWeb(response.body),check,createWriteStream(destination,{flags:'wx',mode:0o444}));
  const d256=h256.digest('hex'),d512=h512.digest('hex');
  assert((f.size==null||size===f.size)&&(!f.sha256||f.sha256===d256)&&(!f.sha512||f.sha512===d512),'source checksum or byte length mismatch');
  budget.bytes+=size;
  return {size,sha256:d256};
}

export function verifyDescriptor(text,r){
  assert(typeof text==='string'&&text.length<=1024*1024,'invalid .dsc size');
  const source=text.match(/^Source:\s*(\S+)\s*$/m)?.[1];
  const version=text.match(/^Version:\s*(\S+)\s*$/m)?.[1];
  assert(source===r.source&&version===r.version,'descriptor source/version mismatch');
  const block=text.match(/^Checksums-Sha256:\s*\n((?: [^\n]+\n)+)/m)?.[1];
  assert(block,'descriptor SHA256 list missing');
  const expected=new Map(r.files.filter(f=>!f.path.endsWith('.dsc')).map(f=>[f.path,f]));
  const seen=new Set();
  for(const line of block.trim().split('\n')){
    const parts=line.trim().split(/\s+/),[hash,s,name]=parts;
    const match=expected.get(name);
    assert(parts.length===3&&match&&!seen.has(name)&&hash===match.sha256&&/^\d+$/.test(s)&&Number(s)===match.size,'descriptor payload mismatch');
    seen.add(name);
  }
  assert(seen.size===expected.size,'descriptor omitted payload');
}

export async function collectSourceSet(manifest,family,destination,{fetcher=fetch,alpineEvidence=pinnedAlpineTrees}={}){
  validateSourceSet(manifest,alpineEvidence);
  assert(['alpine','ubuntu'].includes(family),'invalid source family');
  const subset=manifest.sources.filter(r=>r.family===family);
  assert(subset.length,'no sources for selected family');
  destination=resolve(destination);
  try{await lstat(destination);throw Error('refusing existing source output');}catch(error){if(error.code!=='ENOENT')throw error;}
  const stage=await mkdtemp(join(dirname(destination),'.source-stage-'));
  const budget={bytes:0},checksums=[];
  try{
    for(const r of subset){
      const base=baseFor(r);
      // Validate the signed source descriptor against the pinned source file
      // list before downloading its potentially large payloads.
      const files=[...r.files].sort((a,b)=>Number(b.path.endsWith('.dsc'))-Number(a.path.endsWith('.dsc'))||a.path.localeCompare(b.path,'en'));
      for(const f of files){
        const relative=base+'/'+f.path, target=join(stage,relative);
        const result=await fetchSourceFile(r,f,target,{fetcher,budget});
        checksums.push([relative,result.sha256]);
        if(f.path.endsWith('.dsc'))verifyDescriptor(await readFile(target,'utf8'),r);
        if(r.family==='alpine'&&f.path.startsWith('recipe/')){
          const [,commit,name]=f.path.split('/');
          const recipe=alpineEvidence.recipes.find(t=>t.name===r.source&&t.version===r.version&&t.commit===commit);
          verifyRecipeBlob(recipe,recipe.files.find(x=>x.name===name),await readFile(target));
        }
      }
    }
    if(family==='alpine'){
      const retained=JSON.stringify(alpineEvidence,null,2)+'\n';
      await writeFile(join(stage,'ALPINE-TREES.json'),retained,{flag:'wx',mode:0o444});
      checksums.push(['ALPINE-TREES.json',digest(retained)]);
    }
    const manifestBytes=JSON.stringify({schema:1,sources:subset},null,2)+'\n';
    await writeFile(join(stage,'SOURCE-SET.json'),manifestBytes,{flag:'wx',mode:0o444});
    checksums.push(['SOURCE-SET.json',digest(manifestBytes)]);
    await writeFile(join(stage,'SHA256SUMS'),checksums.sort((a,b)=>a[0].localeCompare(b[0],'en')).map(([p,h])=>h+'  '+p+'\n').join(''),{flag:'wx',mode:0o444});
    await rename(stage,destination);
    return {family,files:subset.reduce((n,r)=>n+r.files.length,0),bytes:budget.bytes};
  }catch(e){await rm(stage,{recursive:true,force:true});throw e;}
}

if(process.argv[1]&&pathToFileURL(process.argv[1]).href===import.meta.url){
  assert(process.env.GITHUB_ACTIONS==='true'&&process.env.RUNNER_TEMP&&process.env.GITHUB_SHA,'GitHub Actions qualification only');
  const [,,manifestPath,amd64,arm64,family,destination]=process.argv;
  const manifest=JSON.parse(await readFile(manifestPath,'utf8'));
  const evidence=[];
  for(const [arch,dir] of [['amd64',amd64],['arm64',arm64]]){
    for(const kind of ['app','web','db']){
      const get=name=>readFile(join(dir,name),'utf8');
      evidence.push({arch,kind,imageId:(await get(kind+'.image-id')).trim(),sourceText:await get('source.txt'),packageText:await get(kind+'.packages.txt'),report:JSON.parse(await get(kind+'.trivy.json'))});
    }
  }
  validateSourceSet(manifest);
  verifySourceInventory(process.env.GITHUB_SHA,evidence,manifest.sources);
  assert(resolve(destination).startsWith(resolve(process.env.RUNNER_TEMP)+'/'),'output must be runner scratch');
  console.log(JSON.stringify(await collectSourceSet(manifest,family,destination)));
}
