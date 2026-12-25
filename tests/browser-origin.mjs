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

// Conventional literal resource references, including inactive branches.
// Real browser interception also covers dynamic expressions and CSS escapes.
// Ordinary user-selected navigation (e.g. a destination <a href>) is not an
// embedded resource and is deliberately not rejected.
export function auditResourceSource(source,file) {
  const urls=[];
  const extension=file.split('.').at(-1).toLowerCase();
  if(extension==='css' || extension==='php' || extension==='html'){
    for(const match of source.matchAll(/\burl\(\s*(['"]?)(.*?)\1\s*\)/gis))urls.push(match[2]);
    for(const match of source.matchAll(/@import\s+(['"])(.*?)\1/gis))urls.push(match[2]);
  }
  if(extension==='php' || extension==='html'){
    // Match resource tags but not anchor hrefs. Include PHP blocks so
    // attributes following a template expression can still be checked.
    for(const tag of source.matchAll(/<(?:script|link|img|iframe|frame|embed|object|audio|video|source|track|image|use|input)\b(?:<\?[\s\S]*?\?>|(?!<\?)[^>])*?>/gi)){
      for(const match of tag[0].matchAll(/\b(?:src|href|poster|data|srcset)\s*=\s*(["'])(.*?)\1/gis))urls.push(match[2]);
    }
    for(const match of source.matchAll(/<a\b[^>]*\bping\s*=\s*(["'])(.*?)\1/gi))urls.push(match[2]);
  }
  if(extension==='js' || extension==='php' || extension==='html'){
    for(const match of source.matchAll(/\b(?:fetch|importScripts|import|WebSocket|EventSource|Worker|SharedWorker)\s*\(\s*(["'])(.*?)\1/gis))urls.push(match[2]);
    for(const match of source.matchAll(/\.open\(\s*(["'])[^"'\r\n]*\1\s*,\s*(["'])(.*?)\2/gis))urls.push(match[3]);
    for(const match of source.matchAll(/\.(?:src|poster)\s*=\s*(["'])(.*?)\1/gis))urls.push(match[2]);
  }
  if(extension==='css' || extension==='js'){
    for(const match of source.matchAll(/sourceMappingURL\s*=\s*([^\s*]+)/g))urls.push(match[1]);
  }
  for(const url of urls){
    const value=url.trim();
    assert.ok(!/^(?:[a-z][a-z\d+.-]*:|\/\/)/i.test(value) || value.startsWith('data:'), 'External resource literal in '+file);
  }
}

// Audit all shipped application sources, not just the statistics template.
export function auditStaticResources(root) {
  // Verify representative failure cases and the explicit navigation exception
  // without ever requesting the synthetic external origin.
  assert.throws(()=>auditResourceSource('<script src="https://cdn.example.invalid/foo.js"></script>','fixture.php'),/External resource/);
  assert.throws(()=>auditResourceSource('body{background:url(//cdn.example.invalid/a.png)}','fixture.css'),/External resource/);
  assert.throws(()=>auditResourceSource('fetch("https://cdn.example.invalid/a.json")','fixture.js'),/External resource/);
  assert.doesNotThrow(()=>auditResourceSource('<a href="https://example.invalid/">Visit</a>','fixture.php'));
  function visit(directory,recurse) {
    for(const entry of readdirSync(directory,{withFileTypes:true})){
      const file=join(directory,entry.name);
      if(entry.isDirectory() && recurse)visit(file,true);
      if(entry.isFile() && /\.(?:php|html|css|js)$/i.test(file))auditResourceSource(readFileSync(file,'utf8'),file);
    }
  }
  visit(root,false);
  for(const dir of ['includes','admin','api','assets'])visit(join(root,dir),true);
}

export async function installOriginGuard(ws,call,origin) {
  const violations=new Set(), interceptedPaths=new Set(), errors=[];
  let manualRedirect=null;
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
      const {request,requestId,redirectResponse}=m.params;
      if(manualRedirect && request.url===manualRedirect.from && !redirectResponse){
        manualRedirect.requestId=requestId;
      }
      // CDP can announce the next redirect URL even for fetch's manual mode,
      // which returns an opaque redirect without following it. Ignore just
      // that exact virtual observation, not a Fetch.requestPaused event:
      // real outbound requests remain blocked and fail the test.
      if(manualRedirect && request.url===manualRedirect.to &&
        redirectResponse?.url===manualRedirect.from &&
        requestId===manualRedirect.requestId && !manualRedirect.seen){
        manualRedirect.seen=true;
      }else record('requested',request.url);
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
    async observeManualRedirect(evaluate,path,destination) {
      assert.equal(manualRedirect,null,'Only one expected manual redirect at a time');
      manualRedirect={from:new URL(path,origin).href,to:destination,requestId:null,seen:false};
      try {
        const type=await evaluate("fetch("+JSON.stringify(path)+",{redirect:'manual'}).then(r=>r.type)");
        assert.equal(type,'opaqueredirect','The browser does not follow the synthetic short link');
        return type;
      }finally{manualRedirect=null;}
    },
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
