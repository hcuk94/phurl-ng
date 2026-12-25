// Browser-side resources must stay on the application origin. Explicit
// navigation to a stored destination is tested with a manual redirect, never
// followed. This is a CI guard, not a production network proxy.
import assert from 'node:assert/strict';
import {readFileSync,readdirSync} from 'node:fs';
import {join} from 'node:path';

export function firstPartyURL(value, origin) {
  try {
    const url=new URL(value);
    if (url.protocol==='data:' || url.href==='about:blank') return true;
    return url.origin===origin && ['https:','http:','blob:'].includes(url.protocol);
  } catch { return false; }
}

// Check the original source for inactive CSS branches as well as resources
// actually requested by Chrome. The JS source-map comment can load a resource
// when a user opens developer tools. Do not reject ordinary external links.
export function auditStaticResources(root) {
  function visit(dir) {
    for (const entry of readdirSync(dir,{withFileTypes:true})) {
      const file=join(dir,entry.name);
      if (entry.isDirectory()) visit(file);
      if (!entry.isFile() || !/\.(?:css|js)$/i.test(file)) continue;
      const source=readFileSync(file,'utf8');
      const urls=[];
      if (file.endsWith('.css')) {
        // Matches conventional quoted/unquoted URL and string import forms;
        // real browser interception also covers dynamically constructed URLs.
        for (const match of source.matchAll(/\burl\(\s*(['"]?)(.*?)\1\s*\)/gis)) urls.push(match[2]);
        for (const match of source.matchAll(/@import\s+(['"])(.*?)\1/gis)) urls.push(match[2]);
      }
      for (const match of source.matchAll(/sourceMappingURL\s*=\s*([^\s*]+)/g)) urls.push(match[1]);
      for (const url of urls) {
        assert.ok(!/^(?:[a-z][a-z\d+.-]*:|\/\/)/i.test(url.trim()) || url.trim().startsWith('data:'), 'External resource in '+file);
      }
    }
  }
  visit(join(root,'includes','themes'));
  visit(join(root,'assets'));
}

export async function installOriginGuard(ws,call,origin) {
  const violations=new Set(), interceptedPaths=new Set(), errors=[];
  function record(source,url) {
    if (!firstPartyURL(url,origin)) {
      // The fixture uses synthetic data, but avoid recording path or query
      // values regardless. This still identifies the resource origin.
      let address;
      try { const parsed=new URL(url); address=parsed.origin==='null'?parsed.protocol:parsed.origin; }
      catch { address='invalid URL'; }
      violations.add(source+' '+address);
    }
  }
  // Exercise the exact policy locally (no requests to these URLs).
  assert.equal(firstPartyURL(origin+'/includes/themes/default/phurl.js',origin),true);
  assert.equal(firstPartyURL('data:image/png;base64,AA==',origin),true);
  assert.equal(firstPartyURL('https://cdn.example.invalid/font.woff2',origin),false);
  assert.equal(firstPartyURL('https://localhost:18444/map',origin),false);
  assert.equal(firstPartyURL('http://localhost:18443/script.js',origin),false);
  assert.equal(firstPartyURL('https://localhost.example.invalid:18443/',origin),false);

  ws.addEventListener('message',event=>{
    const m=JSON.parse(event.data);
    if(m.method==='Fetch.requestPaused'){
      const {requestId,request}=m.params;
      const allowed=firstPartyURL(request.url,origin);
      if(!allowed) record('intercepted',request.url);
      else if(new URL(request.url).origin===origin)interceptedPaths.add(new URL(request.url).pathname);
      void call(allowed?'Fetch.continueRequest':'Fetch.failRequest',allowed?{requestId}:{requestId,errorReason:'BlockedByClient'}).catch(error=>errors.push(error.message));
    } else if(m.method==='Network.requestWillBeSent'){
      record('requested',m.params.request.url);
    } else if(m.method==='Network.webSocketCreated'){
      record('websocket',m.params.url);
    } else if(m.method==='Runtime.bindingCalled' && m.params.name==='phurlFixturePolicyViolation'){
      // CSP may stop a resource before a Network event is emitted.
      if (/^(?:[a-z][a-z\d+.-]*:|\/\/)/i.test(m.params.payload)) record('CSP attempted',m.params.payload);
    }
  });
  await call('Network.enable');
  await call('Runtime.addBinding',{name:'phurlFixturePolicyViolation'});
  await call('Page.addScriptToEvaluateOnNewDocument',{source:`document.addEventListener('securitypolicyviolation', event=>{phurlFixturePolicyViolation(event.blockedURI);});`});
  // Pause every request at the request stage before it can go out. A fixture
  // deny-only proxy in browser.mjs independently prevents outbound traffic.
  await call('Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]});
  return {
    async checkPage(evaluate,label) {
      const urls=await evaluate(`(async()=>{
        await document.fonts.ready;
        const all=performance.getEntriesByType('resource').map(entry=>entry.name);
        const add=value=>{if(value)all.push(new URL(value,document.baseURI).href);};
        for (const element of document.querySelectorAll('[src],[poster],[srcset],object[data],link[href],svg image[href],svg use[href]')) {
          if(element.localName==='link'){
            // Includes connection hints, which do not appear in resource timings.
            if(element.rel.split(/\\s+/).some(rel=>['stylesheet','icon','preload','modulepreload','prefetch','preconnect','dns-prefetch','manifest','prerender','apple-touch-icon','mask-icon'].includes(rel.toLowerCase())))add(element.getAttribute('href'));
          } else if(element.localName==='object')add(element.getAttribute('data'));
          else {
            add(element.getAttribute('src')); add(element.getAttribute('poster'));
            add(element.currentSrc);
            if(element.namespaceURI==='http://www.w3.org/2000/svg') add(element.getAttribute('href'));
          }
        }
        return all;
      })()`);
      for(const url of urls)record(label,url);
      this.check();
    },
    checkCoverage(){
      this.check();
      const paths=[...interceptedPaths];
      assert.ok(paths.some(path=>path.endsWith('.css')),'Intercepted first-party stylesheet');
      assert.ok(paths.some(path=>path.endsWith('.js')),'Intercepted first-party script');
      assert.ok(paths.includes('/includes/dynstats.php'),'Intercepted first-party dynamic stats refresh');
    },
    check(){
      assert.deepEqual(errors,[],'CDP origin interceptor completed');
      assert.deepEqual([...violations],[],'No browser request to an external resource');
    }
  };
}
