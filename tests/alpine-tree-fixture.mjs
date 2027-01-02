import {createHash} from 'node:crypto';
import {recipeTreeHash} from '../scripts/alpine-recipe-evidence.mjs';
export const fixtureTree=(r,bytes='abc')=>{
 const f=r.files[0],commit=f.path.split('/')[1],b=Buffer.from(bytes);
 const e={name:'APKBUILD',mode:'100644',size:b.length,gitBlob:createHash('sha1').update('blob '+b.length+'\0').update(b).digest('hex'),sha256:f.sha256,sha512:null};
 return {format:1,recipes:[{name:r.source,repo:'main',version:r.version,commit,rootTree:'b'.repeat(40),repoTree:'c'.repeat(40),packageTree:recipeTreeHash([e]),files:[e],distfiles:[]}]};
};
