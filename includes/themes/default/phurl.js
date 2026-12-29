'use strict';
document.addEventListener('DOMContentLoaded', () => {
    // A browser-local presentation preference, shared by all site themes.
    // The site stays usable when storage or JavaScript is unavailable.
    const colourToggle = document.getElementById('colour-mode-toggle');
    if (colourToggle) {
        const key = 'phurl-colour-mode';
        let dark = false;
        try { dark = localStorage.getItem(key) === 'dark'; } catch {}
        const applyColourMode = () => {
            document.documentElement.dataset.colourMode = dark ? 'dark' : 'light';
            colourToggle.setAttribute('aria-pressed', String(dark));
        };
        applyColourMode();
        colourToggle.hidden = false;
        colourToggle.addEventListener('click', () => {
            dark = !dark;
            applyColourMode();
            try { localStorage.setItem(key, dark ? 'dark' : 'light'); } catch {}
        });
    }
    const releaseNotice = document.getElementById('release-notice');
    const releaseForm = document.getElementById('release-check-form');
    const releaseStatus = document.getElementById('release-status');
    if (releaseNotice || releaseStatus) {
        let pending = false;
        let lastMessage = releaseStatus?.textContent ?? '';
        let lastState = releaseStatus?.classList.contains('release-available') ? 'available' : 'normal';
        const refresh = async manual => {
            if (pending) return;
            const token = document.querySelector('meta[name="csrf-token"]')?.content;
            if (!token) return;
            pending = true;
            const button = releaseForm?.querySelector('button');
            if (button) button.disabled = true;
            if (manual && releaseStatus) releaseStatus.textContent = 'Contacting GitHub…';
            const ctrl = new AbortController();
            const timeout = setTimeout(() => ctrl.abort(), 8000);
            try {
                const body = new URLSearchParams({csrf:token,form:'check_updates',release_json:'1',automatic:manual?'0':'1'});
                const response = await fetch('/admin/site.php',{method:'POST',body,credentials:'same-origin',redirect:'error',signal:ctrl.signal});
                if (!response.ok) throw new Error('release check failed');
                const result = await response.json();
                if (typeof result.message !== 'string' || typeof result.available !== 'boolean' || !['available','warning','normal'].includes(result.state)) throw new Error('invalid status');
                if (releaseStatus) {
                    lastMessage=result.message;
                    lastState=result.state;
                    releaseStatus.textContent=result.message;
                    releaseStatus.className='release-status release-'+result.state;
                }
                if (releaseNotice) {
                    releaseNotice.hidden=!result.available;
                    releaseNotice.className='release-status release-'+result.state;
                    document.getElementById('release-notice-link').textContent=result.message;
                }
            } catch {
                if (releaseStatus) {
                    const failure='Unable to refresh the release status. Please try again later.';
                    releaseStatus.textContent=lastState==='available' ? lastMessage+' '+failure : failure;
                    releaseStatus.className='release-status release-'+(lastState==='available' ? 'available' : 'warning');
                }
            } finally {
                clearTimeout(timeout);
                pending=false;
                if (button) button.disabled=false;
            }
        };
        releaseForm?.addEventListener('submit',event=>{event.preventDefault();refresh(true);});
        if ((releaseNotice ?? releaseStatus).dataset.releaseDue==='1') refresh(false);
        // Keep the status current while the admin area is open; shared DB cooldown
        // prevents every browser or refresh from generating an outbound request.
        setInterval(()=>refresh(false),300000);
    }
    const form = document.getElementById('surlform');
    const field = document.getElementById('url');
    const options = document.getElementById('shorten-options');
    // Copy only the already-rendered short URL. If the browser denies clipboard
    // access, select that same text for normal keyboard or mobile copying.
    const bindShortCopy = (button, input, message, currentValue) => {
        if (!button || !input || !message) return;
        button.hidden = false;
        button.addEventListener('click', async () => {
            const value = currentValue();
            if (!value) return;
            message.textContent = '';
            try {
                await navigator.clipboard.writeText(value);
                if (currentValue() === value) message.textContent = 'Copied.';
            } catch {
                if (currentValue() !== value || input.value !== value) return;
                input.focus();
                input.select();
                message.textContent = 'Short URL selected. Copy it using your device.';
            }
        });
    };
    // Local, content-addressed encoder. Load only after an explicit request;
    // neither the short URL nor the destination is included in the asset URL.
    let encoderPromise;
    const loadQrEncoder = () => {
        if (typeof globalThis.qrcode === 'function') return Promise.resolve(globalThis.qrcode);
        if (!encoderPromise) {
            encoderPromise = new Promise((resolve, reject) => {
                const path = document.querySelector('meta[name="phurl-qr-asset"]')?.content;
                if (!path || !/^\/includes\/themes\/default\/qrcode\.[a-f0-9]{64}\.js$/.test(path)) {
                    reject(new Error('QR encoder unavailable')); return;
                }
                const script = document.createElement('script');
                const timeout = setTimeout(() => { script.remove(); reject(new Error('QR encoder timed out')); }, 8000);
                script.addEventListener('load', () => {
                    clearTimeout(timeout);
                    if (typeof globalThis.qrcode === 'function') resolve(globalThis.qrcode);
                    else { script.remove(); reject(new Error('QR encoder unavailable')); }
                }, {once:true});
                script.addEventListener('error', () => {
                    clearTimeout(timeout); script.remove(); reject(new Error('QR encoder unavailable'));
                }, {once:true});
                script.src = path;
                document.head.append(script);
            }).catch(error => { encoderPromise = undefined; throw error; });
        }
        return encoderPromise;
    };
    const bindShortQr = (prefix, currentValue) => {
        const button = document.getElementById(prefix+'-qr-toggle');
        const canvas = document.getElementById(prefix+'-qr-image');
        const message = document.getElementById(prefix+'-qr-message');
        if (!button || !canvas || !message || !canvas.getContext('2d')) return () => {};
        let sequence = 0;
        const reset = () => {
            sequence++;
            canvas.hidden = true; canvas.width = canvas.height = 0;
            button.disabled = false;
            button.setAttribute('aria-expanded', 'false');
            button.textContent = 'Show QR code';
            message.textContent = '';
        };
        button.hidden = false;
        button.addEventListener('click', async () => {
            if (!canvas.hidden) { reset(); return; }
            const value = currentValue();
            if (!value) return;
            const request = ++sequence;
            button.disabled = true;
            message.textContent = 'Generating QR code…';
            try {
                const url = new URL(value);
                if (url.href.length > 512 || !['http:', 'https:'].includes(url.protocol) ||
                    url.username || url.password || url.search || url.hash) throw new Error('Invalid short URL');
                const encoder = await loadQrEncoder();
                if (request !== sequence || currentValue() !== value) return;
                const code = encoder(0,'M');
                code.addData(url.href,'Byte'); code.make();
                const modules = code.getModuleCount(), scale = 4, quiet = 4;
                if (!Number.isInteger(modules) || modules < 21 || modules > 177) throw new Error('Invalid QR size');
                canvas.width = canvas.height = (modules+2*quiet)*scale;
                const ctx = canvas.getContext('2d', {alpha:false});
                ctx.fillStyle = '#fff'; ctx.fillRect(0,0,canvas.width,canvas.height);
                ctx.fillStyle = '#000';
                for (let row=0; row<modules; row++) for (let col=0; col<modules; col++) {
                    if (code.isDark(row,col)) ctx.fillRect((col+quiet)*scale,(row+quiet)*scale,scale,scale);
                }
                canvas.hidden = false;
                button.setAttribute('aria-expanded','true');
                button.textContent = 'Hide QR code';
                message.textContent = 'QR code ready. Scan it to open the short URL.';
            } catch {
                if (request !== sequence || currentValue() !== value) return;
                canvas.hidden = true;
                message.textContent = 'Unable to generate a QR code. You can still copy the short URL.';
            } finally { if (request === sequence) button.disabled = false; }
        });
        return reset;
    };
    const serverShortLink = document.getElementById('server-short-link');
    bindShortQr('server', () => serverShortLink?.href);
    const statsCopyInput = document.getElementById('stats-copy-url');
    bindShortCopy(document.getElementById('stats-copy-short'), statsCopyInput,
        document.getElementById('stats-copy-message'), () => statsCopyInput?.value);
    bindShortQr('stats', () => statsCopyInput?.value);
    const statsBox = document.getElementById('dynamicdiv');
    if (statsBox && statsBox.dataset.alias) {
        const totalText = document.getElementById('stats-total');
        const empty = document.getElementById('stats-empty');
        const regions = document.querySelector('#stats-regions tbody');
        const mapPanel = document.getElementById('stats-map-panel');
        const piePanel = document.getElementById('stats-pie-panel');
        const renderGeography = data => {
            const counts = new Map();
            if (!Array.isArray(data.countries) || data.countries.length > 676 || !['all','listed'].includes(data.countryScope)) return;
            for (const item of data.countries) {
                if (!item || typeof item.code !== 'string' || !/^[A-Z]{2}$/.test(item.code) || !Number.isSafeInteger(item.clicks) || item.clicks < 0 || item.clicks > data.clicks || counts.has(item.code)) return;
                counts.set(item.code,item.clicks);
            }
            const shapes = Array.from(document.querySelectorAll('#stats-world-map [data-country]'));
            const max = Math.max(0,...shapes.map(shape=>counts.get(shape.dataset.country)||0));
            for (const shape of shapes) {
                const clicks=counts.get(shape.dataset.country)||0;
                const level=max>0&&clicks>0?Math.min(5,Math.max(1,Math.ceil(clicks/max*5))):0;
                shape.setAttribute('class','stats-map-shape stats-map-'+level);
                const title=shape.querySelector('title');
                if (title) title.textContent=shape.dataset.name+': '+clicks+' clicks';
            }
            const mapEmpty=document.getElementById('stats-map-empty');
            if (mapEmpty) mapEmpty.hidden=max>0;
            const scope=document.getElementById('stats-map-scope');
            if (scope) scope.textContent=data.countryScope==='all'?'(all recorded countries)':'(top listed countries)';
            const details=document.getElementById('stats-country-details');
            if (details) details.hidden=data.countryScope!=='all';
            const allCountries=document.getElementById('stats-countries');
            if (allCountries && data.countryScope!=='all') allCountries.replaceChildren();
            if (allCountries && data.countryScope==='all') {
                const rows=[];
                for (const [code,clicks] of counts) {
                    const tr=document.createElement('tr'), th=document.createElement('th'), td=document.createElement('td');
                    th.scope='row'; th.textContent=code; td.textContent=String(clicks); tr.append(th,td); rows.push(tr);
                }
                if (!rows.length) { const tr=document.createElement('tr'), td=document.createElement('td'); td.colSpan=2; td.textContent='No country data yet.'; tr.append(td); rows.push(tr); }
                allCountries.replaceChildren(...rows);
            }
            const pie=document.getElementById('stats-pie'), legend=document.getElementById('stats-pie-legend');
            if (!pie || !legend) return;
            pie.querySelectorAll('.stats-pie-slice').forEach(el=>el.remove());
            const segments=[];let remaining=data.clicks,offset=0;
            for (const region of data.regions) {
                const clicks=Math.min(remaining,region.clicks);
                if (clicks>0) { segments.push({country:region.country,clicks}); remaining-=clicks; }
            }
            if (remaining>0) segments.push({country:'Other regions',clicks:remaining});
            const items=[];
            for (const [i,segment] of segments.entries()) {
                const size=100*segment.clicks/Math.max(1,data.clicks);
                const circle=document.createElementNS('http://www.w3.org/2000/svg','circle');
                for (const [key,value] of Object.entries({class:'stats-pie-slice stats-pie-'+i,cx:60,cy:60,r:42,pathLength:100,'stroke-dasharray':size.toFixed(6)+' '+Math.max(0,100-size).toFixed(6),'stroke-dashoffset':(-offset).toFixed(6),transform:'rotate(-90 60 60)'})) circle.setAttribute(key,String(value));
                const title=document.createElementNS('http://www.w3.org/2000/svg','title');
                title.textContent=segment.country+': '+segment.clicks+' clicks'; circle.append(title); pie.append(circle);
                const li=document.createElement('li'), key=document.createElement('i');
                key.className='stats-pie-key stats-pie-'+i; li.append(key,document.createTextNode(' '+title.textContent)); items.push(li);
                offset+=size;
            }
            legend.replaceChildren(...items);
            const pieEmpty=document.getElementById('stats-pie-empty');
            if (pieEmpty) pieEmpty.hidden=segments.length>0;
        };
        let active = true;
        const refresh = async () => {
            if (!active || document.hidden || !totalText) return;
            try {
                const response = await fetch('/includes/dynstats.php?alias=' + encodeURIComponent(statsBox.dataset.alias), {credentials:'same-origin',headers:{Accept:'application/json'}});
                if (response.status === 404) {
                    active = false;
                    totalText.textContent = 'Unavailable';
                    if (regions) regions.replaceChildren();
                    if (mapPanel) { mapPanel.hidden=true; mapPanel.replaceChildren(); }
                    if (piePanel) { piePanel.hidden=true; piePanel.replaceChildren(); }
                    if (empty) empty.hidden = true;
                    return;
                }
                if (!response.ok) return;
                const data = await response.json();
                if (!Number.isSafeInteger(data.clicks) || data.clicks < 0 || !Array.isArray(data.regions) || data.regions.length > 5) return;
                if (!regions) {
                    totalText.textContent = String(data.clicks);
                    if (empty) empty.hidden = data.clicks > 0;
                    return;
                }
                const rows = [];
                for (const region of data.regions) {
                    if (typeof region.country !== 'string' || !Number.isSafeInteger(region.clicks) || region.clicks < 0) return;
                    const tr = document.createElement('tr');
                    const label = document.createElement('th');
                    label.scope = 'row'; label.textContent = region.country;
                    const count = document.createElement('td'); count.textContent = String(region.clicks);
                    const share = document.createElement('td'); const bar = document.createElement('progress');
                    bar.max = Math.max(1,data.clicks); bar.value = Math.min(region.clicks,bar.max);
                    bar.setAttribute('aria-label', region.country + ' share');
                    share.append(bar); tr.append(label,count,share); rows.push(tr);
                }
                if (!rows.length) {
                    const tr = document.createElement('tr'), td = document.createElement('td');
                    td.colSpan = 3; td.textContent = 'No regional data yet.'; tr.append(td); rows.push(tr);
                }
                totalText.textContent = String(data.clicks);
                if (empty) empty.hidden = data.clicks > 0;
                regions.replaceChildren(...rows);
                renderGeography(data);
            } catch (_) { /* Keep the last valid server-rendered statistics. */ }
        };
        refresh(); setInterval(refresh, 9000);
    }
    if (!form || !field) return;
    const stats = document.getElementById('hbutton');
    const button = document.getElementById('button');
    let short = null;
    const resultPanel = document.getElementById('shorten-result');
    const copy = document.getElementById('copy-short');
    const copyMessage = document.getElementById('copy-message');
    bindShortCopy(copy, field, copyMessage, () => short);
    const resetResultQr = bindShortQr('result', () => short);
    const aliasField = document.getElementById('custom-alias');
    const expiryField = document.getElementById('create-expiry');
    const passwordField = document.getElementById('create-password');
    const selectedMode = () => document.querySelector('input[name="mode"]:checked')?.value || 'default';
    if (aliasField) aliasField.disabled = selectedMode() !== 'custom';
    for (const radio of document.querySelectorAll('input[name="mode"]')) {
        radio.addEventListener('change', () => {
            if (aliasField) {
                aliasField.disabled = selectedMode() !== 'custom';
                if (!aliasField.disabled) aliasField.focus();
            }
        });
    }
    // Historical bookmarklets now pass a fragment, not a state-changing GET.
    // Remove it promptly; only a deliberate form submission creates the link.
    const fragment = new URLSearchParams(window.location.hash.slice(1));
    const toShorten = fragment.get('phurl-url');
    if (toShorten !== null) {
        history.replaceState(null, '', window.location.pathname + window.location.search);
        try {
            const url = new URL(toShorten);
            if (toShorten.length > 4096 || !['http:', 'https:'].includes(url.protocol) || url.username || url.password) throw new Error('Invalid URL');
            field.value = toShorten;
            if (fragment.get('phurl-custom') === '1' && aliasField && options) {
                options.open = true;
                const custom = document.getElementById('alias-custom');
                if (custom) { custom.checked = true; aliasField.disabled = false; aliasField.focus(); }
            } else field.focus();
        } catch (_) { window.alert('The bookmarklet did not contain a valid HTTP or HTTPS address.'); }
    }
    if (stats) stats.addEventListener('click', event => {
        event.preventDefault();
        if (short) window.location.assign(new URL(short).pathname + '-');
    });
    field.addEventListener('input', () => { resetResultQr(); short = null; if (button) button.hidden = false; if (stats) stats.hidden = true; if (resultPanel) resultPanel.hidden = true; if (copyMessage) copyMessage.textContent = ''; });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button?.disabled || (short && field.value === short)) return;
        const mode = selectedMode();
        const alias = mode === 'custom' ? (aliasField?.value.trim() || '') : '';
        if (mode === 'custom' && !alias) { window.alert('Enter a custom alias.'); aliasField?.focus(); return; }
        const token = document.querySelector('meta[name="csrf-token"]').content;
        const original = field.value;
        const data = new URLSearchParams({url: original, a: alias, response: 'browser-json', csrf: token, mode});
        if (expiryField?.value) data.set('expire_date', expiryField.value);
        if (passwordField?.value) data.set('password', passwordField.value);
        // Preserve protection if the request fails or its outcome is uncertain.
        // Do not let edits race the submitted password while a request is pending.
        if (passwordField) passwordField.disabled = true;
        if (expiryField) expiryField.disabled = true;
        if (button) button.disabled = true;
        try {
            const reply = await fetch('/api/create.php', {method: 'POST', body: data, redirect: 'error', credentials: 'same-origin'});
            const result = reply.headers.get('Content-Type')?.includes('application/json') ? await reply.json() : {};
            if (!reply.ok) {
                const settingsMessages = {'14':'Enter a valid future expiry in UTC.','15':'Link password must be 12–512 bytes.','16':'Sign in to set a link password or expiry.'};
                const messages = {'01':'Enter a web address.','02':'Enter a supported destination URL.','04':'You cannot shorten an address from this site.','05':'Choose a valid shortening option and alias.','06':'This alias is already reserved.','08':'Sign in to shorten a URL; anonymous creation may be disabled.','11':'Shortening limit reached. Please try again later.'};
                messages['12']='Destination unavailable under the site safety policy.';
                messages['13']='Link safety checks unavailable. Please try again later.';
                messages['17']='Unable to allocate a short URL at the moment. Please try again later.';
                // An older server may use 06 for this operational failure.
                if (reply.status===503 && result.error?.[0]==='06') throw new Error(messages['17']);
                throw new Error(settingsMessages[result.error?.[0]] || messages[result.error?.[0]] || (reply.status===403 ? 'Request expired. Reload the page and try again.' : 'Unable to shorten URL. Please try again.'));
            }
            const parsed = new URL(result.url);
            if (parsed.origin !== window.location.origin || typeof result.destination !== 'string' || result.destination.length === 0) throw new Error('Invalid shortening response.');
            if (passwordField) passwordField.value = '';
            resetResultQr();
            short = parsed.href;
            field.value = short; field.select();
            if (resultPanel) {
                document.getElementById('result-original').textContent = result.destination;
                document.getElementById('result-original-length').textContent = String([...result.destination].length);
                const shortLink = document.getElementById('result-short'); shortLink.href = parsed.href; shortLink.textContent = short;
                document.getElementById('result-short-length').textContent = String([...short].length);
                resultPanel.hidden = false;
            }
            if (button) button.hidden = true;
            if (stats) stats.hidden = false;
        } catch (error) { window.alert(error.message); } finally {
            if (passwordField) passwordField.disabled = false;
            if (expiryField) expiryField.disabled = false;
            if (button) button.disabled = false;
        }
    });
});
