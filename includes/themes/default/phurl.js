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
    if (toggle && options) toggle.addEventListener('click', () => { options.hidden = !options.hidden; options.style.display = options.hidden ? 'none' : 'block'; });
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
    if (stats) stats.addEventListener('click', event => {
        event.preventDefault();
        if (short) window.location.assign(new URL(short).pathname + '-');
    });
    field.addEventListener('input', () => { short = null; if (button) button.style.display = ''; if (stats) stats.style.display = 'none'; });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const alias = document.getElementById('custom-alias')?.value || '';
        const token = document.querySelector('meta[name="csrf-token"]').content;
        const data = new URLSearchParams({url: field.value, a: alias, response: 'json', csrf: token});
        try {
            const reply = await fetch('/api/create.php', {method: 'POST', body: data, redirect: 'error', credentials: 'same-origin'});
            const result = await reply.json();
            if (!reply.ok) throw new Error('Unable to shorten URL (' + (result.error || []).join(', ') + ').');
            const parsed = new URL(result.url);
            if (parsed.origin !== window.location.origin) throw new Error('Invalid short URL.');
            short = parsed.href;
            field.value = short; field.select();
            if (button) button.style.display = 'none';
            if (stats) stats.style.display = 'inline';
        } catch (error) { window.alert(error.message); }
    });
});
