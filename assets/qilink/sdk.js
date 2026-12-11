/*
 * QiLink SDK — ligações diretas (peer-to-peer) entre dispositivos e apps, sem servidor de dados.
 *
 *   const qi = await QiLink.init({ appId: 'my-app', name: 'Laptop' });
 *   qi.on('pairing', ({ code, url }) => …);      // primeira vez: o utilizador aprova este dispositivo na PWA QiLink
 *   qi.on('peers', (peers) => …);                // os seus outros dispositivos nesta app (online/offline)
 *   qi.on('connection', (conn) => …);            // outro dispositivo ligou-se a este
 *   const conn = await qi.connect(peerId);        // ligação direta e cifrada (WebRTC)
 *   conn.on('message', (data) => …); conn.send({ hello: 'world' });
 *
 * O servidor QiLink só guarda a chave pública deste dispositivo e passa as mensagens curtas de sinalização
 * (assinadas com a chave privada, que nunca sai do dispositivo). Os dados vão de dispositivo para dispositivo.
 */
(function (global) {
    'use strict';

    const SCRIPT = document.currentScript && document.currentScript.src;
    const DEFAULT_SERVER = SCRIPT ? new URL('.', SCRIPT).href.replace(/\/$/, '') : location.origin + '/qilink';

    /* ---------- Pequenos utilitários ---------- */

    class Emitter {
        constructor() { this._h = {}; }
        on(ev, fn) { (this._h[ev] ||= new Set()).add(fn); return () => this.off(ev, fn); }
        off(ev, fn) { this._h[ev]?.delete(fn); }
        emit(ev, ...a) { for (const fn of [...(this._h[ev] || [])]) { try { fn(...a); } catch (e) { console.error(e); } } }
    }

    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
    const b64url = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const unb64url = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - s.length % 4) % 4)), (c) => c.charCodeAt(0));
    const enc = new TextEncoder();
    const ECDSA = { name: 'ECDSA', namedCurve: 'P-256' };
    const SIGN = { name: 'ECDSA', hash: 'SHA-256' };
    const FILE_CHUNK = 64 * 1024;          // tamanho de cada parte enviada
    const FILE_HASH_MAX = 256 * 1024 * 1024; // verificar SHA-256 até 256 MB
    const FILE_MAX = 2 * 1024 * 1024 * 1024; // o recetor guarda o ficheiro em memória até ao fim: máximo 2 GB

    /** Guarda o estado (incluindo a chave privada, não exportável) no IndexedDB deste browser. */
    const store = {
        db: null,
        async open() {
            if (this.db) return this.db;
            this.db = await new Promise((res, rej) => {
                const r = indexedDB.open('qilink', 1);
                r.onupgradeneeded = () => r.result.createObjectStore('state');
                r.onsuccess = () => res(r.result);
                r.onerror = () => rej(r.error);
            });
            return this.db;
        },
        async get(k) {
            const db = await this.open();
            return new Promise((res, rej) => { const r = db.transaction('state').objectStore('state').get(k); r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
        },
        async set(k, v) {
            const db = await this.open();
            return new Promise((res, rej) => { const t = db.transaction('state', 'readwrite'); t.objectStore('state').put(v, k); t.oncomplete = () => res(); t.onerror = () => rej(t.error); });
        },
        async del(k) {
            const db = await this.open();
            return new Promise((res) => { const t = db.transaction('state', 'readwrite'); t.objectStore('state').delete(k); t.oncomplete = () => res(); });
        },
    };

    function defaultName() {
        const ua = navigator.userAgent;
        const os = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Windows/.test(ua) ? 'Windows' : /Mac OS/.test(ua) ? 'Mac' : /Linux/.test(ua) ? 'Linux' : 'device';
        const br = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : 'Browser';
        return `${br} on ${os}`;
    }

    /* ---------- Ligação direta a outro dispositivo ---------- */

    class Connection extends Emitter {
        constructor(qi, peer, polite, ice) {
            super();
            this.qi = qi;
            this.peer = peer;            // { id, name, … }
            this.polite = polite;        // em caso de colisão de ofertas, o "educado" cede
            this.state = 'connecting';
            this.makingOffer = false;
            this.ice = ice; // { servers, relayAvailable, … } vindo do servidor no momento da ligação
            this.pc = new RTCPeerConnection({ iceServers: ice.servers, iceTransportPolicy: qi.relay === 'always' ? 'relay' : 'all' });
            // Candidatos de rede (endereços por onde este dispositivo pode ser contactado). Só saem DEPOIS da oferta/resposta:
            // se chegassem antes, o outro lado ainda não conhecia a ligação e deitava-os fora.
            this.descSent = false;
            this.iceOut = [];
            this.found = { local: {}, remote: {} }; // tipos de candidatos (host, srflx, relay), para diagnóstico
            this.pc.onicecandidate = (e) => {
                if (!e.candidate) return;
                const t = e.candidate.type || (/ typ (\w+)/.exec(e.candidate.candidate) || [])[1] || '?';
                this.found.local[t] = (this.found.local[t] || 0) + 1;
                const msg = { type: 'ice', candidate: e.candidate.toJSON() };
                this.descSent ? qi._signal(peer.id, msg).catch(() => {}) : this.iceOut.push(msg);
            };
            this.pc.oniceconnectionstatechange = () => this.emit('state', this.pc.iceConnectionState);
            this.pc.onconnectionstatechange = () => {
                const s = this.pc.connectionState;
                if (s === 'failed' || s === 'closed') this._closed(s === 'failed' ? `Could not connect: no direct route between the two networks (this device: ${this.summary('local')}; other: ${this.summary('remote')}). ` + this._relayHint() : null);
            };
            this.pc.ondatachannel = (e) => (e.channel.label.startsWith('qilink-file:') ? this._receiveFile(e.channel) : this._channel(e.channel));
        }

        async _start() {
            this._channel(this.pc.createDataChannel('qilink', { ordered: true }));
            await this._offer();
        }

        async _offer() {
            this.makingOffer = true;
            try {
                await this.pc.setLocalDescription();
                await this.qi._signal(this.peer.id, await this.qi._signed('offer', this.pc.localDescription));
                await this._flushIce();
            } finally {
                this.makingOffer = false;
            }
        }

        _channel(ch) {
            this.channel = ch;
            ch.binaryType = 'arraybuffer';
            ch.onopen = () => { this.state = 'open'; this.emit('open'); };
            ch.onclose = () => this._closed();
            ch.onmessage = (e) => {
                let d = e.data;
                if (typeof d === 'string' && d.startsWith('{"$j":')) { try { d = JSON.parse(d).$j; } catch (_) { /* texto normal */ } }
                this.emit('message', d);
            };
        }

        async _handle(msg) {
            const pc = this.pc;
            if (msg.type === 'offer' || msg.type === 'answer') {
                if (!(await this.qi._verify(this.peer, msg))) {
                    console.warn('QiLink: signature check failed, message ignored');
                    return;
                }
                const collision = msg.type === 'offer' && (this.makingOffer || pc.signalingState !== 'stable');
                if (collision && !this.polite) return;
                await pc.setRemoteDescription({ type: msg.type, sdp: msg.sdp });
                if (msg.type === 'offer') {
                    await pc.setLocalDescription();
                    await this.qi._signal(this.peer.id, await this.qi._signed('answer', pc.localDescription));
                    await this._flushIce();
                }
                for (const c of this._pending || []) await pc.addIceCandidate(c).catch(() => {});
                this._pending = null;
            } else if (msg.type === 'ice') {
                const t = (/ typ (\w+)/.exec(msg.candidate?.candidate || '') || [])[1] || '?';
                this.found.remote[t] = (this.found.remote[t] || 0) + 1;
                if (!pc.remoteDescription) (this._pending ||= []).push(msg.candidate);
                else await pc.addIceCandidate(msg.candidate).catch(() => {});
            } else if (msg.type === 'bye') {
                this._closed();
            }
        }

        _relayHint() {
            if (this.qi.relay === 'never') return 'The relay is turned off in this app.';
            if (this.ice.policy === 'never') return 'The relay is turned off in your QiLink settings.';
            if (!this.ice.relayAvailable) return 'No relay server is configured, so networks without a direct route cannot connect.';
            return 'Even the relay could not be reached.';
        }

        async _flushIce() {
            this.descSent = true;
            const out = this.iceOut.splice(0);
            for (const m of out) await this.qi._signal(this.peer.id, m).catch(() => {});
        }

        /** Resumo dos candidatos encontrados, ex.: "host ×2, srflx ×1" (srflx = endereço público via STUN). */
        summary(side) {
            const e = Object.entries(this.found[side]);
            return e.length ? e.map(([t, n]) => `${t} ×${n}`).join(', ') : 'none';
        }

        /* ---------- Ficheiros: cada ficheiro vai num canal de dados próprio, em partes de 64 KB ---------- */

        /**
         * Envia um ficheiro (File/Blob) diretamente ao outro dispositivo. Nada passa pelo servidor.
         * Resolve com { name, size, verified } quando o outro lado confirma que recebeu tudo.
         * Eventos: 'progress' { id, name, size, done, direction: 'send' }.
         */
        async sendFile(file, name = file.name || 'file') {
            if (this.state !== 'open') throw new Error('Connection is not open');
            const id = b64url(crypto.getRandomValues(new Uint8Array(9)));
            const ch = this.pc.createDataChannel('qilink-file:' + id, { ordered: true });
            ch.binaryType = 'arraybuffer';
            ch.bufferedAmountLowThreshold = 1 << 20;
            await new Promise((res, rej) => {
                const t = setTimeout(() => rej(new Error('The other device did not open the file channel')), 15000);
                ch.onopen = () => { clearTimeout(t); res(); };
                ch.onerror = (e) => { clearTimeout(t); rej(e.error || new Error('File channel error')); };
            });
            const ack = new Promise((res, rej) => {
                ch.onmessage = (e) => { try { const m = JSON.parse(e.data); m.ok ? res(m) : rej(new Error(m.error || 'Transfer refused')); } catch (_) { /* ignora */ } };
                ch.onclose = () => rej(new Error('Transfer interrupted'));
            });
            // Impressão digital SHA-256 (até 256 MB; acima disso a ligação já garante a integridade das partes).
            const hash = file.size <= FILE_HASH_MAX ? b64url(await crypto.subtle.digest('SHA-256', await file.arrayBuffer())) : null;
            ch.send(JSON.stringify({ name, size: file.size, type: file.type || 'application/octet-stream', hash }));
            let done = 0;
            const meta = { id, name, size: file.size, direction: 'send' };
            this.emit('progress', { ...meta, done });
            while (done < file.size) {
                if (ch.readyState !== 'open') throw new Error('Transfer interrupted');
                if (ch.bufferedAmount > 4 * FILE_CHUNK * 16) await new Promise((r) => { ch.onbufferedamountlow = () => { ch.onbufferedamountlow = null; r(); }; });
                const buf = await file.slice(done, done + FILE_CHUNK).arrayBuffer();
                ch.send(buf);
                done += buf.byteLength;
                this.emit('progress', { ...meta, done });
            }
            ch.send(JSON.stringify({ end: true }));
            const res = await ack;
            ch.onclose = null;
            ch.close();
            return { name, size: file.size, verified: !!res.verified };
        }

        /** Recebe um ficheiro: emite 'file' { name, size, type, blob, verified, peer } quando chega completo. */
        _receiveFile(ch) {
            ch.binaryType = 'arraybuffer';
            const id = ch.label.slice('qilink-file:'.length);
            let meta = null, done = 0;
            const parts = [];
            ch.onmessage = async (e) => {
                if (typeof e.data === 'string') {
                    const m = JSON.parse(e.data);
                    if (!meta) {
                        meta = m;
                        if (!(meta.size >= 0) || meta.size > FILE_MAX) {
                            ch.send(JSON.stringify({ ok: false, error: 'File too large' }));
                            ch.close();
                            return;
                        }
                        this.emit('progress', { id, name: meta.name, size: meta.size, done: 0, direction: 'receive' });
                        return;
                    }
                    if (m.end) {
                        const blob = new Blob(parts, { type: meta.type });
                        parts.length = 0;
                        let verified = false;
                        if (blob.size !== meta.size) {
                            ch.send(JSON.stringify({ ok: false, error: 'Size mismatch' }));
                            return;
                        }
                        if (meta.hash) {
                            verified = b64url(await crypto.subtle.digest('SHA-256', await blob.arrayBuffer())) === meta.hash;
                            if (!verified) {
                                ch.send(JSON.stringify({ ok: false, error: 'Checksum mismatch' }));
                                return;
                            }
                        }
                        ch.send(JSON.stringify({ ok: true, verified }));
                        this.emit('file', { id, name: String(meta.name || 'file').slice(0, 200), size: blob.size, type: meta.type, blob, verified, peer: this.peer });
                    }
                    return;
                }
                if (!meta) return;
                parts.push(e.data);
                done += e.data.byteLength;
                this.emit('progress', { id, name: meta.name, size: meta.size, done, direction: 'receive' });
            };
        }

        /** Envia texto, ArrayBuffer/Blob ou qualquer objeto (convertido em JSON). */
        send(data) {
            if (this.state !== 'open') throw new Error('Connection is not open');
            if (typeof data === 'string' || data instanceof ArrayBuffer || ArrayBuffer.isView(data) || data instanceof Blob) this.channel.send(data);
            else this.channel.send(JSON.stringify({ $j: data }));
        }

        /** Por onde passam os dados: 'host' (mesma rede), 'srflx'/'prflx' (direto pela internet) ou 'relay'. */
        async route() {
            const stats = await this.pc.getStats();
            let pair = null;
            stats.forEach((s) => { if (s.type === 'transport' && s.selectedCandidatePairId) pair = stats.get(s.selectedCandidatePairId); });
            if (!pair) stats.forEach((s) => { if (s.type === 'candidate-pair' && s.nominated && s.state === 'succeeded') pair = s; });
            if (!pair) return null;
            const local = stats.get(pair.localCandidateId), remote = stats.get(pair.remoteCandidateId);
            return { local: local?.candidateType, remote: remote?.candidateType, protocol: local?.protocol, rtt: pair.currentRoundTripTime };
        }

        close() {
            if (this.state === 'closed') return;
            this.qi._signal(this.peer.id, { type: 'bye' }).catch(() => {});
            this._closed();
        }

        _closed(reason) {
            if (this.state === 'closed') return;
            this.state = 'closed';
            try { this.pc.close(); } catch (_) { /* já fechada */ }
            this.qi._conns.delete(this.peer.id);
            this.emit('close', reason || null);
        }
    }

    /* ---------- Cliente ---------- */

    class QiLink extends Emitter {
        static async init(opts) {
            const qi = new QiLink(opts);
            await qi._boot();
            return qi;
        }

        /**
         * relay: 'auto' (direto primeiro, relay TURN só se não houver caminho), 'never' (nunca usar relay)
         * ou 'always' (sempre pelo relay: esconde o IP de cada dispositivo do outro).
         */
        constructor({ appId, name, server, profile = '', relay = 'auto' } = {}) {
            super();
            if (!appId) throw new Error('QiLink.init: appId is required');
            this.appId = appId;
            this.server = (server || DEFAULT_SERVER).replace(/\/$/, '');
            this.key = `${this.server}|${appId}|${profile}`;
            this.name = name || defaultName();
            this.relay = ['never', 'always'].includes(relay) ? relay : 'auto';
            this.peers = [];
            this.me = null;
            this.status = 'starting';
            this._conns = new Map();
            this._stopped = false;
        }

        async _api(path, body, auth = true) {
            const headers = { 'Content-Type': 'application/json' };
            if (auth && this.state?.token) headers.Authorization = 'Bearer ' + this.state.token;
            const res = await fetch(this.server + '/api' + path, {
                method: body === undefined ? 'GET' : 'POST', headers, body: body === undefined ? undefined : JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                const err = new Error(data.error || res.statusText);
                err.status = res.status;
                throw err;
            }
            return data;
        }

        async _boot() {
            this.state = (await store.get(this.key)) || {};
            if (!this.state.keys) {
                this.state.keys = await crypto.subtle.generateKey(ECDSA, false, ['sign', 'verify']);
                await store.set(this.key, this.state);
            }
            const cfg = await this._api('/config', undefined, false);
            this.iceServers = cfg.ice_servers;
            this.managerUrl = cfg.manager;
            this._loop();
        }

        _setStatus(s) {
            if (this.status === s) return;
            this.status = s;
            this.emit('status', s);
        }

        /** Primeira vez: pede emparelhamento e espera que o utilizador o aprove na PWA QiLink. */
        async _pair() {
            const jwk = await crypto.subtle.exportKey('jwk', this.state.keys.publicKey);
            const p = await this._api('/pair', { app_id: this.appId, name: this.name, public_key: { kty: jwk.kty, crv: jwk.crv, x: jwk.x, y: jwk.y } }, false);
            this._setStatus('pairing');
            this.pairing = { code: p.code, url: p.approve_url, expiresIn: p.expires_in };
            this.emit('pairing', this.pairing);
            const until = Date.now() + p.expires_in * 1000;
            while (!this._stopped && Date.now() < until) {
                await sleep(2000);
                const r = await this._api('/pair/poll', { pairing: p.pairing, secret: p.secret }, false).catch(() => ({ status: 'pending' }));
                if (r.status === 'approved') {
                    Object.assign(this.state, { device: r.device, token: r.token });
                    await store.set(this.key, this.state);
                    this.pairing = null;
                    return true;
                }
                if (r.status === 'expired') break;
            }
            return false;
        }

        /** Token expirado: prova que tem a chave privada assinando um desafio. */
        async _reauth() {
            const { nonce } = await this._api('/auth/challenge', { device: this.state.device }, false);
            const sig = await crypto.subtle.sign(SIGN, this.state.keys.privateKey, enc.encode('qilink-auth:' + nonce));
            const { token } = await this._api('/auth/token', { device: this.state.device, nonce, signature: b64url(sig) }, false);
            this.state.token = token;
            await store.set(this.key, this.state);
        }

        async _authed(fn) {
            try {
                return await fn();
            } catch (e) {
                if (e.status === 401 && this.state.device) {
                    // Token expirado ou apagado: renova com a chave. Se o dispositivo foi revogado, a renovação dá 403.
                    try { await this._reauth(); } catch (e2) { if (e2.status === 403) await this._revoked(); throw e2; }
                    return fn();
                }
                if (e.status === 403) await this._revoked();
                throw e;
            }
        }

        async _revoked() {
            for (const c of this._conns.values()) c._closed('This device was revoked.');
            delete this.state.device;
            delete this.state.token;
            await store.set(this.key, this.state);
            this._setStatus('revoked');
            this.emit('revoked');
        }

        async _loop() {
            let lastPeers = 0;
            while (!this._stopped) {
                try {
                    if (!this.state.device) {
                        if (!(await this._pair())) { this.emit('pairing', null); await sleep(1000); }
                        continue;
                    }
                    if (Date.now() - lastPeers > 5000) {
                        const r = await this._authed(() => this._api('/peers'));
                        this.me = r.me;
                        this.peers = r.peers;
                        lastPeers = Date.now();
                        if (this.status !== 'ready') { this._setStatus('ready'); this.emit('ready', this.me); }
                        this.emit('peers', this.peers);
                    }
                    const { signals } = await this._authed(() => this._api('/signals'));
                    for (const s of signals) await this._incoming(s.from, s.data).catch((e) => console.warn('QiLink:', e));
                    // Mais depressa enquanto há ligações a abrir.
                    const busy = [...this._conns.values()].some((c) => c.state === 'connecting');
                    await sleep(busy || signals.length ? 600 : 2000);
                } catch (e) {
                    if (e.status === 403 && !this.state.device) continue; // revogado: volta a pedir emparelhamento
                    this._setStatus('offline');
                    this.emit('error', e);
                    await sleep(4000);
                }
            }
        }

        async _incoming(from, msg) {
            if (!msg || !msg.type) return;
            let conn = this._conns.get(from);
            if (!conn) {
                if (msg.type !== 'offer') {
                    if (msg.type === 'ice') ((this._early ||= {})[from] ||= []).push(msg); // chegou antes da oferta
                    return;
                }
                const peer = this.peers.find((p) => p.id === from) || (await this._refreshPeers()).find((p) => p.id === from);
                if (!peer) return;
                conn = new Connection(this, peer, this.state.device > from, await this._ice());
                this._conns.set(from, conn);
                this.emit('connection', conn);
                await conn._handle(msg);
                for (const m of (this._early?.[from] || []).splice(0)) await conn._handle(m);
                return;
            }
            await conn._handle(msg);
        }

        async _refreshPeers() {
            const r = await this._authed(() => this._api('/peers'));
            this.peers = r.peers;
            this.emit('peers', this.peers);
            return this.peers;
        }

        /** Servidores STUN/TURN para a próxima ligação (o TURN traz credenciais temporárias deste dispositivo). */
        async _ice() {
            if (this._iceCache && Date.now() < this._iceCache.until) return this._iceCache;
            const r = await this._authed(() => this._api('/ice'));
            const isTurn = (s) => [].concat(s.urls).some((u) => /^turns?:/.test(u));
            const servers = this.relay === 'never' ? r.ice_servers.filter((s) => !isTurn(s)) : r.ice_servers;
            this._iceCache = { servers, relayAvailable: servers.some(isTurn), policy: r.relay, source: r.relay_source, until: Date.now() + r.ttl * 500 };
            this.emit('relay', { available: this._iceCache.relayAvailable, policy: r.relay, source: r.relay_source, mode: this.relay });
            return this._iceCache;
        }

        _signal(to, data) {
            return this._authed(() => this._api('/signal', { to, data }));
        }

        /** Oferta/resposta assinada: o outro lado confirma que vem mesmo deste dispositivo. */
        async _signed(type, desc) {
            const sig = await crypto.subtle.sign(SIGN, this.state.keys.privateKey, enc.encode(`qilink-sdp:${type}:${this.state.device}:${desc.sdp}`));
            return { type, sdp: desc.sdp, sig: b64url(sig) };
        }

        async _verify(peer, msg) {
            if (!msg.sig || !peer.public_key) return false;
            peer._key ||= await crypto.subtle.importKey('jwk', peer.public_key, ECDSA, false, ['verify']);
            return crypto.subtle.verify(SIGN, peer._key, unb64url(msg.sig), enc.encode(`qilink-sdp:${msg.type}:${peer.id}:${msg.sdp}`));
        }

        /** Abre uma ligação direta a outro dispositivo; resolve quando o canal de dados abre. */
        async connect(peerId, { timeout = 25000 } = {}) {
            if (!this.state.device) throw new Error('This device is not paired yet');
            const existing = this._conns.get(peerId);
            if (existing && existing.state === 'open') return existing;
            const peer = this.peers.find((p) => p.id === peerId) || (await this._refreshPeers()).find((p) => p.id === peerId);
            if (!peer) throw new Error('Unknown device');
            const ice = existing ? existing.ice : await this._ice();
            if (!existing && this.relay === 'always' && !ice.relayAvailable) throw new Error('This app only connects through a relay, and none is available.');
            const conn = existing || new Connection(this, peer, this.state.device > peerId, ice);
            if (!existing) {
                this._conns.set(peerId, conn);
                this.emit('outgoing', conn); // para a app poder mostrar o progresso
                await conn._start();
            }
            await new Promise((res, rej) => {
                const t = setTimeout(() => {
                    const why = `Timed out (state: ${conn.pc.iceConnectionState}; this device: ${conn.summary('local')}; other: ${conn.summary('remote')}).`;
                    const noLocal = !Object.keys(conn.found.local).length;
                    rej(new Error(noLocal && this.relay === 'always' ? why + ' The relay server could not be reached.'
                        : Object.keys(conn.found.remote).length ? why + ' ' + conn._relayHint() : why + ' No answer from the other device: is it open and online?'));
                    conn.close(); // depois de rejeitar, para o motivo real não ser trocado por "Connection closed"
                }, timeout);
                conn.on('open', () => { clearTimeout(t); res(); });
                conn.on('close', (reason) => { clearTimeout(t); rej(new Error(reason || 'Connection closed')); });
            });
            return conn;
        }

        get device() { return this.state?.device || null; }
        connections() { return [...this._conns.values()]; }

        /** Esquece este dispositivo neste browser (o utilizador pode revogá-lo na PWA). */
        async forget() {
            this.stop();
            await store.del(this.key);
        }

        stop() {
            this._stopped = true;
            for (const c of this._conns.values()) c.close();
        }
    }

    global.QiLink = QiLink;
})(typeof window !== 'undefined' ? window : globalThis);
