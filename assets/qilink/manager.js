/* QiLink — PWA de gestão: entrar com o email, aprovar dispositivos/apps, mudar o nome e revogar. */
(() => {
    'use strict';
    const $ = (s) => document.querySelector(s);
    const API = '/qilink/api';
    let token = localStorage.getItem('qilink.token');
    let email = localStorage.getItem('qilink.email') || '';
    let pending = null; // pedido de emparelhamento a confirmar

    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/qilink/sw.js', { scope: '/qilink' }).catch(() => {});

    async function api(path, body) {
        const res = await fetch(API + path, {
            method: body === undefined ? 'GET' : 'POST',
            headers: { 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const data = await res.json().catch(() => ({}));
        if (res.status === 401 && token) { signOut(); throw new Error(data.error || 'Signed out'); }
        if (!res.ok) throw new Error(data.error || res.statusText);
        return data;
    }

    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const show = (el, msg) => { el.hidden = !msg; el.textContent = msg || ''; };
    const ago = (ts) => {
        if (!ts) return 'never connected';
        const d = Date.now() / 1000 - ts;
        if (d < 3600) return `seen ${Math.max(1, Math.round(d / 60))} min ago`;
        if (d < 86400) return `seen ${Math.round(d / 3600)} h ago`;
        return 'seen ' + new Date(ts * 1000).toLocaleDateString();
    };

    function view() {
        $('#login').hidden = !!token;
        $('#app').hidden = !token;
        $('#logout').hidden = !token;
        $('#who').textContent = token ? email : '';
        if (token) { refresh(); checkHash(); }
    }

    function signOut() {
        token = null;
        relayLoaded = false;
        localStorage.removeItem('qilink.token');
        view();
    }

    /* --- Entrar --- */
    $('#login-email').addEventListener('submit', async (e) => {
        e.preventDefault();
        show($('#login-error'));
        email = $('#email').value.trim().toLowerCase();
        try {
            const r = await api('/login', { email });
            if (!r.sent && !r.dev_code) {
                show($('#login-error'), 'We could not send the email right now. Please try again later, or tell the site owner (the email service may not be set up).');
                return;
            }
            $('#code-to').textContent = email;
            $('#login-email').hidden = true;
            $('#login-code').hidden = false;
            if (r.dev_code) $('#code').value = r.dev_code; // servidor de desenvolvimento, sem email
            $('#code').focus();
        } catch (err) { show($('#login-error'), err.message); }
    });
    $('#login-code').addEventListener('submit', async (e) => {
        e.preventDefault();
        show($('#login-error'));
        try {
            const r = await api('/verify', { email, code: $('#code').value });
            token = r.token;
            localStorage.setItem('qilink.token', token);
            localStorage.setItem('qilink.email', email);
            $('#login-code').hidden = true;
            $('#login-email').hidden = false;
            $('#code').value = '';
            view();
        } catch (err) { show($('#login-error'), err.message); }
    });
    $('#login-back').addEventListener('click', (e) => {
        e.preventDefault();
        $('#login-code').hidden = true;
        $('#login-email').hidden = false;
    });
    $('#logout').addEventListener('click', async () => {
        await api('/logout', {}).catch(() => {});
        signOut();
    });

    /* --- Aprovar --- */
    async function lookup(code) {
        show($('#pair-error'));
        $('#pair-info').hidden = true;
        try {
            pending = await api('/pairing?code=' + encodeURIComponent(code));
            $('#pair-info').innerHTML = `<p><b>${esc(pending.app_name)}</b>${pending.origin ? ` on <b class="mono">${esc(pending.origin.replace(/^https?:\/\//, ''))}</b>` : ''} wants to join as <b>${esc(pending.name)}</b>.</p>
                <p class="hint">Key fingerprint <span class="mono">${esc(pending.fingerprint)}</span> · expires in ${Math.ceil(pending.expires_in / 60)} min.
                Approve only if you started this on one of your devices.</p>
                <label for="pair-name">Device name</label>
                <div class="row"><input id="pair-name" maxlength="60" value="${esc(pending.name)}">
                <button class="primary" id="pair-ok">Approve</button><button id="pair-no">Cancel</button></div>`;
            $('#pair-info').hidden = false;
            $('#pair-ok').onclick = approve;
            $('#pair-no').onclick = () => { pending = null; $('#pair-info').hidden = true; $('#pair-code').value = ''; };
        } catch (err) { show($('#pair-error'), err.message); }
    }
    async function approve() {
        try {
            await api('/approve', { code: pending.code, name: $('#pair-name').value.trim() });
            $('#pair-info').innerHTML = `<p class="ok">Approved. ${esc($('#pair-name').value)} is now connected to your account.</p>`;
            $('#pair-code').value = '';
            pending = null;
            refresh();
        } catch (err) { show($('#pair-error'), err.message); }
    }
    $('#pair-form').addEventListener('submit', (e) => { e.preventDefault(); lookup($('#pair-code').value); });
    function checkHash() {
        const m = location.hash.match(/approve=([A-Za-z0-9-]+)/);
        if (!m) return;
        history.replaceState(null, '', location.pathname);
        $('#pair-code').value = m[1].slice(0, 4) + '-' + m[1].slice(4);
        lookup(m[1]);
    }
    window.addEventListener('hashchange', () => token && checkHash());

    /* --- Dispositivos --- */
    async function refresh() {
        try {
            const r = await api('/me');
            email = r.email;
            fillRelay(r.relay);
            $('#who').textContent = email;
            const box = $('#devices');
            if (!r.devices.length) {
                box.innerHTML = '<p class="muted">No devices yet. Open a QiLink app (for example the <a href="/qilink/demo" target="_blank">demo</a>) and approve the code it shows.</p>';
                return;
            }
            const byApp = {};
            r.devices.forEach((d) => (byApp[d.app_name] ||= []).push(d));
            box.innerHTML = Object.entries(byApp).map(([app, list]) => `<p class="app-title">${esc(app)}</p><ul class="devices">`
                + list.map((d) => `<li data-id="${d.id}"><span class="dot${d.online ? ' on' : ''}" title="${d.online ? 'online' : 'offline'}"></span>
                    <span class="name"><b>${esc(d.name)}</b><span class="hint">${d.online ? 'online now' : ago(d.last_seen)}${d.origin ? ' · ' + esc(d.origin.replace(/^https?:\/\//, '')) : ''} · key ${esc(d.fingerprint)}</span></span>
                    <button class="small" data-act="rename">Rename</button><button class="small danger" data-act="revoke">Revoke</button></li>`).join('')
                + '</ul>').join('');
        } catch (err) { /* mostrado pelo login */ }
    }
    $('#devices').addEventListener('click', async (e) => {
        const btn = e.target.closest('button[data-act]');
        if (!btn) return;
        const li = btn.closest('li'), id = li.dataset.id, name = li.querySelector('b').textContent;
        if (btn.dataset.act === 'rename') {
            const n = prompt('New name', name);
            if (n && n.trim()) await api(`/devices/${id}/rename`, { name: n.trim() }).catch((err) => alert(err.message));
        } else if (confirm(`Revoke "${name}"? It will no longer reach your other devices.`)) {
            await api(`/devices/${id}/revoke`, {}).catch((err) => alert(err.message));
        }
        refresh();
    });
    /* --- Relay --- */
    let relayLoaded = false;
    function fillRelay(rel) {
        if (!rel || relayLoaded) return; // não apagar o que o utilizador está a escrever
        relayLoaded = true;
        document.querySelector(`input[name=relay][value=${rel.policy}]`).checked = true;
        $('#relay-site').textContent = rel.own_urls ? 'Using your own relay server.'
            : rel.site ? 'This service provides a relay.' : 'This service has no relay configured yet: without your own, connections without a direct route will fail.';
        $('#turn-urls').value = rel.own_urls;
        $('#turn-user').value = rel.own_user;
        $('#turn-pass').placeholder = rel.own_has_pass ? '•••••••• (saved; leave empty to keep)' : '';
        $('#own-relay').open = !!rel.own_urls;
    }
    $('#relay-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const msg = $('#relay-msg');
        try {
            await api('/settings', { relay: document.querySelector('input[name=relay]:checked')?.value || 'auto',
                turn_urls: $('#turn-urls').value, turn_user: $('#turn-user').value, turn_pass: $('#turn-pass').value });
            msg.className = 'ok';
            msg.textContent = 'Saved. Devices pick it up on their next connection.';
            $('#turn-pass').value = '';
            relayLoaded = false;
            refresh();
        } catch (err) { msg.className = 'error'; msg.textContent = err.message; }
        msg.hidden = false;
    });
    setInterval(() => token && !document.hidden && refresh(), 10000);

    $('#email').value = email;
    view();
})();
