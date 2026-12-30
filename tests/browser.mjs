// Real Chrome against a loopback HTTPS reverse proxy; no external requests.
// All credentials and links are disposable CI fixtures.
import assert from 'node:assert/strict';
import {createServer} from 'node:https';
import {request,createServer as createHttpServer} from 'node:http';
import {readFileSync,mkdtempSync,rmSync,mkdirSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawn,execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {auditStaticResources,installOriginGuard} from './browser-origin.mjs';

auditStaticResources(fileURLToPath(new URL('..',import.meta.url)));

const origin='https://localhost:18443';
const dir=mkdtempSync(join(tmpdir(),'phurl-browser-'));
const cert=join(dir,'cert.pem'), key=join(dir,'key.pem');
execFileSync('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost','-keyout',key,'-out',cert],{stdio:'ignore'});
const pub=execFileSync('openssl',['x509','-in',cert,'-pubkey','-noout']);
const der=execFileSync('openssl',['pkey','-pubin','-outform','DER'],{input:pub});
const digest=execFileSync('openssl',['dgst','-sha256','-binary'],{input:der}).toString('base64');
const proxy=createServer({key:readFileSync(key),cert:readFileSync(cert)},(req,res)=>{
  const upstream=request({host:'127.0.0.1',port:18080,path:req.url,method:req.method,headers:{...req.headers,'x-forwarded-proto':'https'}},reply=>{
    res.writeHead(reply.statusCode,reply.headers); reply.pipe(res);
  });
  upstream.on('error',()=>{res.writeHead(502);res.end();}); req.pipe(upstream);
});
await new Promise(r=>proxy.listen(18443,'127.0.0.1',r));
// Independent protection against external egress: proxy requests and TLS
// tunnels are rejected locally, never forwarded to another host. Chromium
// can bypass proxies for loopback addresses; the CDP guard enforces the exact
// page resource origin, including other loopback ports and hosts.
const deniedProxyTargets=new Set();
const denyProxy=createHttpServer((req,res)=>{deniedProxyTargets.add(req.url);res.writeHead(403,{'Connection':'close'});res.end();});
denyProxy.on('connect',(req,socket)=>{deniedProxyTargets.add(req.url);socket.destroy();});
let chrome,ws;
let chromeLog='';
try {
  await new Promise(resolve=>denyProxy.listen(0,'127.0.0.1',resolve));
  chrome=spawn(process.env.CHROME_PATH||'google-chrome',['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-background-networking','--proxy-server=http://127.0.0.1:'+denyProxy.address().port,'--proxy-bypass-list=localhost:18443','--no-first-run','--remote-debugging-port=0','--remote-debugging-address=127.0.0.1','--ignore-certificate-errors-spki-list='+digest,'--user-data-dir='+join(dir,'profile'),'about:blank'],{stdio:['ignore','ignore','pipe'],detached:process.platform!=='win32'});
  chrome.stderr.on('data',data=>{chromeLog=(chromeLog+data.toString()).slice(-3000);});
  const sleep=ms=>new Promise(r=>setTimeout(r,ms));
  let target;
  for(let i=0;i<120&&!target;i++){try{const port=Number(readFileSync(join(dir,'profile','DevToolsActivePort'),'utf8').split('\n')[0]);if(port>0)target=(await(await fetch('http://127.0.0.1:'+port+'/json/list')).json()).find(t=>t.type==='page');}catch{} if(!target)await sleep(250);}
  assert.ok(target,'Chrome page available: '+chromeLog);
  ws=new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((r,j)=>{ws.addEventListener('open',r,{once:true});ws.addEventListener('error',j,{once:true});});
  let id=0; const pending=new Map(), errors=[];
  ws.addEventListener('message',event=>{const m=JSON.parse(event.data);if(m.id){const x=pending.get(m.id);if(x){pending.delete(m.id);m.error?x.reject(Error(m.error.message)):x.resolve(m.result);}}else if(m.method==='Runtime.exceptionThrown'){errors.push(m.params.exceptionDetails.text);}else if(m.method==='Page.javascriptDialogOpening'){errors.push(m.params.message);void call('Page.handleJavaScriptDialog',{accept:true});}});
  function call(method,params={}) {return new Promise((resolve,reject)=>{const i=++id;pending.set(i,{resolve,reject});ws.send(JSON.stringify({id:i,method,params}));setTimeout(()=>{if(pending.delete(i))reject(Error('CDP timeout '+method));},10000).unref();});}
  async function evaluate(expression){const r=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.text);return r.result.value;}
  async function waitFor(expr){for(let i=0;i<75;i++){try{if(await evaluate(expr))return;}catch{}await sleep(200);}throw Error('Browser condition failed: '+expr);}
  async function navigate(path,condition){await call('Page.navigate',{url:origin+path});await waitFor(condition);await waitFor("document.readyState==='complete'");await originGuard.checkPage(evaluate,path);}
  await call('Page.enable');await call('Runtime.enable');
  // Request interception catches attempts to load resources before egress,
  // including requests that would otherwise be silently blocked by CSP.
  const originGuard=await installOriginGuard(ws,call,origin);
  const screenshotDir=process.env.GITHUB_ACTIONS==='true'?process.env.PHURL_THEME_SCREENSHOTS:null;
  if (screenshotDir) mkdirSync(screenshotDir,{recursive:true});
  async function themeScreenshot(name) {
    if (!screenshotDir) return;
    await evaluate("document.fonts.ready.then(()=>true)");
    const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
    writeFileSync(join(screenshotDir,name+'.png'),Buffer.from(shot.data,'base64'));
  }
  await navigate('/',"document.querySelector('#shorten-sign-in-link') !== null");
  assert.equal(await evaluate("!document.querySelector('#surlform') && !document.querySelector('#bookmarklets') && document.querySelector('#shorten-sign-in-link').pathname==='/admin/login.php'"),true,'Guest-disabled homepage offers sign-in rather than an unusable form');
  await waitFor("document.querySelector('#colour-mode-toggle')?.hidden===false");
  assert.equal(await evaluate("document.querySelector('#colour-mode-toggle').getAttribute('aria-pressed')"),'false','Light theme remains the default');
  await evaluate("document.querySelector('#colour-mode-toggle').click()");
  await waitFor("document.documentElement.dataset.colourMode==='dark' && document.querySelector('#colour-mode-toggle').getAttribute('aria-pressed')==='true'");
  await navigate('/password_reset.php',"document.querySelector('input[name=email]')!==null");
  assert.equal(await evaluate("(()=>{const field=document.querySelector('#reset-email');return field.labels.length===1 && field.autocomplete==='email' && field.form.classList.contains('entry-form') && field.form.method==='post' && Boolean(field.form.elements.csrf.value);})()"),true,'Recovery request uses an accessible shared form');
  if(screenshotDir) {
    await call('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
    await waitFor("innerWidth===1280");
    await themeScreenshot('recovery-request-dark-desktop');
    await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
    await waitFor("innerWidth===375");
    await themeScreenshot('recovery-request-dark-mobile');
    await call('Emulation.clearDeviceMetricsOverride');
  }
  await navigate('/admin/login.php','document.querySelector("input[value=Login]") !== null');
  await waitFor("document.documentElement.dataset.colourMode==='dark'");
  if(screenshotDir) {
    await call('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
    await waitFor("innerWidth===1280");
    await themeScreenshot('login-dark-desktop');
  }
  await evaluate("document.querySelector('#colour-mode-toggle').click()");
  await waitFor("document.documentElement.dataset.colourMode==='light'");
  await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
  await waitFor("innerWidth===375 && document.readyState==='complete'");
  assert.equal(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('#login-password').labels.length===1 && document.querySelector('#login-password').autocomplete==='current-password' && document.querySelector('#logo a').pathname==='/'"),true,'Legacy login remains discoverable, labelled and mobile-safe');
  await themeScreenshot('login-light-mobile');
  await call('Emulation.clearDeviceMetricsOverride');
  await evaluate(`(()=>{const f=document.querySelector('input[name=form][value=login]').form;f.elements.uname.value='testadmin';f.elements.password.value='ci-strong-test-password-only';f.querySelector('input[type=submit]').click();})()`);
  await waitFor("location.pathname==='/admin/' && document.body.textContent.includes('Listing urls created by testadmin')");
  await waitFor("document.readyState==='complete'");
  await originGuard.checkPage(evaluate,'authenticated URLs');
  assert.equal(await evaluate(`(()=>{const a=document.querySelector('#menu > li > a');const b=document.querySelector('#menu form button');const sa=getComputedStyle(a),sb=getComputedStyle(b);return b.form.method==='post'&&b.form.querySelector('input[name=csrf]')!==null&&['fontSize','fontWeight','lineHeight','paddingTop','paddingLeft','backgroundColor','color','borderTopWidth'].every(k=>sa[k]===sb[k]);})()`),true,'POST logout matches navigation links without weakening CSRF');

  // All three presentations use the same authenticated routes and same JS.
  // Verify switching on the admin page, narrow public form, controls and assets.
  async function assertControlBoundary(selector,container) {
    const results=await evaluate(`(()=>{const luminance=colour=>{
      const channels=colour.match(/^rgb\\((\\d+), (\\d+), (\\d+)\\)$/)?.slice(1).map(value=>Number(value)/255);
      if(!channels)return NaN;
      const linear=channels.map(value=>value<=.04045?value/12.92:((value+.055)/1.055)**2.4);
      return .2126*linear[0]+.7152*linear[1]+.0722*linear[2];
    };const ratio=(a,b)=>(Math.max(a,b)+.05)/(Math.min(a,b)+.05);
    return Array.from(document.querySelectorAll(${JSON.stringify(selector)}),field=>{
      const style=getComputedStyle(field),surface=getComputedStyle(field.closest(${JSON.stringify(container)}));
      const border=luminance(style.borderTopColor),background=luminance(surface.backgroundColor),inside=luminance(style.backgroundColor);
      return parseFloat(style.borderTopWidth)>0&&style.borderTopStyle!=='none'&&ratio(border,background)>=3&&
        (style.backgroundColor==='rgba(0, 0, 0, 0)'||ratio(border,inside)>=3);
    });})()`);
    assert.ok(results.length>0&&results.every(Boolean),'Rendered control boundaries have at least 3:1 contrast: '+selector);
  }
  await navigate('/admin/site.php',"document.querySelector('#powered-by-select')!==null");
  assert.equal(await evaluate("document.querySelector('#powered-by-select').value==='1' && document.querySelector('#powered-by a')!==null"),true,'Footer credit is visible by default on existing installations');
  async function setFooterCredit(value) {
    const select=await call('Runtime.evaluate',{expression:"document.querySelector('#powered-by-select')",returnByValue:false});
    assert.ok(select.result.objectId);
    await call('Runtime.callFunctionOn',{objectId:select.result.objectId,functionDeclaration:"function(value){this.value=value;this.form.querySelector('input[type=submit]').click();}",arguments:[{value}],returnByValue:true});
    for(let i=0;i<75;i++){
      try {
        const active=await evaluate("({saved:document.querySelector('#setting-notice')?.classList.contains('setting-success'), visible:document.querySelector('#powered-by')!==null, selected:document.querySelector('#powered-by-select')?.value})");
        if(active?.saved && active.selected===value && active.visible===(value==='1'))return;
      } catch {}
      await sleep(200);
    }
    assert.fail('Footer credit setting did not persist');
  }
  await setFooterCredit('0');
  for (const theme of ['classic-v2','default','phurl-ng']) {
    await navigate('/admin/site.php', "document.querySelector('#theme-select')!==null");
    assert.deepEqual(await evaluate("Array.from(document.querySelector('#theme-select').options,o=>o.value)"),['classic-v2','default','phurl-ng']);
    // Pass theme names as data through CDP rather than constructing executable JS.
    const select=await call('Runtime.evaluate',{expression:"document.querySelector('#theme-select')",returnByValue:false});
    assert.ok(select.result.objectId);
    await call('Runtime.callFunctionOn',{objectId:select.result.objectId,functionDeclaration:"function(theme){this.value=theme;this.form.querySelector('input[type=submit]').click();}",arguments:[{value:theme}],returnByValue:true});
    let active;
    for(let i=0;i<75;i++){
      try { active=await evaluate("({theme:document.body.dataset.theme, selected:document.querySelector('#theme-select')?.value})"); } catch {}
      if(active?.theme===theme && active?.selected===theme)break;
      await sleep(200);
    }
    assert.deepEqual(active,{theme,selected:theme},'Theme setting persisted');
    assert.equal(await evaluate("(()=>{const names=['site_title','site_slogan','site_url','theme_path','shortcode_type','api_limit','pr_email','user_sett','show_powered_by'];return names.every(name=>{const f=Array.from(document.querySelectorAll('input[name=form]')).find(i=>i.value===name)?.form;return f&&f.action===location.origin+'/admin/site.php'&&f.method==='post'&&Boolean(f.elements.csrf.value);})&&(()=>{const release=document.querySelector('#release-check-form');return release&&release.action===location.origin+'/admin/site.php'&&release.method==='post'&&Boolean(release.elements.csrf.value);})();})()"),true,'All Site Administration settings use the same-origin POST route with CSRF in '+theme);
    assert.equal(await evaluate("document.querySelector('#country-attribution-status')?.textContent.startsWith('Country attribution is off.') && document.querySelector('#country-attribution-help')?.textContent.includes('Phurl performs no remote country lookup')"),true,'Country status is truthful and read-only in '+theme);
    assert.equal(await evaluate("document.querySelector('#release-status')!==null && document.querySelector('#release-notice')===null"),true,'Only one release notice on Site Settings in '+theme);
    // Every setting has a real accessible label, independently of theme.
    assert.equal(await evaluate("Array.from(document.querySelectorAll('.site-settings-panel form [name=data]')).length===9 && Array.from(document.querySelectorAll('.site-settings-panel form [name=data]')).every(input=>input.labels?.length===1)"),true,'Site settings controls have labels in '+theme);
    if (theme==='phurl-ng') {
      await call('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
      await waitFor("innerWidth===1280");
      assert.equal(await evaluate("(()=>{const fields=Array.from(document.querySelectorAll('.site-settings-panel form [name=data]'));return fields.every(input=>{const l=input.labels[0].getBoundingClientRect(), f=input.getBoundingClientRect(), b=input.form.querySelector('input[type=submit]').getBoundingClientRect();return getComputedStyle(input.form).display==='grid'&&l.right<=f.left&&f.right<=b.left&&Math.abs((f.top+f.bottom)/2-(b.top+b.bottom)/2)<2;});})()"),true,'Modern settings align labels, controls and update buttons');
      await assertControlBoundary('.site-settings-panel form [name=data], .site-settings-panel form input[type=submit]','#panel');
      await themeScreenshot('phurl-ng-settings-desktop');
      await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
      await waitFor("innerWidth===375");
      assert.equal(await evaluate("(()=>{const fields=Array.from(document.querySelectorAll('.site-settings-panel form [name=data]'));return document.documentElement.scrollWidth<=innerWidth&&fields.every(input=>{const l=input.labels[0].getBoundingClientRect(),f=input.getBoundingClientRect(),b=input.form.querySelector('input[type=submit]').getBoundingClientRect();return l.bottom<=f.top&&f.bottom<=b.top&&f.right<=innerWidth&&b.right<=innerWidth;});})()"),true,'Modern settings stack without horizontal overflow');
      await themeScreenshot('phurl-ng-settings-mobile');
      await evaluate("document.querySelector('#colour-mode-toggle').click()");
      await waitFor("document.documentElement.dataset.colourMode==='dark'");
      await assertControlBoundary('.site-settings-panel form [name=data], .site-settings-panel form input[type=submit]','#panel');
      await themeScreenshot('phurl-ng-settings-dark-mobile');
      await evaluate("document.querySelector('#colour-mode-toggle').click()");
      await waitFor("document.documentElement.dataset.colourMode==='light'");
      await call('Emulation.clearDeviceMetricsOverride');
    }
    await navigate('/',"location.pathname==='/' && document.querySelector('#surlform')!==null && document.readyState==='complete'");
    await call('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
    await waitFor("innerWidth===1280 && document.readyState==='complete'");
    if (theme==='default') {
      assert.equal(await evaluate("document.querySelector('.theme-url-label').textContent==='Paste a link to shorten:' && getComputedStyle(document.querySelector('#shorten img')).display==='none' && !document.querySelector('#shorten-options').open && getComputedStyle(document.querySelector('#url-box')).width==='800px' && document.querySelector('#classic-actions #button').getBoundingClientRect().top>document.querySelector('#shorten-options').getBoundingClientRect().bottom && document.querySelector('#classic-actions #hbutton').hidden"),true,'Classic v3 follows the simplified historical form: rectangular full-width field, collapsed customisation, separate submit button');
    }
    assert.equal(await evaluate("document.querySelector('#powered-by')===null && document.querySelector('#footer p')!==null"),true,'Footer preference persists for '+theme);
    if(theme==='phurl-ng') await assertControlBoundary('#url-box','#shorten');
    await themeScreenshot(theme+'-home-desktop');
    await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
    await waitFor("innerWidth===375");
    assert.equal(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('#url-box').getBoundingClientRect().right<=innerWidth && document.querySelector('#shorten-options')!==null && document.querySelector('#create-password')!==null"),true,'Complete, mobile-safe shortening controls with '+theme);
    const cssOk=await evaluate(`(async()=>{const urls=Array.from(document.querySelectorAll('link[rel=stylesheet]'),a=>a.href);for(const u of urls){const r=await fetch(u);if(!r.ok||!r.headers.get('cache-control').includes('immutable'))return false;const h=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await r.arrayBuffer())),b=>b.toString(16).padStart(2,'0')).join('');if(!new URL(u).pathname.includes('.'+h+'.'))return false;}return urls.length;})()`);
    assert.equal(cssOk,theme==='default'?1:2,'Every stylesheet has an exact fingerprint for '+theme);
    await themeScreenshot(theme+'-home-mobile');
    await evaluate("document.querySelector('#colour-mode-toggle').click()");
    await waitFor("document.documentElement.dataset.colourMode==='dark'");
    assert.deepEqual(await evaluate("({page:getComputedStyle(document.body).backgroundColor, text:getComputedStyle(document.body).color, field:getComputedStyle(document.querySelector('#url')).backgroundColor, fits:document.documentElement.scrollWidth<=innerWidth})"),{page:'rgb(21, 29, 38)',text:'rgb(237, 242, 247)',field:'rgb(41, 56, 72)',fits:true},'Readable dark colours and mobile layout for '+theme);
    if(theme==='phurl-ng') await assertControlBoundary('#url-box','#shorten');
    await themeScreenshot(theme+'-dark-home-mobile');
    await navigate('/admin/',"location.pathname==='/admin/' && document.querySelector('#url_list')!==null");
    await waitFor("document.documentElement.dataset.colourMode==='dark'");
    assert.equal(await evaluate("getComputedStyle(document.querySelector('#url_list th')).color==='rgb(237, 242, 247)' && document.querySelector('#colour-mode-toggle').getAttribute('aria-pressed')==='true'"),true,'Dark preference survives navigation and applies to admin UI');
    await call('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
    await waitFor("innerWidth===1280 && document.readyState==='complete'");
    await themeScreenshot(theme+'-dark-admin-desktop');
    await evaluate("document.querySelector('#colour-mode-toggle').click()");
    await waitFor("document.documentElement.dataset.colourMode==='light'");
    await call('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
    await navigate('/admin/',"location.pathname==='/admin/' && document.querySelector('#url_list')!==null && document.readyState==='complete'");
    await themeScreenshot(theme+'-admin-desktop');
    assert.equal(await evaluate("getComputedStyle(document.querySelector('#url_list th:last-child')).whiteSpace==='nowrap' && getComputedStyle(document.querySelector('#url_list tbody td:first-child')).whiteSpace==='nowrap'"),true,'IDs and action headings do not split across lines');
    await navigate('/admin/users.php',"location.pathname==='/admin/users.php' && document.querySelector('#user-list')!==null && document.readyState==='complete'");
    assert.equal(await evaluate(`(()=>{const row=document.querySelector('#user-list .user-actions form')?.closest('td');const a=row?.querySelector('a'),b=row?.querySelector('button');if(!a||!b||b.form.method!=='post'||!b.form.querySelector('input[name=csrf]'))return false;const sa=getComputedStyle(a),sb=getComputedStyle(b);return ['fontSize','fontWeight','lineHeight','color','backgroundColor','paddingTop','borderTopWidth'].every(k=>sa[k]===sb[k]);})()`),true,'User actions have consistent styling without weakening POST/CSRF');
    await themeScreenshot(theme+'-users-desktop');
    await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
    await waitFor("innerWidth===375");
    assert.equal(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('.user-table-scroll').scrollWidth>=document.querySelector('.user-table-scroll').clientWidth"),true,'User table scrolls inside page at mobile widths');
    await call('Emulation.clearDeviceMetricsOverride');
    await navigate('/admin/account.php',"location.pathname==='/admin/account.php' && document.querySelector('input[name=form][value=passwordChange]')!==null");
    assert.equal(await evaluate("(()=>{const f=document.querySelector('input[name=form][value=passwordChange]').form;return f.action===location.origin+'/admin/account.php' && f.method==='post' && Boolean(f.elements.csrf.value);})()"),true,'Password change submits to the correct same-origin POST route with CSRF in '+theme);
  }
  // Update only the disposable account's display name using the ordinary profile form.
  assert.equal(await evaluate("document.querySelector('#profile-first').labels.length===1 && document.querySelector('#profile-last').labels.length===1 && document.querySelector('#profile-password').autocomplete==='current-password'"),true,'Profile form has labelled fields');
  async function saveProfile(first,last) {
    const form=await call('Runtime.evaluate',{expression:"document.querySelector('#profile-form')",returnByValue:false});
    assert.ok(form.result.objectId);
    await call('Runtime.callFunctionOn',{objectId:form.result.objectId,functionDeclaration:"function(first,last){this.elements.fname.value=first;this.elements.lname.value=last;this.elements.profilePassword.value='ci-strong-test-password-only';this.querySelector('input[type=submit]').click();}",arguments:[{value:first},{value:last}],returnByValue:true});
    await waitFor("document.querySelector('#profile-notice')?.textContent.includes('updated') && document.readyState==='complete'");
    await navigate('/admin/account.php',"document.querySelector('#profile-form')!==null");
    assert.deepEqual(await evaluate("({first:document.querySelector('#profile-first').value,last:document.querySelector('#profile-last').value})"),{first,last},'Profile names persist after reload');
    assert.equal(await evaluate("document.querySelector('#profile-password').value==='' && document.body.textContent.includes('testadmin') && document.body.textContent.includes('admin@example.invalid')"),true,'Password, username and recovery address remain unchanged');
  }
  await saveProfile('Synthetic','Profile editing');
  // The installation fixture may start with empty names; use a second valid name.
  await saveProfile('Synthetic','Updated profile');
  await navigate('/admin/site.php',"document.querySelector('#powered-by-select')!==null");
  await setFooterCredit('1');
  await navigate('/',"document.querySelector('#powered-by a')!==null");
  // Exercise a real non-theme settings submission and restore the disposable fixture.
  await navigate('/admin/site.php',"location.pathname==='/admin/site.php' && document.querySelector('input[name=form][value=site_title]')!==null");
  const originalTitle=await evaluate("document.querySelector('input[name=form][value=site_title]').form.elements.data.value");
  const titleFixture='goonhilly site settings fixture';
  assert.notEqual(originalTitle,titleFixture);
  async function submitSiteTitle(title) {
    const input=await call('Runtime.evaluate',{expression:"document.querySelector('input[name=form][value=site_title]').form.elements.data",returnByValue:false});
    assert.ok(input.result.objectId);
    await call('Runtime.callFunctionOn',{objectId:input.result.objectId,functionDeclaration:"function(title){this.value=title;this.form.querySelector('input[type=submit]').click();}",arguments:[{value:title}],returnByValue:true});
    await waitFor("location.pathname==='/admin/site.php' && document.querySelector('#setting-notice')?.classList.contains('setting-success')");
    await navigate('/admin/site.php',"location.pathname==='/admin/site.php' && document.querySelector('input[name=form][value=site_title]')!==null");
    assert.equal(await evaluate("document.querySelector('input[name=form][value=site_title]').form.elements.data.value"),title,'Site title persists after a fresh navigation');
  }
  await submitSiteTitle(titleFixture);
  await submitSiteTitle(originalTitle);
  if (process.env.PHURL_TEST_RELEASE_CACHE==='1') {
    await navigate('/admin/',"document.querySelector('#release-notice')!==null");
    assert.equal(await evaluate("!document.querySelector('#release-notice').hidden && document.querySelector('#release-notice-link').textContent.includes('Update available: 99.0.0')"),true,'Other admin pages retain the known update banner');
    await navigate('/admin/site.php',"location.pathname==='/admin/site.php' && document.querySelector('#release-check-form')!==null");
    assert.equal(await evaluate("document.querySelector('#release-status').classList.contains('release-available') && document.querySelector('#release-notice')===null && document.querySelector('#release-status').textContent.includes('Unable to check GitHub')"),true,'Known update stays visible on failed check');
    await evaluate("document.querySelector('#release-check-form button').click()");
    await waitFor("!document.querySelector('#release-check-form button').disabled && document.querySelector('#release-status').textContent.includes('Unable to check GitHub')");
    assert.equal(await evaluate("location.pathname==='/admin/site.php' && document.querySelector('#release-status').textContent.includes('Update available: 99.0.0')"),true,'Manual refresh does not navigate to a blank error page');
    // Simulate a browser transport failure locally; never contact a real release service.
    const cachedMessage=await evaluate("document.querySelector('#release-status').textContent");
    await evaluate("(()=>{const original=window.fetch;window.fetch=(url,options)=>url==='/admin/site.php'?Promise.reject(new Error('synthetic transport failure')):original(url,options);})()");
    for (let retry=0;retry<2;retry++) {
      await evaluate("document.querySelector('#release-check-form button').click()");
      await waitFor("!document.querySelector('#release-check-form button').disabled && document.querySelector('#release-status').textContent.includes('Unable to refresh the release status')");
      assert.equal(await evaluate("document.querySelector('#release-status').classList.contains('release-available') && document.querySelector('#release-notice')===null"),true,'Known update retains its single highlighted status after transport failure');
      assert.equal(await evaluate("document.querySelector('#release-status').textContent"),cachedMessage+' Unable to refresh the release status. Please try again later.','Transport failure does not erase or repeat the known status');
    }
  }
  await navigate('/admin/account.php',"document.querySelector('input[name=curPassword]')!==null");
  await navigate('/admin/api.php',"document.querySelector('input[name=form][value=rotate_token]')!==null");
  // Start at a different document, as a real external bookmarklet does.
  await navigate('/admin/',"location.pathname==='/admin/' && document.querySelector('#url_list')!==null");
  await navigate('/#phurl-url=https%3A%2F%2Fexample.org%2Fbrowser-fixture&phurl-custom=1', "location.pathname==='/' && document.querySelector('#surlform') !== null && document.readyState==='complete'");
  await waitFor("location.hash==='' && document.querySelector('#url').value==='https://example.org/browser-fixture' && document.querySelector('#alias-custom').checked");
  assert.equal(await evaluate("fetch('/browser-test').then(r=>r.status)"),404);
  assert.equal(await evaluate("document.querySelector('#shorten img').naturalWidth > 0"),true,'Original graphic loads');
  assert.equal(await evaluate("getComputedStyle(document.getElementById('header')).opacity"),'1');
  const fingerprinted=await evaluate(`(async()=>{const urls=[document.querySelector('link[rel=stylesheet]').href, document.querySelector('script[src]').src];for(const u of urls){const r=await fetch(u);if(!r.ok||!r.headers.get('cache-control').includes('immutable'))return false;const h=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await r.arrayBuffer())),b=>b.toString(16).padStart(2,'0')).join('');if(!new URL(u).pathname.includes('.'+h+'.'))return false;}return true;})()`);
  assert.equal(fingerprinted,true,'Theme asset URLs match the exact response bytes');
  await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
  await waitFor("innerWidth===375");
  assert.equal(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('#url-box').getBoundingClientRect().right<=innerWidth"),true,'No horizontal overflow on narrow home screen');
  await call('Emulation.clearDeviceMetricsOverride');
  await evaluate(`(()=>{document.querySelector('#custom-alias').value='browser-test';document.querySelector('#url').value='example.org/browser-fixture';document.querySelector('#button').click();})()`);
  await waitFor("document.querySelector('#url').value === 'https://localhost:18443/browser-test'");
  assert.equal(await evaluate("!document.querySelector('#shorten-result').hidden && document.querySelector('#result-short').href==='https://localhost:18443/browser-test' && Number(document.querySelector('#result-short-length').textContent)>0"),true);
  assert.equal(await evaluate("document.querySelector('#result-original').textContent==='https://example.org/browser-fixture' && Number(document.querySelector('#result-original-length').textContent)===[...'https://example.org/browser-fixture'].length && Number(document.querySelector('#result-short-length').textContent)===[...document.querySelector('#result-short').textContent].length"),true,'Character count compares complete normalized URLs including the scheme');
  assert.equal(await evaluate("fetch('/includes/jquery.js').then(r=>r.status)"),404);
  assert.equal(await evaluate("fetch('/includes/themes/default/jquery.js').then(r=>r.status)"),404);
  assert.equal(await evaluate("fetch('/includes/data/world-countries.json').then(r=>r.status)"),404,'Map data is packaged for server rendering, not an extra direct route');
  assert.equal(await evaluate("document.querySelector('#button').hidden && !document.querySelector('#hbutton').hidden && getComputedStyle(document.querySelector('#button')).display==='none' && getComputedStyle(document.querySelector('#hbutton')).display!=='none' && document.querySelectorAll('[style]').length===0"),true,'Shortening result swaps visible actions without inline styles');
  // Synthetic clipboard permissions: assert the exact requested value and the
  // real selection fallback when permission is denied, without touching host clipboard.
  async function verifyShortCopy(button, input, message) {
    const expected='https://localhost:18443/browser-test';
    await waitFor(`document.querySelector('${button}')?.hidden===false`);
    await evaluate(`Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async value=>{window.fixtureCopied=value;}}});document.querySelector('${button}').click()`);
    await waitFor(`document.querySelector('${message}').textContent==='Copied.'`);
    assert.equal(await evaluate('window.fixtureCopied'),expected,'Copies the exact short URL');
    await evaluate(`Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async ()=>{throw new Error('fixture permission denied');}}});document.querySelector('${button}').click()`);
    await waitFor(`document.querySelector('${message}').textContent.includes('Short URL selected')`);
    assert.equal(await evaluate(`(()=>{const field=document.querySelector('${input}');return field.value.slice(field.selectionStart,field.selectionEnd);})()`),expected,'Denied clipboard selects only the short URL');
    await evaluate("delete navigator.clipboard; delete window.fixtureCopied");
  }
  await verifyShortCopy('#copy-short','#url','#copy-message');
  // The complete RGBA fixture was independently decoded to the exact canonical
  // synthetic short URL before being pinned here. The browser must produce that
  // same matrix, including the white four-module quiet zone, in every context.
  async function verifyLocalQr(prefix) {
    const button='#'+prefix+'-qr-toggle', canvas='#'+prefix+'-qr-image';
    await waitFor(`document.querySelector('${button}')?.hidden===false`);
    assert.equal(await evaluate("performance.getEntriesByType('resource').filter(x=>new URL(x.name).pathname.includes('/qrcode.')).length"),0,'Encoder is not loaded before consent to generate');
    if (prefix==='result') {
      // Simulate an unavailable first-party encoder, then allow only the
      // normal same-origin request to succeed on a manual retry.
      await call('Network.setBlockedURLs',{urls:['http://*','https://example.org/*','https://example.net/*','*qrcode.*.js']});
      await evaluate(`document.querySelector('${button}').click()`);
      await waitFor("document.querySelector('#result-qr-message').textContent.includes('Unable to generate') && !document.querySelector('#result-qr-toggle').disabled");
      assert.equal(await evaluate("document.querySelector('#result-qr-image').hidden && document.querySelector('#result-qr-toggle').getAttribute('aria-expanded')==='false' && document.querySelector('#result-short').href==='https://localhost:18443/browser-test'"),true,'Failed QR keeps the short URL usable');
      await call('Network.setBlockedURLs',{urls:['http://*','https://example.org/*','https://example.net/*']});
    }
    await evaluate(`(()=>{const b=document.querySelector('${button}');b.focus();window.qrKeyboardClicks=0;b.addEventListener('click',event=>{if(event.isTrusted)window.qrKeyboardClicks++;},{once:true});})()`);
    assert.equal(await evaluate(`document.activeElement===document.querySelector('${button}')`),true,'QR button accepts keyboard focus');
    // Enter is a character-producing key. Send the full CDP keyDown event,
    // including its text, so Chrome executes the native button activation.
    await call('Input.dispatchKeyEvent',{type:'keyDown',key:'Enter',code:'Enter',text:'\r',unmodifiedText:'\r',windowsVirtualKeyCode:13,nativeVirtualKeyCode:13});
    await call('Input.dispatchKeyEvent',{type:'keyUp',key:'Enter',code:'Enter',windowsVirtualKeyCode:13,nativeVirtualKeyCode:13});
    await waitFor('window.qrKeyboardClicks===1');
    try {
      await waitFor(`!document.querySelector('${canvas}').hidden`);
    } catch (error) {
      throw new Error('QR keyboard activation did not render: '+await evaluate(`document.querySelector('#${prefix}-qr-message').textContent`),{cause:error});
    }
    await evaluate('delete window.qrKeyboardClicks');
    const result=await evaluate(`(async()=>{const c=document.querySelector('${canvas}');const b=document.querySelector('${button}');const d=c.getContext('2d').getImageData(0,0,c.width,c.height).data;const h=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',d)),v=>v.toString(16).padStart(2,'0')).join(''); const url=new URL(document.querySelector('meta[name=phurl-qr-asset]').content,location.origin);const r=await fetch(url);const bytes=await r.arrayBuffer();const fingerprint=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),v=>v.toString(16).padStart(2,'0')).join('');return {width:c.width,height:c.height,hash:h,expanded:b.getAttribute('aria-expanded'),label:c.getAttribute('aria-label'),asset:r.ok&&url.origin===location.origin&&url.pathname.includes('.'+fingerprint+'.')&&r.headers.get('cache-control').includes('immutable')};})()`);
    assert.deepEqual(result,{width:148,height:148,hash:'649e7b3a1f58a840e1c4d6b369dea9e6bf05646322caf482c1bfc85eec99263a',expanded:'true',label:'QR code of the short URL',asset:true},'Exact independently decoded QR matrix and first-party asset');
    await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
    await waitFor('innerWidth===375');
    assert.equal(await evaluate(`document.documentElement.scrollWidth<=innerWidth && document.querySelector('${canvas}').getBoundingClientRect().right<=innerWidth`),true,'QR fits mobile');
    await themeScreenshot(prefix+'-qr-mobile');
    await evaluate("document.querySelector('#colour-mode-toggle').click()");
    await waitFor("document.documentElement.dataset.colourMode==='dark'");
    assert.equal(await evaluate(`(()=>{const c=document.querySelector('${canvas}');const d=c.getContext('2d').getImageData(0,0,c.width,c.height).data; return getComputedStyle(c).backgroundColor==='rgb(255, 255, 255)'&&d[0]===255&&d[1]===255&&d[2]===255&&d[3]===255&&document.documentElement.scrollWidth<=innerWidth;})()`),true,'Dark mode retains opaque white QR quiet zone and mobile fit');
    await themeScreenshot(prefix+'-qr-dark-mobile');
    await evaluate("document.querySelector('#colour-mode-toggle').click()");
    await waitFor("document.documentElement.dataset.colourMode==='light'");
    await call('Emulation.clearDeviceMetricsOverride');
    await evaluate(`document.querySelector('${button}').click()`);
    assert.equal(await evaluate(`document.querySelector('${canvas}').hidden&&document.querySelector('${button}').getAttribute('aria-expanded')==='false'`),true,'QR can be hidden');
  }
  await verifyLocalQr('result');
  assert.equal(await evaluate("fetch('/includes/themes/default/qrcode.js').then(r=>r.status)"),404,'Only exact fingerprinted QR asset is served');

  await evaluate("document.querySelector('#hbutton').click()");
  await waitFor("location.pathname==='/browser-test-' && document.body.textContent.includes('Statistics for')");
  assert.equal(await evaluate("document.querySelector('#stats-copy-url').readOnly && document.querySelector('#stats-copy-url').labels.length===1"),true,'Statistics has a labelled, manually copyable short URL');
  await verifyShortCopy('#stats-copy-short','#stats-copy-url','#stats-copy-message');
  await verifyLocalQr('stats');
  assert.equal(await evaluate("Number(document.querySelector('#stats-total').textContent)===0 && !document.querySelector('#stats-empty').hidden && document.querySelector('#stats-geography')===null"),true);
  assert.equal(await evaluate("!document.querySelector('#stats-world-map') && !document.querySelector('#stats-pie-panel') && !document.querySelector('#stats-regions') && !document.body.textContent.includes('Optional offline country datasets')"),true,'Default-off geography is absent, not an empty dashboard');
  // Check every built-in presentation for both empty and known-country data.
  // Switching with the real administrator form also keeps the normal asset
  // loading path (fingerprinted styles/scripts), rather than constructing HTML.
  async function verifyStatsThemes(populated) {
    for(const theme of ['classic-v2','default','phurl-ng']){
      await navigate('/admin/site.php',"document.querySelector('#theme-select')!==null");
      const select=await call('Runtime.evaluate',{expression:"document.querySelector('#theme-select')",returnByValue:false});
      assert.ok(select.result.objectId);
      await call('Runtime.callFunctionOn',{objectId:select.result.objectId,functionDeclaration:"function(theme){this.value=theme;this.form.querySelector('input[type=submit]').click();}",arguments:[{value:theme}],returnByValue:true});
      await waitFor("document.body.dataset.theme==="+JSON.stringify(theme)+" && document.querySelector('#theme-select').value==="+JSON.stringify(theme));
      await navigate('/browser-test-',"location.pathname==='/browser-test-' && document.body.dataset.theme==="+JSON.stringify(theme)+" && document.querySelector('#stats-total')!==null");
      await waitFor("performance.getEntriesByType('resource').some(entry=>new URL(entry.name).pathname==='/includes/dynstats.php')");
      assert.equal(await evaluate((populated?"document.querySelectorAll('#stats-world-map path').length===177 && document.querySelector('#stats-world-map [data-country=GB]').classList.contains('stats-map-5') && document.querySelectorAll('#stats-pie .stats-pie-slice').length>0 && document.querySelector('#stats-map-empty').hidden":"Number(document.querySelector('#stats-total').textContent)===0 && !document.querySelector('#stats-geography')")),true,'Appropriate regional presentation in '+theme+' ('+(populated?'historical data':'default-off')+')');
      await originGuard.checkPage(evaluate,'stats '+theme);
    }
  }
  await verifyStatsThemes(false);
  await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
  await waitFor("innerWidth===375");
  assert.equal(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('#stats-copy-url').getBoundingClientRect().right<=innerWidth && document.querySelector('#stats-copy-short').getBoundingClientRect().right<=innerWidth"),true,'Responsive total and copy controls');
  await themeScreenshot('light-stats-mobile');
  await call('Emulation.clearDeviceMetricsOverride');
  const redirect=await originGuard.observeManualRedirect(evaluate,'/browser-test','https://example.org/browser-fixture');
  assert.equal(redirect,'opaqueredirect');
  await waitFor("Number(document.querySelector('#stats-total').textContent)>0");
  assert.equal(await evaluate("!document.querySelector('#stats-geography') && document.querySelector('#stats-empty').hidden"),true,'Total clicks still refresh when geography is absent');
  // Only the synthetic browser fixture in a disposable GitHub runner can seed country rows.
  assert.equal(process.env.GITHUB_ACTIONS,'true');
  let fixtureExec=['compose','exec','-T','app'];
  if (process.env.PHURL_BROWSER_FIXTURE_CONTAINER) {
    const fixture=process.env.PHURL_BROWSER_FIXTURE_CONTAINER;
    assert.match(fixture,/^[a-f0-9]{64}$/);
    assert.match(process.env.PHURL_CANDIDATE_OWNER||'',/^[a-f0-9]{32}$/);
    const components=JSON.parse(execFileSync('docker',['inspect','--format','{{json .Config.Labels}}',fixture],{encoding:'utf8'}));
    assert.equal(components['org.phurl.candidate.fixture'],process.env.PHURL_CANDIDATE_OWNER);
    assert.equal(components['com.docker.compose.project'],`phurl-candidate-${process.env.GITHUB_RUN_ID}-${process.env.GITHUB_RUN_ATTEMPT}-${process.env.CANDIDATE_ARCH}`);
    assert.equal(components['com.docker.compose.service'],'app');
    fixtureExec=['exec',fixture];
  }
  execFileSync('docker',[...fixtureExec,'php','-r', `require "/var/www/html/includes/config.php"; require "/var/www/html/includes/functions.php"; db_connect(); if(get_phurl_option("site_url")!=="https://localhost:18443") exit(1); $link=db_fetch_assoc(db_query("SELECT u.code FROM ".DB_PREFIX."urls u JOIN ".DB_PREFIX."users a ON u.api=a.apiKey WHERE BINARY u.alias=? AND u.url=? AND a.uname=? AND a.email=?",["browser-test","https://example.org/browser-fixture","testadmin","admin@example.invalid"])); if(!$link) exit(1); foreach(["GB"=>5,"FR"=>3,"US"=>2,"DE"=>2,"ES"=>1,"IT"=>1] as $country=>$clicks) db_query("INSERT INTO ".DB_PREFIX."stats (alias,country,clicks) VALUES (?,?,?)",[$link["code"],$country,$clicks]);`],{stdio:'ignore'});
  await navigate('/browser-test-',"document.querySelector('#stats-world-map')!==null");
  await waitFor("document.querySelector('#stats-world-map [data-country=GB]').classList.contains('stats-map-5') && document.querySelector('#stats-world-map [data-country=FR]').classList.contains('stats-map-3') && document.querySelector('#stats-countries').textContent.includes('GB') && document.querySelector('#stats-pie-legend').textContent.includes('FR')");
  assert.equal(await evaluate("!document.querySelector('#stats-map-empty').hidden"),false,'Known synthetic location highlights map');
  assert.equal(await evaluate("document.querySelector('#stats-geography').textContent.includes('Recorded historical country estimates only')"),true,'Stored country aggregates remain available without misleading collection claims');
  await verifyStatsThemes(true);
  await evaluate("document.querySelector('#colour-mode-toggle').click()");
  await waitFor("document.documentElement.dataset.colourMode==='dark'");
  assert.deepEqual(await evaluate("({high:getComputedStyle(document.querySelector('#stats-world-map [data-country=GB]')).fill, middle:getComputedStyle(document.querySelector('#stats-world-map [data-country=FR]')).fill})"),{high:'rgb(213, 242, 255)',middle:'rgb(106, 174, 207)'},'Dark map retains distinct ordered highlighting');
  await call('Emulation.setDeviceMetricsOverride',{width:1280,height:1100,deviceScaleFactor:1,mobile:false});
  await waitFor("innerWidth===1280 && document.readyState==='complete'");
  await themeScreenshot('dark-stats-desktop');
  await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
  await waitFor("innerWidth===375 && document.readyState==='complete'");
  assert.equal(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('#stats-world-map').getBoundingClientRect().right<=innerWidth && document.querySelector('#stats-copy-short').getBoundingClientRect().right<=innerWidth"),true,'Dark statistics map and copy controls fit mobile');
  await themeScreenshot('dark-stats-mobile');
  await call('Emulation.setDeviceMetricsOverride',{width:1280,height:1100,deviceScaleFactor:1,mobile:false});
  await waitFor("innerWidth===1280");
  await evaluate("document.querySelector('#colour-mode-toggle').click()");
  await waitFor("document.documentElement.dataset.colourMode==='light'");
  await call('Emulation.clearDeviceMetricsOverride');
  const geographyScopes=await evaluate("Promise.all([fetch('/includes/dynstats.php?alias=browser-test',{credentials:'omit'}).then(r=>r.json()),fetch('/includes/dynstats.php?alias=browser-test').then(r=>r.json())]).then(([pub,owner])=>[pub.countryScope,pub.countries.length,owner.countryScope,owner.countries.length])");
  assert.equal(geographyScopes[0],'listed'); assert.ok(geographyScopes[1]<=5); assert.equal(geographyScopes[2],'all'); assert.equal(geographyScopes[3],6);
  // Public stats also render without an owner session or third-party fetches.
  await evaluate("document.querySelector('form[action=\"/admin/logout.php\"] button').click()");
  await waitFor("location.pathname==='/' && document.querySelector('#shorten-sign-in-link')!==null");
  await navigate('/browser-test-',"document.querySelector('#stats-world-map')!==null");
  await waitFor("performance.getEntriesByType('resource').some(entry=>new URL(entry.name).pathname==='/includes/dynstats.php')");
  assert.equal(await evaluate("document.querySelectorAll('#stats-world-map path').length===177 && !document.querySelector('#stats-country-details') && document.querySelectorAll('#stats-pie .stats-pie-slice').length>0"),true,'Public regional statistics still use local data');
  await originGuard.checkPage(evaluate,'public stats');
  await navigate('/admin/login.php','document.querySelector("input[value=Login]") !== null');
  await evaluate(`(()=>{const f=document.querySelector('input[name=form][value=login]').form;f.elements.uname.value='testadmin';f.elements.password.value='ci-strong-test-password-only';f.querySelector('input[type=submit]').click();})()`);
  await waitFor("location.pathname==='/admin/' && document.body.textContent.includes('Listing urls created by testadmin')");
  await waitFor("document.readyState==='complete'");
  await originGuard.checkPage(evaluate,'authenticated URLs');
  await navigate('/admin/',"location.pathname==='/admin/' && document.querySelector('#search_alias') !== null");
  await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
  await waitFor("innerWidth===375 && document.readyState==='complete'");
  assert.equal(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('#search_alias').getBoundingClientRect().right<=innerWidth && getComputedStyle(document.querySelector('#panel')).overflowX==='auto'"),true,'Legacy search fields stay visible while wide results scroll inside the panel');
  await call('Emulation.clearDeviceMetricsOverride');
  await evaluate("(()=>{const f=document.querySelector('#search_alias');f.value='browser-test';f.form.querySelector('button[type=submit]').click();})()");
  await waitFor("document.body.textContent.includes('1 URL(s) found.') && document.querySelector('#url_list tbody').textContent.includes('browser-test')");
  await evaluate("Array.from(document.querySelectorAll('#url_list tbody a')).find(a=>a.textContent==='Delete').click()");
  await waitFor("document.body.textContent.includes('Delete shortened URL?') && document.querySelector('button[name=confirm]') !== null");
  await evaluate("document.querySelector('button[name=confirm]').click()");
  await waitFor("document.body.textContent.includes('0 URL(s) found.') && document.querySelector('#url_list tbody') !== null");
  assert.equal(await evaluate("fetch('/browser-test').then(r=>r.status)"),404);
  await navigate('/?atomic-creation-fixture=1',"document.querySelector('#surlform') !== null && document.readyState==='complete'");
  await evaluate(`(()=>{document.querySelector('#shorten-options').open=true;document.querySelector('#url').value='https://example.org/browser-atomic';document.querySelector('#alias-custom').click();document.querySelector('#custom-alias').value='browser-test';document.querySelector('#create-expiry').value='2099-06-01T12:30:45';document.querySelector('#create-password').value='ci-browser-protection-only';document.querySelector('#button').click();})()`);
  // The deleted browser-test alias is still reserved. A failed request must
  // not silently clear protection before the user retries with a new alias.
  await waitFor("!document.querySelector('#button').disabled && !document.querySelector('#create-password').disabled");
  assert.equal(errors.filter(e=>e==='This alias is already reserved.').length,1,'Expected one alias conflict dialog');
  errors.splice(errors.indexOf('This alias is already reserved.'),1);
  assert.equal(await evaluate("document.querySelector('#create-password').value==='ci-browser-protection-only' && document.querySelector('#create-expiry').value.startsWith('2099-06-01T12:30:45')"),true,'Failed creation retains password and expiry for safe retry');
  // Exercise a synthetic temporary allocation failure without forcing exhaustion
  // or modifying the database. Both current and older response envelopes should
  // leave the form ready for a deliberate retry with protection retained.
  await evaluate(`(()=>{
    const original=window.fetch;
    const codes=['17','06'];
    window.fetch=(input,options)=>{
      if(input!=='/api/create.php') return original(input,options);
      const code=codes.shift();
      if(codes.length===0) window.fetch=original;
      return Promise.resolve(new Response(JSON.stringify({code:'503',error:[code]}),{status:503,headers:{'Content-Type':'application/json'}}));
    };
  })()`);
  for (let attempt=0;attempt<2;attempt++) {
    await evaluate("document.querySelector('#button').click()");
    await waitFor("!document.querySelector('#button').disabled && !document.querySelector('#create-password').disabled");
    const message='Unable to allocate a short URL at the moment. Please try again later.';
    assert.equal(errors.filter(e=>e===message).length,1,'Temporary allocation failure is not an alias conflict');
    errors.splice(errors.indexOf(message),1);
    assert.equal(await evaluate("document.querySelector('#create-password').value==='ci-browser-protection-only' && document.querySelector('#create-expiry').value.startsWith('2099-06-01T12:30:45')"),true,'Temporary failure retains protection');
  }
  await evaluate("document.querySelector('#custom-alias').value='browser-atomic';document.querySelector('#button').click()");
  await waitFor("document.querySelector('#url').value==='https://localhost:18443/browser-atomic'");
  assert.equal(await evaluate("document.querySelector('#create-password').value==='' && !document.body.textContent.includes('ci-browser-protection-only')"),true,'Client result does not expose password');
  await evaluate("document.querySelector('#result-qr-toggle').click()");
  await waitFor("!document.querySelector('#result-qr-image').hidden");
  await evaluate("(()=>{const field=document.querySelector('#url');field.value='https://example.org/another-fixture';field.dispatchEvent(new Event('input',{bubbles:true}));})()");
  assert.equal(await evaluate("document.querySelector('#shorten-result').hidden && document.querySelector('#result-qr-image').hidden && document.querySelector('#result-qr-image').width===0 && document.querySelector('#result-qr-toggle').getAttribute('aria-expanded')==='false'"),true,'Editing the input clears the previous QR and short result');
  await navigate('/browser-atomic',"location.pathname==='/password.php' && document.body.textContent.includes('password protected')");
  assert.equal(await evaluate("(()=>{const field=document.querySelector('#protected-link-password');return field.labels.length===1 && field.labels[0].textContent.trim()==='Password' && field.form.classList.contains('entry-form') && field.form.method==='post' && Boolean(field.form.elements.csrf.value);})()"),true,'Protected-link password prompt uses an accessible shared form');
  if(await evaluate("document.body.dataset.theme==='phurl-ng'")) await assertControlBoundary('#protected-link-password, .entry-form input[type=submit]','.entry-card');
  await themeScreenshot('protected-link-desktop');
  if(screenshotDir) {
    await call('Emulation.setDeviceMetricsOverride',{width:375,height:812,deviceScaleFactor:1,mobile:true});
    await waitFor("innerWidth===375");
    await themeScreenshot('protected-link-light-mobile');
    await evaluate("document.querySelector('#colour-mode-toggle').click()");
    await waitFor("document.documentElement.dataset.colourMode==='dark'");
    await themeScreenshot('protected-link-dark-mobile');
    await evaluate("document.querySelector('#colour-mode-toggle').click()");
    await waitFor("document.documentElement.dataset.colourMode==='light'");
    await call('Emulation.clearDeviceMetricsOverride');
  }
  await navigate('/browser-atomic-',"location.pathname==='/browser-atomic-' && document.querySelector('#expire-date')!==null");
  assert.equal(await evaluate("document.querySelector('#expire-date').value.startsWith('2099-06-01T12:30:45')"),true,'Client creation persisted expiry with protection');
  await call('Network.setCacheDisabled',{cacheDisabled:true});
  await call('Network.setBlockedURLs',{urls:['*phurl.*.js']});
  await navigate('/?no-js-fixture=1',"document.querySelector('#surlform') !== null && document.readyState==='complete'");
  assert.equal(await evaluate("document.querySelector('#alias-long').checked && document.querySelector('#alias-long').value==='default' && document.querySelector('#surlform').method==='post'"),true,'Configured random option is explicitly selected');
  await evaluate("(()=>{document.querySelector('#shorten-options').open=true;document.querySelector('#url').value='https://example.org/nojs-browser';document.querySelector('#alias-custom').checked=true;document.querySelector('#custom-alias').value='nojs-browser-fixture';document.querySelector('#button').click();})()");
  await waitFor("location.pathname==='/api/create.php' && document.querySelector('#server-short-link')!==null");
  assert.equal(await evaluate("document.querySelector('#server-short-link').href==='https://localhost:18443/nojs-browser-fixture' && document.querySelector('#server-qr-toggle').hidden && document.querySelector('#server-qr-image').hidden"),true,'Native POST works without theme JavaScript; unusable QR controls stay hidden');
  await navigate('/?no-js-protected=1',"location.pathname==='/' && document.querySelector('#surlform') !== null && document.readyState==='complete'");
  await evaluate("(()=>{document.querySelector('#shorten-options').open=true;document.querySelector('#url').value='https://example.org/nojs-protected';document.querySelector('#alias-custom').checked=true;document.querySelector('#custom-alias').value='nojs-protected';document.querySelector('#create-expiry').value='2099-06-01T12:30';document.querySelector('#create-password').value='ci-native-browser-protection';document.querySelector('#button').click();})()");
  await waitFor("location.pathname==='/api/create.php' && document.querySelector('#server-short-link')!==null");
  assert.equal(await evaluate("document.querySelector('#server-short-link').href==='https://localhost:18443/nojs-protected' && !document.body.textContent.includes('ci-native-browser-protection')"),true,'Native creation applies protection without echoing password');
  await navigate('/nojs-protected',"location.pathname==='/password.php' && document.body.textContent.includes('password protected')");
  await call('Network.setBlockedURLs',{urls:['http://*','https://example.org/*','https://example.net/*']});
  await navigate('/?server-qr-fixture=1',"location.pathname==='/' && document.querySelector('#surlform') !== null && document.readyState==='complete'");
  // Native form POST in a JavaScript-capable browser exercises the server
  // result independently from the progressive-enhancement JSON path.
  await evaluate("(()=>{const form=document.querySelector('#surlform');document.querySelector('#shorten-options').open=true;document.querySelector('#url').value='https://example.org/server-qr-fixture';document.querySelector('#alias-custom').click();document.querySelector('#custom-alias').value='server-qr-fixture';form.submit();})()");
  await waitFor("location.pathname==='/api/create.php' && document.querySelector('#server-qr-toggle')?.hidden===false");
  assert.equal(await evaluate("document.querySelector('#server-short-link').href==='https://localhost:18443/server-qr-fixture' && performance.getEntriesByType('resource').filter(x=>new URL(x.name).pathname.includes('/qrcode.')).length===0"),true,'Server result defers local QR asset too');
  await evaluate("document.querySelector('#server-qr-toggle').click()");
  await waitFor("!document.querySelector('#server-qr-image').hidden");
  const serverQrHash=await evaluate("(async()=>{const c=document.querySelector('#server-qr-image');const h=await crypto.subtle.digest('SHA-256',c.getContext('2d').getImageData(0,0,c.width,c.height).data);return Array.from(new Uint8Array(h),v=>v.toString(16).padStart(2,'0')).join('');})()");
  await navigate('/server-qr-fixture-',"location.pathname==='/server-qr-fixture-' && document.querySelector('#stats-qr-toggle')?.hidden===false");
  await evaluate("document.querySelector('#stats-qr-toggle').click()");
  await waitFor("!document.querySelector('#stats-qr-image').hidden");
  const serverStatsHash=await evaluate("(async()=>{const c=document.querySelector('#stats-qr-image');const h=await crypto.subtle.digest('SHA-256',c.getContext('2d').getImageData(0,0,c.width,c.height).data);return Array.from(new Uint8Array(h),v=>v.toString(16).padStart(2,'0')).join('');})()");
  assert.equal(serverQrHash,serverStatsHash,'Server and stats encode the same short URL');
  assert.deepEqual(errors,[]);
  originGuard.checkCoverage();
  assert.ok(![...deniedProxyTargets].some(target=>target==='example.org:443' || target.startsWith('https://example.org/')),'Synthetic manual redirect was not followed to the deny-only proxy');
  console.log('Real HTTPS browser: first-party-only resources, all three themes, empty/populated and public statistics, login, bookmarking, protected creation, search and deletion passed.');
} finally {
  ws?.close();
  // Chromium's profile can still be written while its child process is exiting.
  // Wait for termination before removing the directory, with a bounded fallback.
  const waitForExit = (child, timeoutMs) => {
    if (child.exitCode !== null || child.signalCode !== null) return Promise.resolve(true);
    return new Promise(resolve => {
      let timer;
      const finish = exited => {
        clearTimeout(timer);
        child.removeListener('exit', onExit);
        resolve(exited);
      };
      const onExit = () => finish(true);
      child.once('exit', onExit);
      timer = setTimeout(() => finish(false), timeoutMs);
    });
  };
  // The Linux runner launches Chromium in its own process group. Helpers can
  // survive the main process and keep writing the isolated profile, so stop the
  // entire group (not any other Chrome instance) before removing that profile.
  const signalBrowserGroup = signal => {
    if (!chrome?.pid) return;
    try {
      if (process.platform === 'win32') chrome.kill(signal);
      else process.kill(-chrome.pid, signal);
    } catch (error) {
      if (error.code !== 'ESRCH') throw error;
    }
  };
  try {
    signalBrowserGroup('SIGTERM');
    if (chrome?.pid && !await waitForExit(chrome, 5000)) {
      signalBrowserGroup('SIGKILL');
      if (!await waitForExit(chrome, 5000)) throw new Error('Chromium did not terminate after SIGKILL');
    }
    // Reap any helpers still in the test-only group even when the leader exited.
    signalBrowserGroup('SIGKILL');
  } finally {
    const closed = new Promise(resolve => proxy.close(resolve));
    proxy.closeAllConnections();
    const deniedClosed = new Promise(resolve => denyProxy.close(resolve));
    denyProxy.closeAllConnections();
    await Promise.all([closed,deniedClosed]);
    // Chromium's descendants can briefly release files after the main process.
    rmSync(dir,{force:true,recursive:true,maxRetries:10,retryDelay:200});
  }
}
