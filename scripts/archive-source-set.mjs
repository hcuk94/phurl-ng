import { createHash } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { lstat, readFile, readdir, stat, writeFile } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { createGunzip } from 'node:zlib';
import { pathToFileURL } from 'node:url';
import { validateSourceSet } from './package-source-set.mjs';
import { pinnedAlpineTrees, verifyRecipeBlob } from './alpine-recipe-evidence.mjs';

const assert=(condition,message)=>{if(!condition)throw Error(message);};
const hash=x=>createHash('sha256').update(x).digest('hex');
const maxFile=512*1024**2,maxArchive=1600*1024**2;
const validPath=x=>typeof x==='string'&&x.length<=512&&x.split('/').every(c=>/^[A-Za-z0-9_][A-Za-z0-9._+@~%-]*$/.test(c)&&c!=='.'&&c!=='..');
async function walk(root,dir=''){
  const paths=[];
  for(const entry of await readdir(join(root,dir),{withFileTypes:true})){
    const p=dir?dir+'/'+entry.name:entry.name;
    assert(validPath(p),'invalid archive path');
    assert(!entry.isSymbolicLink(),'source tree contains a symbolic link');
    if(entry.isDirectory())paths.push(...await walk(root,p));
    else{assert(entry.isFile(),'source tree contains non-regular file');paths.push(p);}
  }
  return paths;
}
export async function archiveInventory(root,alpineEvidence=pinnedAlpineTrees){
  const manifestBytes=await readFile(join(root,'SOURCE-SET.json'));
  assert(manifestBytes.length<=1024*1024,'source manifest too large');
  const manifest=JSON.parse(manifestBytes);validateSourceSet(manifest,alpineEvidence);
  const family=manifest.sources[0].family;
  assert(manifest.sources.every(r=>r.family===family),'mixed source archive families');
  const required=new Map();
  for(const r of manifest.sources)for(const f of r.files){
    const path=[r.family,r.source,encodeURIComponent(r.version),f.path].join('/');
    assert(validPath(path)&&!required.has(path),'invalid or duplicate expected path');
    required.set(path,f);
  }
  if(family==='alpine'){
    const evidencePath=join(root,'ALPINE-TREES.json'),info=await lstat(evidencePath);
    assert(info.isFile()&&info.size>0&&info.size<=1024*1024,'unsafe tree evidence file');
    const actual=await readFile(evidencePath);
    const expected=Buffer.from(JSON.stringify(alpineEvidence,null,2)+'\n');
    assert(actual.equals(expected),'retained Alpine tree evidence differs from independently pinned record');
    required.set('ALPINE-TREES.json',{size:actual.length,sha256:hash(actual)});
    for(const recipe of alpineEvidence.recipes)for(const entry of recipe.files){
      const path=join(root,'alpine',recipe.name,encodeURIComponent(recipe.version),'recipe',recipe.commit,entry.name);
      const info=await lstat(path);
      assert(info.isFile()&&info.size===entry.size,'missing or unsafe retained recipe file');
      verifyRecipeBlob(recipe,entry,await readFile(path));
    }
  }
  required.set('SOURCE-SET.json',{size:manifestBytes.length,sha256:hash(manifestBytes)});
  const checksumBytes=await readFile(join(root,'SHA256SUMS'));
  assert(checksumBytes.length<=1024*1024,'checksum file too large');
  const found=new Map();
  for(const line of checksumBytes.toString('utf8').trimEnd().split('\n')){
    const match=line.match(/^([a-f0-9]{64})  (\S+)$/);
    assert(match&&required.has(match[2])&&!found.has(match[2]),'invalid or duplicate source checksum row');
    const f=required.get(match[2]);
    assert(!f.sha256||f.sha256===match[1],'manifest checksum mismatch');
    found.set(match[2],{sha256:match[1],sha512:f.sha512,size:f.size});
  }
  assert(found.size===required.size,'missing source checksum rows');
  found.set('SHA256SUMS',{sha256:hash(checksumBytes),size:checksumBytes.length});
  const paths=await walk(root);
  assert(paths.length===found.size&&paths.every(p=>found.has(p)),'extra or missing files in source tree');
  let total=0;
  for(const [p,f] of found){
    const st=await lstat(join(root,p));
    assert(st.isFile()&&st.size<=maxFile&&(f.size==null||st.size===f.size),'source file size mismatch');
    f.size=st.size;total+=st.size;
  }
  assert(total<=maxArchive,'source archive byte limit exceeded');
  return found;
}

