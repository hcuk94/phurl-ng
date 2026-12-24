'use strict';
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('surlform');
    const field = document.getElementById('url');
    for (const id of ['header', 'show-options', 'footer']) {
        const element = document.getElementById(id);
        if (element) element.style.opacity = '1';
    }
    const options = document.getElementById('shorten-options');
    const statsBox = document.getElementById('dynamicdiv');
    if (statsBox && statsBox.dataset.alias) {
        const totalText = document.getElementById('stats-total');
        const empty = document.getElementById('stats-empty');
        const regions = document.querySelector('#stats-regions tbody');
        let active = true;
        const refresh = async () => {
            if (!active || document.hidden || !totalText || !regions) return;
            try {
                const response = await fetch('/includes/dynstats.php?alias=' + encodeURIComponent(statsBox.dataset.alias), {credentials:'same-origin',headers:{Accept:'application/json'}});
                if (response.status === 404) {
                    active = false;
                    totalText.textContent = 'Unavailable';
                    regions.replaceChildren();
                    if (empty) empty.hidden = true;
                    return;
                }
                if (!response.ok) return;
                const data = await response.json();
                if (!Number.isSafeInteger(data.clicks) || data.clicks < 0 || !Array.isArray(data.regions) || data.regions.length > 5) return;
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
    if (copy) copy.addEventListener('click', async () => {
        if (!short) return;
        try { await navigator.clipboard.writeText(short); if (copyMessage) copyMessage.textContent = 'Copied.'; }
        catch (_) { field.select(); if (copyMessage) copyMessage.textContent = 'Select and copy the short URL above.'; }
    });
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
    field.addEventListener('input', () => { short = null; if (button) button.style.display = ''; if (stats) stats.style.display = 'none'; if (resultPanel) resultPanel.hidden = true; if (copyMessage) copyMessage.textContent = ''; });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button?.disabled || (short && field.value === short)) return;
        const mode = selectedMode();
        const alias = mode === 'custom' ? (aliasField?.value.trim() || '') : '';
        if (mode === 'custom' && !alias) { window.alert('Enter a custom alias.'); aliasField?.focus(); return; }
        const token = document.querySelector('meta[name="csrf-token"]').content;
        const original = field.value;
        const data = new URLSearchParams({url: original, a: alias, response: 'json', csrf: token, mode});
        if (expiryField?.value) data.set('expire_date', expiryField.value);
        if (passwordField?.value) {
            data.set('password', passwordField.value);
            passwordField.value = '';
        }
        if (button) button.disabled = true;
        try {
            const reply = await fetch('/api/create.php', {method: 'POST', body: data, redirect: 'error', credentials: 'same-origin'});
            const result = reply.headers.get('Content-Type')?.includes('application/json') ? await reply.json() : {};
            if (!reply.ok) {
                const settingsMessages = {'14':'Enter a valid future expiry in UTC.','15':'Link password must be 12–512 bytes.','16':'Sign in to set a link password or expiry.'};
                const messages = {'01':'Enter a web address.','02':'Enter a supported destination URL.','04':'You cannot shorten an address from this site.','05':'Choose a valid shortening option and alias.','06':'This alias is already reserved.','08':'Sign in to shorten a URL; anonymous creation may be disabled.','11':'Shortening limit reached. Please try again later.'};
                messages['12']='Destination unavailable under the site safety policy.';
                messages['13']='Link safety checks unavailable. Please try again later.';
                throw new Error(settingsMessages[result.error?.[0]] || messages[result.error?.[0]] || (reply.status===403 ? 'Request expired. Reload the page and try again.' : 'Unable to shorten URL. Please try again.'));
            }
            const parsed = new URL(result.url);
            if (parsed.origin !== window.location.origin) throw new Error('Invalid short URL.');
            short = parsed.href;
            field.value = short; field.select();
            if (resultPanel) {
                document.getElementById('result-original').textContent = original;
                document.getElementById('result-original-length').textContent = String([...original].length);
                const shortLink = document.getElementById('result-short'); shortLink.href = parsed.href; shortLink.textContent = short;
                document.getElementById('result-short-length').textContent = String(short.length);
                resultPanel.hidden = false;
            }
            if (button) button.style.display = 'none';
            if (stats) stats.style.display = 'inline';
        } catch (error) { window.alert(error.message); } finally { if (button) button.disabled = false; }
    });
});
