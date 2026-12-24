'use strict';
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('surlform');
    const field = document.getElementById('url');
    for (const id of ['header', 'show-options', 'footer']) {
        const element = document.getElementById(id);
        if (element) element.style.opacity = '1';
    }
    const toggle = document.getElementById('show-options');
    const options = document.getElementById('shorten-options');
    if (toggle && options) toggle.addEventListener('click', () => { options.hidden = !options.hidden; options.style.display = options.hidden ? 'none' : 'block'; toggle.setAttribute('aria-expanded', String(!options.hidden)); });
    const statsBox = document.getElementById('dynamicdiv');
    if (statsBox && statsBox.dataset.alias) {
        // Render only text from the same-origin stats response.
        const refresh = async () => {
            try {
                const response = await fetch('/includes/dynstats.php?alias=' + encodeURIComponent(statsBox.dataset.alias), {credentials:'same-origin'});
                if (response.ok) {
                    const documentFragment = new DOMParser().parseFromString(await response.text(), 'text/html');
                    statsBox.textContent = documentFragment.body.textContent;
                }
            } catch (_) { /* Temporary stats failure is non-fatal. */ }
        };
        refresh(); setInterval(refresh, 9000);
    }
    if (!form || !field) return;
    const stats = document.getElementById('hbutton');
    const button = document.getElementById('button');
    let short = null;
    const aliasField = document.getElementById('custom-alias');
    const selectedMode = () => document.querySelector('input[name="alias-type"]:checked')?.value || 'default';
    for (const radio of document.querySelectorAll('input[name="alias-type"]')) {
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
            if (fragment.get('phurl-custom') === '1' && aliasField && options && toggle) {
                options.hidden = false; options.style.display = 'block'; toggle.setAttribute('aria-expanded', 'true');
                const custom = document.getElementById('alias-custom');
                if (custom) { custom.checked = true; aliasField.disabled = false; aliasField.focus(); }
            } else field.focus();
        } catch (_) { window.alert('The bookmarklet did not contain a valid HTTP or HTTPS address.'); }
    }
    if (stats) stats.addEventListener('click', event => {
        event.preventDefault();
        if (short) window.location.assign(new URL(short).pathname + '-');
    });
    field.addEventListener('input', () => { short = null; if (button) button.style.display = ''; if (stats) stats.style.display = 'none'; });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button?.disabled || (short && field.value === short)) return;
        const mode = selectedMode();
        const alias = mode === 'custom' ? (aliasField?.value.trim() || '') : '';
        if (mode === 'custom' && !alias) { window.alert('Enter a custom alias.'); aliasField?.focus(); return; }
        const token = document.querySelector('meta[name="csrf-token"]').content;
        const data = new URLSearchParams({url: field.value, a: alias, response: 'json', csrf: token, mode});
        if (button) button.disabled = true;
        try {
            const reply = await fetch('/api/create.php', {method: 'POST', body: data, redirect: 'error', credentials: 'same-origin'});
            const result = reply.headers.get('Content-Type')?.includes('application/json') ? await reply.json() : {};
            if (!reply.ok) {
                const messages = {'01':'Enter a web address.','02':'Enter a valid HTTP or HTTPS URL.','04':'You cannot shorten an address from this site.','05':'Choose a valid shortening option and alias.','06':'This alias is already reserved.','08':'Sign in to shorten a URL; anonymous creation may be disabled.','11':'Shortening limit reached. Please try again later.'};
                throw new Error(messages[result.error?.[0]] || (reply.status===403 ? 'Request expired. Reload the page and try again.' : 'Unable to shorten URL. Please try again.'));
            }
            const parsed = new URL(result.url);
            if (parsed.origin !== window.location.origin) throw new Error('Invalid short URL.');
            short = parsed.href;
            field.value = short; field.select();
            if (button) button.style.display = 'none';
            if (stats) stats.style.display = 'inline';
        } catch (error) { window.alert(error.message); } finally { if (button) button.disabled = false; }
    });
});