function field(buf){
  const end=buf.indexOf(0),part=end<0?buf:buf.subarray(0,end);
  assert(end<0||buf.subarray(end).every(x=>x===0),'invalid tar field padding');
  assert(part.every(x=>x>=32&&x<=126),'invalid tar text');
  return part.toString('ascii');
}
function number(buf){
  const s=buf.toString('ascii').replace(/[\0 ]+$/,'').replace(/^ +/,'');
  assert(/^[0-7]+$/.test(s),'invalid tar number');
  const n=Number.parseInt(s,8);assert(Number.isSafeInteger(n),'tar number out of range');return n;
}
const zero=b=>b.every(x=>x===0);
export async function verifySourceArchive(path,expected){
  const st=await stat(path);assert(st.isFile()&&st.size>0&&st.size<=maxArchive,'invalid source archive size');
  const raw=createReadStream(path),decoded=raw.pipe(createGunzip());
  raw.once('error',e=>decoded.destroy(e));
  const it=decoded[Symbol.asyncIterator]();
  let buf=Buffer.alloc(0),pos=0,bytes=0;
  async function some(n){
    while(pos===buf.length){const x=await it.next();if(x.done)return Buffer.alloc(0);buf=Buffer.from(x.value);pos=0;}
    const b=buf.subarray(pos,pos+n);pos+=b.length;bytes+=b.length;
    assert(bytes<=maxArchive+4*1024**2,'expanded source archive too large');return b;
  }
  async function exact(n){let out=[],left=n;while(left){const b=await some(left);assert(b.length,'truncated source archive');out.push(b);left-=b.length;}return Buffer.concat(out,n);}
  const seen=new Set();
  try{
    while(true){
      const h=await exact(512);
      if(zero(h)){assert(zero(await exact(512)),'invalid tar terminator');break;}
      let sum=0;for(let i=0;i<512;i++)sum+=i>=148&&i<156?32:h[i];
      assert(number(h.subarray(148,156))===sum,'tar header checksum mismatch');
      assert(h.subarray(257,263).toString('ascii')==='ustar\0'&&h.subarray(263,265).toString('ascii')==='00','expected portable USTAR format');
      assert(h[156]===48||h[156]===0,'non-regular archive entry');
      assert(number(h.subarray(100,108))===0o444&&number(h.subarray(108,116))===0&&number(h.subarray(116,124))===0&&number(h.subarray(136,148))===0,'non-deterministic archive metadata');
      const suffix=field(h.subarray(0,100)),prefix=field(h.subarray(345,500)),p=prefix?prefix+'/'+suffix:suffix;
      assert(validPath(p)&&expected.has(p)&&!seen.has(p),'unexpected or duplicate archive entry');
      const f=expected.get(p),size=number(h.subarray(124,136));assert(size===f.size,'archive entry size mismatch');
      let left=size;const h256=createHash('sha256'),h512=createHash('sha512');
      while(left){const b=await some(Math.min(left,65536));assert(b.length,'truncated archive entry');left-=b.length;h256.update(b);h512.update(b);}
      assert(h256.digest('hex')===f.sha256&&(!f.sha512||h512.digest('hex')===f.sha512),'archive source hash mismatch');
      const padding=(512-size%512)%512;
      if(padding)assert(zero(await exact(padding)),'invalid archive padding');
      seen.add(p);
    }
    let tail=0;for(;;){const b=await some(65536);if(!b.length)break;tail+=b.length;assert(tail<=1024*1024&&zero(b),'unexpected data after tar terminator');}
    assert(seen.size===expected.size,'missing source files in archive');
  }finally{decoded.destroy();raw.destroy();}
  const compressed=createHash('sha256');for await(const b of createReadStream(path))compressed.update(b);
  return {files:seen.size,bytes:st.size,sha256:compressed.digest('hex')};
}

if(process.argv[1]&&pathToFileURL(process.argv[1]).href===import.meta.url){
  assert(process.env.GITHUB_ACTIONS==='true'&&process.env.RUNNER_TEMP,'GitHub Actions qualification only');
  const [,,mode,root,output]=process.argv;
  assert(['prepare','verify'].includes(mode),'expected prepare or verify');
  for(const p of [root,output])assert(resolve(p).startsWith(resolve(process.env.RUNNER_TEMP)+'/'),'runner scratch required');
  const expected=await archiveInventory(root);
  if(mode==='prepare'){
    await writeFile(output,[...expected.keys()].sort().join('\n')+'\n',{flag:'wx'});
    console.log(JSON.stringify({expectedFiles:expected.size}));
  }else{
    console.log(JSON.stringify(await verifySourceArchive(output,expected)));
  }
}
