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

// Scan resource tags once, never backtrack through PHP-template blocks.
// Each branch advances the cursor or terminates. The same cursor handles
// attributes, including quoted values with embedded PHP and literal unquoted
// values; a malformed tag cannot force repeated scans of the preceding text.
function* markupResourceValues(source) {
  const resourceTags=new Set(['script','link','img','iframe','frame','embed','object','audio','video','source','track','image','use','input']);
  const resourceAttrs=new Set(['src','href','xlink:href','poster','data','srcset']);
  const nameChar=ch=>ch!==undefined && /[a-z0-9_:-]/i.test(ch);
  const whitespace=ch=>ch===' ' || ch==='\t' || ch==='\r' || ch==='\n' || ch==='\f';
  let cursor=0;
  const skipPHP=()=>{
    const end=source.indexOf('?>',cursor+2);
    cursor=end===-1?source.length:end+2;
  };
  const skipSpace=()=>{while(whitespace(source[cursor]))cursor++;};
  while(cursor<source.length) {
    const open=source.indexOf('<',cursor);
    if(open===-1)return;
    cursor=open+1;
    const start=cursor;
    while(nameChar(source[cursor]))cursor++;
    const name=source.slice(start,cursor).toLowerCase();
    if(name!=='a' && !resourceTags.has(name))continue;
    while(cursor<source.length) {
      skipSpace();
      const ch=source[cursor];
      if(ch==='>'){cursor++;break;}
      if(source.startsWith('<?',cursor)){skipPHP();continue;}
      if(ch==='<')break;
      if(ch==='/'){cursor++;continue;}
      if(!nameChar(ch)){cursor++;continue;}
      const attrStart=cursor;
      while(nameChar(source[cursor]))cursor++;
      const attr=source.slice(attrStart,cursor).toLowerCase();
      skipSpace();
      if(source[cursor]!=='=')continue;
      cursor++;
      skipSpace();
      const quote=source[cursor]==='"' || source[cursor]==="'"?source[cursor++]:null;
      const valueStart=cursor;
      while(cursor<source.length) {
        if(source.startsWith('<?',cursor)){skipPHP();continue;}
        const valueChar=source[cursor];
        if(quote ? valueChar===quote : whitespace(valueChar) || valueChar==='>' || valueChar==='<')break;
        cursor++;
      }
      const value=source.slice(valueStart,cursor);
      if(quote && source[cursor]===quote)cursor++;
      if(name==='a' ? attr==='ping' : resourceAttrs.has(attr))yield value;
    }
  }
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
    for(const value of markupResourceValues(source))urls.push(value);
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
  assert.throws(()=>auditResourceSource('<img alt="<?= h("label") ?>" src="//cdn.example.invalid/a.png">','fixture.php'),/External resource/);
  assert.throws(()=>auditResourceSource('<LINK <?php echo "rel=stylesheet"; ?> href=https://cdn.example.invalid/style.css>','fixture.php'),/External resource/);
  assert.throws(()=>auditResourceSource('<a <?php echo "title=link"; ?> ping="https://cdn.example.invalid/ping" href="/local">Visit</a>','fixture.php'),/External resource/);
  assert.doesNotThrow(()=>auditResourceSource('<img src="<?php echo h($local); ?>" alt="a > b">','fixture.php'));
  // The formerly ambiguous sequence has a single forward scan even in a
  // malformed tag. It must not obscure a later literal resource.
  const repeated='?><?'.repeat(20000);
  assert.doesNotThrow(()=>auditResourceSource('<img alt="'+repeated,'fixture.php'));
  assert.throws(()=>auditResourceSource('<img alt="<?'+repeated+'?>" src="//cdn.example.invalid/a.png">','fixture.php'),/External resource/);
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

// Keep bounded, URL-free lifecycle evidence for failures in this test
// harness. This is diagnostic only: no error is treated as benign.
function interceptionTrace(limit=64) {
  const events=[];
  let sequence=0;
  const opaqueId=value=>typeof value==='string' && /^[a-zA-Z0-9._:-]{1,96}$/.test(value)?value:null;
  return {
    add(kind,fetchId,networkId,flag=null) {
      events.push({sequence:++sequence,kind,fetchId:opaqueId(fetchId),networkId:opaqueId(networkId),flag});
      if(events.length>limit)events.shift();
    },
    snapshot(){return events.map(event=>({...event}));}
  };
}

function testInterceptionTrace() {
  const trace=interceptionTrace(3);
  trace.add('pause','fetch-1','network-1',true);
  trace.add('network-failed',null,'network-1',true);
  trace.add('continuation-rejected','fetch-1','network-1',true);
  const first=trace.snapshot();
  assert.deepEqual(first.map(event=>event.kind),['pause','network-failed','continuation-rejected']);
  assert.ok(first.every(event=>event.networkId==='network-1'));
  trace.add('network-request',null,'https://example.invalid/private?secret=fixture',false);
  assert.deepEqual(trace.snapshot().map(event=>event.sequence),[2,3,4]);
  assert.equal(trace.snapshot()[2].networkId,null);
  assert.equal(first.length,3,'Retained failure snapshot is independent of later events');
  const reverse=interceptionTrace();
  reverse.add('pause','fetch-2','network-2',true);
  reverse.add('continuation-rejected','fetch-2','network-2',true);
  reverse.add('network-failed',null,'network-2',true);
  assert.deepEqual(reverse.snapshot().map(event=>event.kind),['pause','continuation-rejected','network-failed']);
}

export async function installOriginGuard(ws,call,origin) {
  testInterceptionTrace();
  const violations=new Set(), interceptedPaths=new Set(), errors=[];
  const trace=interceptionTrace();
  let firstErrorTrace=null;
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
      const {requestId,networkId,request}=m.params;
      const allowed=firstPartyURL(request.url,origin);
      trace.add('pause',requestId,networkId,allowed);
      if(!allowed) record('intercepted',request.url);
      else if(new URL(request.url).origin===origin)interceptedPaths.add(new URL(request.url).pathname);
      void call(allowed?'Fetch.continueRequest':'Fetch.failRequest',allowed?{requestId}:{requestId,errorReason:'BlockedByClient'}).then(()=>{
        trace.add('interception-completed',requestId,networkId,allowed);
      }).catch(error=>{
        trace.add('interception-rejected',requestId,networkId,error.message==='Invalid InterceptionId.');
        if(firstErrorTrace===null)firstErrorTrace=trace.snapshot();
        errors.push(error.message);
      });
    } else if(m.method==='Network.requestWillBeSent'){
      const {request,requestId,redirectResponse}=m.params;
      trace.add('network-request',null,requestId,Boolean(redirectResponse));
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
    } else if(m.method==='Network.loadingFailed'){
      trace.add('network-failed',null,m.params.requestId,m.params.canceled===true);
    } else if(m.method==='Network.loadingFinished'){
      trace.add('network-finished',null,m.params.requestId);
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
  // deny-only proxy in browser.mjs independently protects external egress;
  // the request guard still enforces exact origin for loopback traffic.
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
      assert.deepEqual(errors,[],'CDP origin interceptor completed'+(errors.length?'\nLifecycle evidence (diagnostic only): '+JSON.stringify({firstError:firstErrorTrace,recent:trace.snapshot()}):''));
      assert.deepEqual([...violations],[],'No browser request to an external resource');
    }
  };
}
