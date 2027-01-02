import {createHash} from 'node:crypto';
import {readFileSync} from 'node:fs';
const assert=(ok,msg)=>{if(!ok)throw Error(msg);};
const valid=(s,re,max=180)=>typeof s==='string'&&s.length<=max&&re.test(s);
const name=/^[A-Za-z0-9_][A-Za-z0-9._+@~-]*$/,version=/^[0-9][A-Za-z0-9.:+~_-]*$/;
const sha1=/^[0-9a-f]{40}$/,sha256=/^[0-9a-f]{64}$/,sha512=/^[0-9a-f]{128}$/;
const hash=(algorithm,b)=>createHash(algorithm).update(b).digest('hex');
const gitHash=(kind,bytes)=>hash('sha1',Buffer.concat([Buffer.from(kind+' '+bytes.length+'\0'),bytes]));
const order=(a,b)=>Buffer.compare(Buffer.from(a),Buffer.from(b));
export const pinnedAlpineTrees=JSON.parse(readFileSync(new URL('./alpine-recipe-trees.json',import.meta.url),'utf8'));

// Git's directory identity authenticates every flat entry, including
// packaging scripts not mentioned in the APKBUILD checksum list.
export function recipeTreeHash(files){
  const entries=[...files].sort((a,b)=>order(a.name,b.name));
  return gitHash('tree',Buffer.concat(entries.map(f=>Buffer.concat([Buffer.from(f.mode+' '+f.name+'\0'),Buffer.from(f.gitBlob,'hex')]))));
}

export function verifyRecipeTreeEvidence(sources,evidence=pinnedAlpineTrees){
  const alpine=sources.filter(r=>r.family==='alpine');
  if(!alpine.length)return [];
  assert(evidence?.format===1&&Array.isArray(evidence.recipes)&&evidence.recipes.length>0&&evidence.recipes.length<=1000,'invalid Alpine tree evidence');
  const required=new Map(),variants=new Set();
  for(const r of evidence.recipes){
    assert(valid(r.name,name)&&valid(r.version,version)&&['main','community'].includes(r.repo)&&[r.commit,r.rootTree,r.repoTree,r.packageTree].every(s=>valid(s,sha1,40)),'invalid Alpine recipe identity');
    const key=r.name+'\t'+r.version,id=key+'\t'+r.commit;
    assert(!variants.has(id)&&Array.isArray(r.files)&&r.files.length>0&&r.files.length<=1000&&Array.isArray(r.distfiles)&&r.distfiles.length<=1000,'invalid or duplicate recipe variant');
    variants.add(id);
    const entries=new Set(),checksums=new Set();
    for(const f of r.files){
      assert(valid(f.name,name)&&!entries.has(f.name)&&['100644','100755','120000'].includes(f.mode)&&valid(f.gitBlob,sha1,40)&&valid(f.sha256,sha256,64)&&Number.isSafeInteger(f.size)&&f.size>=0&&f.size<=8*1024**2&&(f.sha512===null||valid(f.sha512,sha512,128)),'invalid tree entry');
      entries.add(f.name);if(f.sha512)checksums.add(f.name);
    }
    assert(entries.has('APKBUILD')&&recipeTreeHash(r.files)===r.packageTree,'incomplete or altered pinned recipe tree');
    const mapped=required.get(key)??new Map();
    for(const f of r.files){
      const path='recipe/'+r.commit+'/'+f.name;
      assert(!mapped.has(path),'duplicate recipe file');
      mapped.set(path,{size:f.size,sha256:f.sha256,sha512:f.sha512,url:'https://raw.githubusercontent.com/alpinelinux/aports/'+r.commit+'/'+r.repo+'/'+r.name+'/'+encodeURIComponent(f.name)});
    }
    for(const f of r.distfiles){
      assert(valid(f.name,name)&&valid(f.sha512,sha512,128)&&!entries.has(f.name)&&!checksums.has(f.name),'invalid or duplicate external source');
      checksums.add(f.name);
      const path='distfiles/'+f.name,value={sha512:f.sha512,url:'https://distfiles.alpinelinux.org/distfiles/v3.25/'+encodeURIComponent(f.name)};
      assert(!mapped.has(path)||mapped.get(path).sha512===f.sha512,'conflicting architecture source checksum');
      mapped.set(path,value);
    }
    required.set(key,mapped);
  }
  assert(required.size===alpine.length,'incomplete or extra Alpine source identities');
  for(const r of alpine){
    const expected=required.get(r.source+'\t'+r.version);
    assert(expected&&r.files.length===expected.size,'incomplete or extra Alpine source files');
    for(const f of r.files){
      const e=expected.get(f.path);
      assert(e&&f.url===e.url&&(f.size??null)===(e.size??null)&&(f.sha256??null)===(e.sha256??null)&&(f.sha512??null)===(e.sha512??null),'Alpine source file differs from authenticated tree evidence: '+r.source+'/'+f.path);
    }
  }
  return evidence.recipes;
}

// APKBUILD is data only: never source or execute it. These reviewed
// recipes use literal sha512sums blocks; reject other formats.
export function recipeChecksums(text){
  assert(typeof text==='string'&&text.length<=1024*1024,'invalid APKBUILD size');
  const declarations=[...text.matchAll(/^sha512sums[ \t]*=/gm)];
  const blocks=[...text.matchAll(/^sha512sums="([^"]*)"\s*$/gm)];
  assert(declarations.length===blocks.length&&blocks.length<=1,'unsupported APKBUILD checksum declaration');
  if(!blocks.length){
    assert(!/^\s*source[ \t]*\+?=/m.test(text),'source declaration without reviewed checksum block');
    return new Map();
  }
  const found=new Map();
  for(const line of blocks[0][1].trim().split('\n')){
    const parts=line.trim().split(/\s+/),[h,n]=parts;
    assert(parts.length===2&&valid(h,sha512,128)&&valid(n,name)&&!found.has(n),'invalid or duplicate APKBUILD checksum row');
    found.set(n,h);
  }
  return found;
}

export function verifyRecipeBlob(recipe,entry,bytes){
  assert(bytes.length===entry.size&&gitHash('blob',bytes)===entry.gitBlob&&hash('sha256',bytes)===entry.sha256&&(!entry.sha512||hash('sha512',bytes)===entry.sha512),'recipe blob mismatch');
  if(entry.name!=='APKBUILD')return;
  const found=recipeChecksums(bytes.toString('utf8'));
  const want=new Map([...recipe.files.filter(f=>f.sha512),...recipe.distfiles].map(f=>[f.name,f.sha512]));
  assert(found.size===want.size&&[...want].every(([n,h])=>found.get(n)===h),'APKBUILD checksums differ from complete retained source list');
}
