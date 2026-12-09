/*
 * Euromilhões — terrenos de impactos (animação). Os números finais (recordes, locais de aterragem, testes)
 * são calculados no backoffice; aqui só se reconstrói o terreno sorteio a sorteio para o animar.
 *
 * Dois tipos de mapa:
 *  - "pairs": cada par ordenado (a, b) de bolas da chave é um ponto (números 50×50, estrelas 12×12);
 *  - "rank":  cada chave é um ponto, pelo seu número de ordem (1-2-3-4-5 = 0 … 46-47-48-49-50 = 2 118 759)
 *             colocado linha a linha num quadrado de 1456×1456 (estrelas: 66 pares num 9×9).
 * Em ambos, cada sorteio cava crateras com raio = distância mínima entre a chave atual e a anterior.
 */
(() => {
    'use strict';
    const sections = [...document.querySelectorAll('.terrain-section')];
    if (!sections.length) return;
    const css = getComputedStyle(document.documentElement);
    const VOLT = css.getPropertyValue('--volt').trim() || '#c6f432';

    // Cores por altura: crateras fundas em azul-escuro, planície clara.
    const PALETTE = [[0, [10, 24, 52]], [0.3, [22, 92, 118]], [0.55, [58, 128, 84]], [0.8, [196, 182, 132]], [1, [246, 243, 232]]];
    const ramp = (t) => {
        for (let i = 1; i < PALETTE.length; i++) {
            const [t1, c1] = PALETTE[i];
            if (t <= t1) {
                const [t0, c0] = PALETTE[i - 1];
                const k = (t - t0) / (t1 - t0 || 1);
                return [c0[0] + (c1[0] - c0[0]) * k, c0[1] + (c1[1] - c0[1]) * k, c0[2] + (c1[2] - c0[2]) * k];
            }
        }
        return PALETTE[PALETTE.length - 1][1];
    };
    const LUT = new Float32Array(256 * 3);
    for (let i = 0; i < 256; i++) LUT.set(ramp(i / 255), i * 3);

    /* ---------- Combinatória: número de ordem de uma chave ---------- */
    const C = [];
    for (let n = 0; n <= 50; n++) {
        C[n] = [1];
        for (let k = 1; k <= n; k++) C[n][k] = (C[n - 1][k - 1] || 0) + (C[n - 1][k] || 0);
    }
    const comb = (n, k) => (k < 0 || k > n ? 0 : C[n][k]);
    const rankOf = (key, n) => {
        let r = 0, prev = 0;
        key.forEach((a, i) => {
            for (let v = prev + 1; v < a; v++) r += comb(n - v, key.length - i - 1);
            prev = a;
        });
        return r;
    };
    const unrank = (r, n, k) => {
        const key = [];
        let v = 1;
        for (let i = 0; i < k; i++) {
            let c;
            while ((c = comb(n - v, k - i - 1)) <= r) { r -= c; v++; }
            key.push(v++);
        }
        return key;
    };

    const TYPES = {
        nums: { kind: 'pairs', K: 50, scale: 8, balls: 'nums', star: false },
        stars: { kind: 'pairs', K: 12, scale: 20, balls: 'stars', star: true },
        rnums: { kind: 'rank', n: 50, k: 5, scale: 1 / 8, display: 1456, balls: 'nums', star: false },
        rstars: { kind: 'rank', n: 12, k: 2, scale: 40, balls: 'stars', star: true },
    };
    for (const t of Object.values(TYPES)) {
        if (t.kind === 'rank') {
            t.total = comb(t.n, t.k);
            t.K = Math.ceil(Math.sqrt(t.total)); // 1456 e 9
        }
        t.W = Math.round(t.K * t.scale);
        t.display = t.display || t.W;
    }

    const pick = (K, k) => {
        const s = new Set();
        while (s.size < k) s.add(1 + Math.floor(Math.random() * K));
        return [...s].sort((a, b) => a - b);
    };
    const pairs = (balls) => {
        const out = [];
        for (const a of balls) for (const b of balls) if (a !== b) out.push([a, b]);
        return out;
    };
    const minDist = (A, B) => {
        let m = Infinity;
        for (const [ax, ay] of A) for (const [bx, by] of B) m = Math.min(m, Math.hypot(ax - bx, ay - by));
        return m;
    };

    /** Impactos de uma lista de chaves: pontos no mapa (1..K) + raio (o primeiro sorteio não tem anterior: 1). */
    function buildSteps(type, keys) {
        const steps = [];
        let prev = null;
        for (const k of keys) {
            let pts, rank;
            if (type.kind === 'pairs') {
                pts = pairs(k.balls);
            } else {
                rank = rankOf(k.balls, type.n);
                pts = [[rank % type.K + 1, Math.floor(rank / type.K) + 1]];
            }
            steps.push({ date: k.date, balls: k.balls, pts, rank, r: prev ? minDist(pts, prev) : 1 });
            prev = pts;
        }
        return steps;
    }

    class Field {
        constructor(type) {
            Object.assign(this, { K: type.K, s: type.scale, W: type.W });
            this.h = new Float32Array(this.W * this.W);
            this.hits = new Uint16Array(this.K * this.K);
            this.count = 0;
        }
        reset() {
            this.h.fill(0);
            this.hits.fill(0);
            this.count = 0;
        }
        impact(step) {
            const { s, W, h } = this;
            const R = Math.max(step.r, 0.5) * s;
            const depth = R * 0.35;
            const outer = R * 1.35;
            for (const [x, y] of step.pts) {
                this.hits[(y - 1) * this.K + (x - 1)]++;
                const cx = (x - 0.5) * s, cy = (y - 0.5) * s;
                const x0 = Math.max(0, Math.floor(cx - outer)), x1 = Math.min(W - 1, Math.ceil(cx + outer));
                const y0 = Math.max(0, Math.floor(cy - outer)), y1 = Math.min(W - 1, Math.ceil(cy + outer));
                for (let py = y0; py <= y1; py++) {
                    const dy = py + 0.5 - cy;
                    for (let px = x0; px <= x1; px++) {
                        const dx = px + 0.5 - cx;
                        const d = Math.sqrt(dx * dx + dy * dy);
                        if (d >= outer) continue;
                        if (d < R) {
                            const q = d / R;
                            h[py * W + px] -= depth * (1 - q * q); // bacia
                        } else {
                            const q = 1 - (d - R) / (outer - R);
                            h[py * W + px] += depth * 0.25 * q * q; // rebordo
                        }
                    }
                }
            }
            this.count++;
        }
        advanceTo(steps, n) {
            if (n < this.count) this.reset();
            while (this.count < n) this.impact(steps[this.count]);
        }
    }

    /* ---------- Desenho ---------- */

    function drawRelief(ctx, f) {
        const { W, h } = f;
        let lo = 0, hi = 0;
        for (let i = 0; i < h.length; i++) {
            if (h[i] < lo) lo = h[i];
            if (h[i] > hi) hi = h[i];
        }
        const flat = hi - lo < 1e-6;
        const span = flat ? 1 : hi - lo;
        const img = ctx.createImageData(W, W);
        const d = img.data;
        const gain = W * 0.3 / span;
        for (let y = 0; y < W; y++) {
            for (let x = 0; x < W; x++) {
                const i = y * W + x;
                const dzdx = (h[y * W + Math.min(W - 1, x + 1)] - h[y * W + Math.max(0, x - 1)]) / 2;
                const dzdy = (h[Math.min(W - 1, y + 1) * W + x] - h[Math.max(0, y - 1) * W + x]) / 2;
                const shade = Math.max(0.6, Math.min(1.25, 0.92 + (dzdx + dzdy) * gain)); // luz de noroeste
                const k = flat ? 255 * 3 : ((((h[i] - lo) / span) * 255) | 0) * 3;
                d[i * 4] = LUT[k] * shade;
                d[i * 4 + 1] = LUT[k + 1] * shade;
                d[i * 4 + 2] = LUT[k + 2] * shade;
                d[i * 4 + 3] = 255;
            }
        }
        ctx.putImageData(img, 0, 0);
    }

    function drawHitCells(ctx, f) {
        const { K, s, W, hits } = f;
        // Contraste entre o menos e o mais atingido (com contagens parecidas, v/max deixaria tudo da mesma cor).
        let max = 1, min = Infinity;
        for (const v of hits) {
            if (v > max) max = v;
            if (v && v < min) min = v;
        }
        const span = max - min || 1;
        ctx.fillStyle = '#0b0f0e';
        ctx.fillRect(0, 0, W, W);
        for (let y = 0; y < K; y++) for (let x = 0; x < K; x++) {
            const v = hits[y * K + x];
            if (!v) continue;
            const c = ramp(0.15 + 0.85 * (v - min) / span);
            ctx.fillStyle = `rgb(${c[0] | 0},${c[1] | 0},${c[2] | 0})`;
            ctx.fillRect(x * s, y * s, s - (s > 6 ? 1 : 0), s - (s > 6 ? 1 : 0));
        }
    }

    /** Mapa por número de ordem, vista de impactos: cada sorteio é um ponto na janela completa. */
    function drawHitDots(ctx, m, steps, n) {
        const { display: D, K } = m.type;
        const u = D / K;
        ctx.fillStyle = '#0b0f0e';
        ctx.fillRect(0, 0, D, D);
        const size = Math.max(u, D / 240);
        ctx.fillStyle = 'rgba(198,244,50,0.85)';
        for (let i = 0; i < n; i++) {
            const [x, y] = steps[i].pts[0];
            ctx.fillRect((x - 0.5) * u - size / 2, (y - 0.5) * u - size / 2, size, size);
        }
    }

    /** Linhas onde muda a primeira bola (só no mapa por número de ordem dos números). */
    function drawBands(ctx, m) {
        const t = m.type;
        if (t.kind !== 'rank' || t.star) return;
        const D = t.display, u = D / t.K;
        let lastY = -1e9;
        ctx.font = `${Math.round(D / 70)}px ui-monospace, monospace`;
        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        for (let f = 1; f <= t.n - t.k + 1; f++) {
            const key = Array.from({ length: t.k }, (_, i) => f + i);
            const y = Math.floor(rankOf(key, t.n) / t.K) * u;
            ctx.strokeStyle = 'rgba(255,255,255,0.18)';
            ctx.lineWidth = 1;
            ctx.beginPath();
            ctx.moveTo(0, y);
            ctx.lineTo(D, y);
            ctx.stroke();
            if (y - lastY > D / 45) {
                ctx.fillStyle = 'rgba(255,255,255,0.7)';
                ctx.fillText(`${f}…`, 6, y + 3);
                lastY = y;
            }
        }
    }

    /** Posições sem chave (fim da última linha). */
    function drawEmpty(ctx, m) {
        const t = m.type;
        if (t.kind !== 'rank') return;
        const u = t.display / t.K;
        const last = t.total - 1;
        const row = Math.floor(last / t.K), col = last % t.K;
        ctx.fillStyle = 'rgba(5,7,7,0.92)';
        ctx.fillRect((col + 1) * u, row * u, (t.K - col - 1) * u, u);
        if (row + 1 < t.K) ctx.fillRect(0, (row + 1) * u, t.display, (t.K - row - 1) * u);
    }

    function drawImpacts(ctx, m, recent) {
        const { display: D, K } = m.type;
        const u = D / K;
        recent.forEach((step, i) => {
            const age = recent.length - 1 - i;
            const R = Math.max(step.r, 0.5) * u;
            ctx.globalAlpha = Math.max(0.12, 1 - age * 0.22);
            ctx.strokeStyle = VOLT;
            ctx.fillStyle = VOLT;
            ctx.lineWidth = (age ? 1.5 : 2.5) * D / 400;
            for (const [x, y] of step.pts) {
                ctx.beginPath();
                ctx.arc((x - 0.5) * u, (y - 0.5) * u, R, 0, Math.PI * 2);
                ctx.stroke();
                if (m.type.kind === 'rank') {
                    ctx.beginPath();
                    ctx.arc((x - 0.5) * u, (y - 0.5) * u, D / 150, 0, Math.PI * 2);
                    ctx.fill();
                }
            }
        });
        ctx.globalAlpha = 1;
    }

    /** Vista "calmo vs esperado" (calculada no backoffice): verde = menos atingido do que o acaso, vermelho = mais. */
    function drawLanding(ctx, m, map) {
        const D = m.type.display;
        const G = map.grid, cell = D / G;
        const vals = map.anomaly.filter((v) => v !== null);
        const max = Math.max(...vals.map(Math.abs)) || 1;
        ctx.fillStyle = '#0b0f0e';
        ctx.fillRect(0, 0, D, D);
        const gap = cell > 6 ? 1 : 0;
        map.anomaly.forEach((a, i) => {
            if (a === null) return;
            const v = a / max;
            ctx.fillStyle = v >= 0 ? `rgba(198,244,50,${Math.abs(v).toFixed(3)})` : `rgba(229,83,75,${Math.abs(v).toFixed(3)})`;
            ctx.fillRect((i % G) * cell, Math.floor(i / G) * cell, cell - gap, cell - gap);
        });
        ctx.strokeStyle = '#ffffff';
        ctx.lineWidth = Math.max(2, D / 250);
        for (const [x, y] of map.marks) ctx.strokeRect((x - 1) * cell + 1, (y - 1) * cell + 1, cell - 2, cell - 2);
    }

    function drawYear(ctx, m, text) {
        if (!text) return;
        const D = m.type.display;
        ctx.font = `700 ${Math.round(D / 9)}px ui-monospace, monospace`;
        ctx.textAlign = 'right';
        ctx.textBaseline = 'bottom';
        ctx.fillStyle = 'rgba(0,0,0,0.45)';
        ctx.fillText(text, D - 8 + D / 200, D - 6 + D / 200);
        ctx.fillStyle = 'rgba(255,255,255,0.85)';
        ctx.fillText(text, D - 8, D - 6);
    }

    const fmt = (v) => (Math.round(v * 100) / 100).toLocaleString('en');
    const ball = (v, star) => `<span class="ball${star ? ' star' : ''}">${v}</span>`;
    const dateText = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

    /* ---------- Caixa de informação ao passar o rato ---------- */

    const pct = (p) => (p >= 0.01 ? (p * 100).toFixed(2) : (p * 100).toPrecision(3)) + '%';
    const oneIn = (p) => '1 in ' + (1 / p).toLocaleString('en', { maximumFractionDigits: 1 });
    const CALM = [[0.8, 'very calm'], [0.6, 'calm'], [0.4, 'average'], [0.2, 'bombarded'], [0, 'heavily bombarded']];

    /** Percentil de calma de uma célula no mapa final do backoffice (fração do mapa mais atingida do que ela). */
    function calmOf(m, x, y) {
        const map = m.server;
        if (!map) return null;
        const G = map.grid, block = m.type.K / G;
        const v = map.anomaly[Math.floor((y - 1) / block) * G + Math.floor((x - 1) / block)];
        if (v === null || v === undefined) return null;
        m.calmSorted ??= map.anomaly.filter((a) => a !== null).sort((a, b) => a - b);
        const s = m.calmSorted;
        let lo = 0, hi = s.length;
        while (lo < hi) { const mid = (lo + hi) >> 1; s[mid] < v ? (lo = mid + 1) : (hi = mid); }
        const p = lo / s.length;
        return { p, label: CALM.find(([t]) => p >= t)[1] };
    }

    /** Chave mais calma que contém o par (a, b): junta, um a um, o número que menos impacto acrescenta. */
    function calmestWith(m, a, b) {
        const map = m.server;
        if (!map) return null;
        const K = m.type.K, an = map.anomaly;
        const key = [a, b];
        while (key.length < 5) {
            let best = -Infinity, pickN = 0;
            for (let c = 1; c <= K; c++) {
                if (key.includes(c)) continue;
                let s = 0;
                for (const k of key) s += an[(c - 1) * K + k - 1];
                if (s > best) { best = s; pickN = c; }
            }
            key.push(pickN);
        }
        return key.sort((p, q) => p - q);
    }

    function hoverInfo(m, x, y) {
        const t = m.type;
        const n = m.field.count;
        const hits = m.field.hits[(y - 1) * t.K + x - 1];
        const row = (label, value) => `<div><span>${label}</span><b>${value}</b></div>`;
        let title, p, extra = '';
        if (t.kind === 'rank') {
            const rank = (y - 1) * t.K + x - 1;
            if (rank >= t.total) return '<p class="tip-title">No key here</p><p class="tip-note">The square has more cells than keys.</p>';
            title = unrank(rank, t.n, t.k).map((b) => ball(b, t.star)).join('');
            p = 1 / t.total;
            extra = row('Key number', '#' + rank.toLocaleString('en'));
            if (!t.star) extra += row('Full key with 2 stars', oneIn(1 / 139838160));
        } else {
            if (x === y) return `<p class="tip-title">${ball(x, t.star)}${ball(y, t.star)}</p><p class="tip-note">No key can repeat a ${t.star ? 'star' : 'number'}: this diagonal is never hit.</p>`;
            const [a, b] = x < y ? [x, y] : [y, x];
            title = ball(a, t.star) + ball(b, t.star);
            p = t.star ? 1 / 66 : comb(48, 3) / comb(50, 5); // par de números: 1 em 122,5 sorteios
            const best = t.star ? null : calmestWith(m, a, b);
            if (best) extra = row('Calmest key with this pair', best.map((v) => ball(v)).join(''));
        }
        const calm = calmOf(m, x, y);
        const what = t.kind === 'rank' ? (t.star ? 'this star pair' : 'this exact key') : (t.star ? 'this star pair' : 'both numbers together');
        return `<p class="tip-title">${title}</p>`
            + row(`Chance per draw of ${what}`, `${oneIn(p)} <small>(${pct(p)})</small>`)
            + row(`Drawn in ${n.toLocaleString('en')} draws`, `${hits}× <small>(expected ${n * p > 0 && n * p < 0.1 ? (n * p).toPrecision(2) : fmt(n * p)})</small>`)
            + extra
            + mineRow(m, x, y)
            + (calm ? row('Terrain', `${calm.label} <small>(calmer than ${Math.round(calm.p * 100)}% of the map)</small>`) : '')
            + '<p class="tip-note">Every key has the same chance: calm ground does not change the odds (tested above).</p>';
    }

    function attachTip(m) {
        const fig = m.canvas.closest('figure');
        const tip = document.createElement('div');
        tip.className = 'terrain-tip';
        tip.hidden = true;
        fig.appendChild(tip);
        const show = (ev) => {
            const t = m.type;
            const b = m.canvas.getBoundingClientRect();
            const x = Math.min(t.K, Math.max(1, 1 + Math.floor((ev.clientX - b.left) / b.width * t.K)));
            const y = Math.min(t.K, Math.max(1, 1 + Math.floor((ev.clientY - b.top) / b.height * t.K)));
            if (x !== m.tipX || y !== m.tipY || m.tipCount !== m.field.count) {
                tip.innerHTML = hoverInfo(m, x, y);
                Object.assign(m, { tipX: x, tipY: y, tipCount: m.field.count });
            }
            tip.hidden = false;
            const f = fig.getBoundingClientRect();
            let left = ev.clientX - f.left + 14, top = ev.clientY - f.top + 14;
            if (left + tip.offsetWidth > f.width) left = Math.max(0, ev.clientX - f.left - tip.offsetWidth - 14);
            if (top + tip.offsetHeight > b.bottom - f.top) top = Math.max(0, ev.clientY - f.top - tip.offsetHeight - 14);
            tip.style.left = left + 'px';
            tip.style.top = top + 'px';
        };
        m.canvas.addEventListener('pointermove', show);
        m.canvas.addEventListener('pointerdown', show);
        m.canvas.addEventListener('pointerleave', () => { tip.hidden = true; });
    }

    /* ---------- As suas chaves: pares riscados ("excluídos por si") ---------- */

    const MINE_STORE = 'euroMyKeys';
    const MINE_COLOR = '#5aa9ff';
    const PAIR_P = comb(48, 3) / comb(50, 5); // um par de números sai 1 vez em 122,5 sorteios
    const pairId = (a, b) => (a < b ? a * 100 + b : b * 100 + a);
    const MINE = { text: '', keys: [], errors: [], nums: new Map(), stars: new Map(), mask: null, masked: 0, overlay: null, listeners: [], picked: [] };

    /** Lê "3 12 19 27 44 + 2 9", uma chave por linha (no máximo 3). */
    function parseMine(text) {
        const keys = [], errors = [];
        text.split(/[\n;]+/).map((l) => l.trim()).filter(Boolean).forEach((line, i) => {
            const [a, b = ''] = line.split('+');
            const nums = [...new Set((a.match(/\d+/g) || []).map(Number))].sort((p, q) => p - q);
            const stars = [...new Set((b.match(/\d+/g) || []).map(Number))].sort((p, q) => p - q);
            if (nums.length !== 5 || nums.some((v) => v < 1 || v > 50)) errors.push(`Line ${i + 1}: needs five different numbers from 1 to 50.`);
            else if (stars.length && (stars.length !== 2 || stars.some((v) => v < 1 || v > 12))) errors.push(`Line ${i + 1}: stars must be two different numbers from 1 to 12 (or none).`);
            else if (keys.length >= 3) errors.push(`Line ${i + 1}: only the first 3 keys are used.`);
            else keys.push({ nums, stars });
        });
        return { keys, errors };
    }

    function setMine(text) {
        const { keys, errors } = parseMine(text);
        Object.assign(MINE, { text, keys, errors, nums: new Map(), stars: new Map(), mask: null, masked: 0, overlay: null });
        keys.forEach((k, i) => {
            pairs(k.nums).forEach(([a, b]) => { if (a < b && !MINE.nums.has(pairId(a, b))) MINE.nums.set(pairId(a, b), i + 1); });
            if (k.stars.length && !MINE.stars.has(pairId(...k.stars))) MINE.stars.set(pairId(...k.stars), i + 1);
        });
        if (keys.length) {
            // Todas as chaves de 5 números que contêm pelo menos um par excluído (17 296 por par).
            const total = TYPES.rnums.total;
            const mask = new Uint8Array(total);
            for (const id of MINE.nums.keys()) {
                const a = Math.floor(id / 100), b = id % 100;
                const rest = [];
                for (let v = 1; v <= 50; v++) if (v !== a && v !== b) rest.push(v);
                for (let i = 0; i < 48; i++) for (let j = i + 1; j < 48; j++) for (let k = j + 1; k < 48; k++) {
                    const key = [a, b, rest[i], rest[j], rest[k]].sort((p, q) => p - q);
                    mask[rankOf(key, 50)] = 1;
                }
            }
            let masked = 0;
            for (let r = 0; r < total; r++) masked += mask[r];
            Object.assign(MINE, { mask, masked });
        }
        try { localStorage.setItem(MINE_STORE, text); } catch (e) { /* modo privado */ }
        MINE.listeners.forEach((f) => f());
    }

    const keyHasMine = (key) => pairs(key).some(([a, b]) => a < b && MINE.nums.has(pairId(a, b)));

    /** Desenha os pares excluídos por cima do mapa. */
    function drawMine(ctx, m) {
        if (!MINE.keys.length) return;
        const t = m.type, D = t.display;
        ctx.save();
        ctx.strokeStyle = MINE_COLOR;
        if (t.kind === 'pairs') {
            const cell = D / t.K;
            ctx.lineWidth = Math.max(1.2, cell / 7);
            for (const id of (t.star ? MINE.stars : MINE.nums).keys()) {
                const a = Math.floor(id / 100), b = id % 100;
                for (const [x, y] of [[a, b], [b, a]]) {
                    const x0 = (x - 1) * cell, y0 = (y - 1) * cell;
                    ctx.strokeRect(x0 + 0.5, y0 + 0.5, cell - 1, cell - 1);
                    ctx.beginPath();
                    ctx.moveTo(x0 + 1, y0 + 1); ctx.lineTo(x0 + cell - 1, y0 + cell - 1);
                    ctx.moveTo(x0 + cell - 1, y0 + 1); ctx.lineTo(x0 + 1, y0 + cell - 1);
                    ctx.stroke();
                }
            }
        } else if (t.star) {
            const cell = D / t.K;
            ctx.lineWidth = Math.max(2, cell / 12);
            for (const id of MINE.stars.keys()) {
                const r = rankOf([Math.floor(id / 100), id % 100], 12);
                const x0 = (r % t.K) * cell, y0 = Math.floor(r / t.K) * cell;
                ctx.strokeRect(x0 + 3, y0 + 3, cell - 6, cell - 6);
                ctx.beginPath();
                ctx.moveTo(x0 + 6, y0 + 6); ctx.lineTo(x0 + cell - 6, y0 + cell - 6);
                ctx.moveTo(x0 + cell - 6, y0 + 6); ctx.lineTo(x0 + 6, y0 + cell - 6);
                ctx.stroke();
            }
        } else if (MINE.mask) {
            // 2 milhões de chaves: uma camada de 1456×1456 em que cada pixel é uma chave.
            if (!MINE.overlay) {
                const c = document.createElement('canvas');
                c.width = c.height = t.K;
                const img = c.getContext('2d').createImageData(t.K, t.K);
                for (let r = 0; r < t.total; r++) {
                    if (!MINE.mask[r]) continue;
                    img.data.set([90, 169, 255, 150], r * 4);
                }
                c.getContext('2d').putImageData(img, 0, 0);
                MINE.overlay = c;
            }
            ctx.imageSmoothingEnabled = false;
            ctx.drawImage(MINE.overlay, 0, 0, D, D);
        }
        ctx.restore();
    }

    /** Linha da caixa do rato quando a célula é de um par excluído. */
    function mineRow(m, x, y) {
        if (!MINE.keys.length) return '';
        const t = m.type;
        let from = 0;
        if (t.kind === 'pairs') from = x !== y && (t.star ? MINE.stars : MINE.nums).get(pairId(x, y));
        else {
            const rank = (y - 1) * t.K + x - 1;
            if (rank >= t.total) return '';
            const key = unrank(rank, t.n, t.k);
            if (t.star) from = MINE.stars.get(pairId(...key));
            else if (MINE.mask && MINE.mask[rank]) from = pairs(key).map(([a, b]) => a < b && MINE.nums.get(pairId(a, b))).find(Boolean);
        }
        return from ? `<div class="tip-mine"><span>Excluded by you</span><b>pair from your key ${from}</b></div>` : '';
    }

    /** Painel: contas, histórico e chaves sugeridas sem nenhum par excluído. */
    function mineReport(real, starFrom, server) {
        const N = real.length;
        const starDraws = real.filter((d) => d.date >= starFrom);
        const total = TYPES.rnums.total;
        const n = (v) => v.toLocaleString('en');
        const keysHtml = MINE.keys.map((k, i) => {
            let best = { m: -1 };
            let together = 0;
            for (const d of real) {
                const mn = k.nums.filter((v) => d.nums.includes(v)).length;
                const ms = k.stars.filter((v) => d.stars.includes(v)).length;
                if (mn * 10 + ms > best.m) best = { m: mn * 10 + ms, mn, ms, date: d.date };
                together += pairs(d.nums).filter(([a, b]) => a < b && k.nums.includes(a) && k.nums.includes(b)).length;
            }
            return `<tr><td>${i + 1}</td><td class="balls">${k.nums.map((v) => ball(v)).join('')}${k.stars.map((v) => ball(v, true)).join('')}</td>`
                + `<td>${together}× <small class="muted">(expected ${fmt(N * 10 * PAIR_P)})</small></td>`
                + `<td>${best.mn} numbers${k.stars.length ? ` + ${best.ms} star${best.ms === 1 ? '' : 's'}` : ''} <small class="muted">(${dateText(best.date)})</small></td></tr>`;
        }).join('');

        // Histórico: sorteios que trouxeram pelo menos um par excluído, contra o esperado.
        const E = MINE.nums.size, Sx = MINE.stars.size;
        const pNum = MINE.masked / total, pStar = Sx / 66;
        const hitNum = real.filter((d) => keyHasMine(d.nums)).length;
        const hitStar = starDraws.filter((d) => MINE.stars.has(pairId(...d.stars))).length;
        const pairHits = real.reduce((s, d) => s + pairs(d.nums).filter(([a, b]) => a < b && MINE.nums.has(pairId(a, b))).length, 0);
        const pClean = (1 - pNum) * (1 - pStar);
        const z = (obs, exp, p, cnt) => (obs - exp) / Math.sqrt(cnt * p * (1 - p) || 1);
        const zNum = z(hitNum, N * pNum, pNum, N);
        const verdict = Math.abs(zNum) < 2
            ? `<strong>Your pairs come out as often as any other pairs.</strong> Not winning with them is ordinary bad luck, not a sign that they will not come out.`
            : zNum < 0 ? `<strong>Your pairs came out less often than chance</strong> (z = ${zNum.toFixed(2)}), but past draws do not change the next one.`
                : `<strong>Your pairs came out more often than chance</strong> (z = ${zNum.toFixed(2)}).`;

        return `<table class="euro-table"><tr><th>#</th><th>Your key</th><th>Its pairs drawn together</th><th>Best result ever</th></tr>${keysHtml}</table>
            <div class="euro-kpis">
                <div><b>${E}</b><span>number pairs struck out${Sx ? ` · ${Sx} star pair${Sx > 1 ? 's' : ''}` : ''}</span></div>
                <div><b>${n(total - MINE.masked)}</b><span>keys of 5 numbers left (of ${n(total)})</span></div>
                <div><b>${pct(pNum)}</b><span>chance the next draw contains one of your number pairs</span></div>
                <div><b>${pct(1 - pClean)}</b><span>chance it contains any struck-out pair (numbers or stars)</span></div>
            </div>
            <table class="euro-table">
                <tr><th>In the past</th><th>Real</th><th>Expected by chance</th></tr>
                <tr><td>Draws with at least one of your number pairs</td><td>${n(hitNum)} of ${n(N)}</td><td>${fmt(N * pNum)}</td></tr>
                <tr><td>Appearances of your number pairs</td><td>${n(pairHits)}</td><td>${fmt(N * E * PAIR_P)}</td></tr>
                ${Sx ? `<tr><td>Draws with one of your star pairs (since ${dateText(starFrom)})</td><td>${n(hitStar)} of ${n(starDraws.length)}</td><td>${fmt(starDraws.length * pStar)}</td></tr>` : ''}
            </table>
            <p>${verdict}</p>
            <h4>Best keys that avoid every struck-out pair</h4>
            <p class="muted">All ${n(total - MINE.masked)} keys left are scored by how calm their ground is on both maps: the 10 pairs of each key on the <em>Impact terrain</em>, and its own point on the <em>Key-number map</em> (each measured against the terrain expected by chance). The score is the average of the two percentiles (100 = calmest on both). Best first; no two keys share more than 3 numbers.</p>
            <div class="mykeys-suggest">${bestTable(server)}</div>
            <p class="note">Striking pairs out does <strong>not</strong> make the other keys more likely: each full key still wins 1 in 139,838,160.
                Calm ground does not change the odds either (the tests above find no effect). The ranking only chooses <em>among</em> equally likely keys;
                in the ${pct(1 - pClean)} of draws that bring one of your struck-out pairs, none of these keys can win the jackpot.</p>`;
    }

    /* ---------- Melhores chaves pelos dois terrenos ---------- */

    /**
     * Calma de todas as 2 118 760 chaves (por ordem de número, que é a ordem lexicográfica):
     *  - Impact terrain: soma da anomalia dos seus 10 pares no mapa 50×50;
     *  - Key map: anomalia do bloco onde a chave cai no quadrado de 1456×1456.
     * Positivo = atingido menos do que o acaso previa. Calculado uma vez e guardado.
     */
    let SCORES = null;
    function keyScores(server) {
        if (SCORES) return SCORES;
        const t0 = performance.now();
        const pm = server.nums, km = server.rnums;
        if (!pm || !km) return null;
        const t = TYPES.rnums, total = t.total, side = t.K;
        const P = pm.anomaly, KA = km.anomaly, G = km.grid, blk = side / G;
        const pair = new Float32Array(total), key = new Float32Array(total);
        let r = 0;
        for (let a = 1; a <= 46; a++) for (let b = a + 1; b <= 47; b++) {
            const sab = P[(a - 1) * 50 + b - 1];
            for (let c = b + 1; c <= 48; c++) {
                const sc = sab + P[(a - 1) * 50 + c - 1] + P[(b - 1) * 50 + c - 1];
                for (let d = c + 1; d <= 49; d++) {
                    const sd = sc + P[(a - 1) * 50 + d - 1] + P[(b - 1) * 50 + d - 1] + P[(c - 1) * 50 + d - 1];
                    for (let e = d + 1; e <= 50; e++, r++) {
                        pair[r] = sd + P[(a - 1) * 50 + e - 1] + P[(b - 1) * 50 + e - 1] + P[(c - 1) * 50 + e - 1] + P[(d - 1) * 50 + e - 1];
                        key[r] = KA[Math.floor(Math.floor(r / side) / blk) * G + Math.floor((r % side) / blk)] ?? 0;
                    }
                }
            }
        }
        const stats = (arr) => {
            let s = 0, s2 = 0;
            for (let i = 0; i < arr.length; i++) { s += arr[i]; s2 += arr[i] * arr[i]; }
            const mean = s / arr.length;
            return { mean, sd: Math.sqrt(s2 / arr.length - mean * mean) || 1, sorted: Float32Array.from(arr).sort() };
        };
        // Estrelas: 66 pares, calma no mapa 12×12 e no 9×9.
        const sm = server.stars, rsm = server.rstars;
        const stars = [];
        for (let a = 1; a <= 11; a++) for (let b = a + 1; b <= 12; b++) {
            const rk = rankOf([a, b], 12);
            stars.push({ stars: [a, b], pair: sm ? sm.anomaly[(a - 1) * 12 + b - 1] : 0, key: rsm ? (rsm.anomaly[rk] ?? 0) : 0 });
        }
        const sp = stats(stars.map((s) => s.pair)), sk = stats(stars.map((s) => s.key));
        stars.forEach((s) => { s.z = (below(sp.sorted, s.pair) + below(sk.sorted, s.key)) / 2; s.pPair = below(sp.sorted, s.pair); s.pKey = below(sk.sorted, s.key); });
        stars.sort((x, y) => y.z - x.z);
        // Percentil de cada chave em cada mapa (fração das chaves menos calmas do que ela).
        const sp0 = stats(pair), sk0 = stats(key);
        const pp = new Float32Array(total), pk = new Float32Array(total);
        for (let i = 0; i < total; i++) { pp[i] = below(sp0.sorted, pair[i]); pk[i] = below(sk0.sorted, key[i]); }
        SCORES = { pp, pk, stars, ms: Math.round(performance.now() - t0) };
        return SCORES;
    }

    /** Fração dos valores abaixo de v (= "mais calma do que x % das chaves"). */
    function below(sorted, v) {
        let lo = 0, hi = sorted.length;
        while (lo < hi) { const mid = (lo + hi) >> 1; sorted[mid] < v ? (lo = mid + 1) : (hi = mid); }
        return lo / sorted.length;
    }

    /**
     * As melhores chaves sem pares excluídos: pontuação = z no Impact terrain + z no Key map.
     * Entre as 4000 melhores, escolhe 10 com no máximo 3 números em comum; estrelas = os melhores pares não excluídos.
     */
    function bestMine(server, want = 10) {
        const S = keyScores(server);
        if (!S) return null;
        const { pp, pk } = S;
        const L = 4000;
        const heapV = new Float64Array(L), heapR = new Int32Array(L);
        let size = 0;
        const down = (i) => {
            for (;;) {
                const l = 2 * i + 1, rr = l + 1;
                let m = i;
                if (l < size && heapV[l] < heapV[m]) m = l;
                if (rr < size && heapV[rr] < heapV[m]) m = rr;
                if (m === i) return;
                [heapV[i], heapV[m]] = [heapV[m], heapV[i]];
                [heapR[i], heapR[m]] = [heapR[m], heapR[i]];
                i = m;
            }
        };
        for (let r = 0; r < pp.length; r++) {
            if (MINE.mask && MINE.mask[r]) continue;
            const z = (pp[r] + pk[r]) / 2;
            if (size < L) {
                let i = size++;
                heapV[i] = z; heapR[i] = r;
                while (i > 0) {
                    const p = (i - 1) >> 1;
                    if (heapV[p] <= heapV[i]) break;
                    [heapV[i], heapV[p]] = [heapV[p], heapV[i]];
                    [heapR[i], heapR[p]] = [heapR[p], heapR[i]];
                    i = p;
                }
            } else if (z > heapV[0]) {
                heapV[0] = z; heapR[0] = r;
                down(0);
            }
        }
        const cand = [...Array(size).keys()].map((i) => ({ rank: heapR[i], z: heapV[i] })).sort((x, y) => y.z - x.z);
        const out = [];
        for (const c of cand) {
            const nums = unrank(c.rank, 50, 5);
            if (out.some((o) => o.nums.filter((v) => nums.includes(v)).length > 3)) continue;
            out.push({ ...c, nums, pPair: pp[c.rank], pKey: pk[c.rank] });
            if (out.length >= want) break;
        }
        const starList = S.stars.filter((s) => !MINE.stars.has(pairId(...s.stars)));
        out.forEach((o, i) => { o.star = starList[i % starList.length]; });
        return out;
    }

    function bestTable(server) {
        const best = bestMine(server);
        if (!best) return '<p class="muted">The calm maps are not available: run the analysis in the backoffice first.</p>';
        const p = (v) => `calmer than ${Math.round(v * 100)}%`;
        return `<table class="euro-table mykeys-best"><tr><th>#</th><th>Key</th><th>Impact terrain</th><th>Key map</th><th>Stars</th><th title="Average of the two map percentiles, out of 100">Score</th><th>Pick</th></tr>`
            + best.map((o, i) => {
                const text = `${o.nums.join(' ')} + ${o.star.stars.join(' ')}`;
                const on = MINE.picked.some((k) => k.text === text);
                return `<tr data-key="${text}" data-rank="${o.rank}" class="${on ? 'on' : ''}"><td>${i + 1}</td>`
                    + `<td class="balls">${o.nums.map((v) => ball(v)).join('')}${o.star.stars.map((v) => ball(v, true)).join('')}</td>`
                    + `<td>${p(o.pPair)}</td><td>${p(o.pKey)} <small class="muted">#${o.rank.toLocaleString('en')}</small></td>`
                    + `<td>${p((o.star.pPair + o.star.pKey) / 2)}</td><td><b>${(o.z * 100).toFixed(2)}</b></td>`
                    + `<td><input type="checkbox" class="mykeys-pick" ${on ? 'checked' : ''} aria-label="Pick key ${i + 1}"></td></tr>`;
            }).join('') + '</table>'
            + `<p class="mykeys-picked">${pickedText()}</p>`;
    }

    const pickedText = () => (MINE.picked.length
        ? `Picked: <code>${MINE.picked.map((k) => k.text).join('  ·  ')}</code> <button type="button" class="terrain-reroll mykeys-copy">Copy</button> (shown in white on the maps)`
        : 'Tick keys to see them in white on the maps and copy them.');

    /** Chaves escolhidas, a branco, por cima dos mapas. */
    function drawPicked(ctx, m) {
        if (!MINE.picked.length) return;
        const t = m.type, D = t.display, cell = D / t.K;
        ctx.save();
        ctx.strokeStyle = '#ffffff';
        ctx.lineWidth = Math.max(1.5, D / 300);
        for (const k of MINE.picked) {
            const balls = t.star ? k.stars : k.nums;
            if (t.kind === 'pairs') {
                for (const [x, y] of pairs(balls)) {
                    ctx.beginPath();
                    ctx.arc((x - 0.5) * cell, (y - 0.5) * cell, cell * 0.45, 0, 2 * Math.PI);
                    ctx.stroke();
                }
            } else {
                const r = rankOf(balls, t.n);
                const cx = (r % t.K + 0.5) * cell, cy = (Math.floor(r / t.K) + 0.5) * cell;
                ctx.beginPath();
                ctx.arc(cx, cy, t.star ? cell * 0.4 : D / 60, 0, 2 * Math.PI);
                ctx.stroke();
            }
        }
        ctx.restore();
    }

    try { MINE.text = localStorage.getItem(MINE_STORE) || ''; } catch (e) { /* modo privado */ }

    /* ---------- Secções ---------- */

    let loading = null;
    const load = () => (loading ??= Promise.all([
        fetch(sections[0].dataset.src).then((r) => r.json()),
        fetch(sections[0].dataset.maps).then((r) => (r.ok ? r.json() : { maps: {} })).catch(() => ({ maps: {} })),
    ]));

    async function setup(root) {
        const $ = (s) => root.querySelector(s);
        let data, server;
        try {
            [data, server] = await load();
        } catch (e) {
            $('.terrain-status').textContent = 'Could not load the draws.';
            return;
        }
        const real = data.draws.map((r) => ({ date: r[0], nums: r.slice(1, 6), stars: r.slice(6, 8) }));
        const starFrom = data.star_from;

        const maps = [...root.querySelectorAll('canvas[data-map]')].map((canvas) => {
            const type = TYPES[canvas.dataset.map];
            const m = { name: canvas.dataset.map, type, canvas, field: new Field(type), server: server.maps[canvas.dataset.map] };
            canvas.width = canvas.height = type.display;
            m.ctx = canvas.getContext('2d');
            m.off = document.createElement('canvas');
            m.off.width = m.off.height = type.W;
            m.offCtx = m.off.getContext('2d');
            attachTip(m);
            return m;
        });

        const keysOf = (list) => ({
            nums: list.map((d) => ({ date: d.date, balls: d.nums })),
            stars: list.filter((d) => d.date >= starFrom).map((d) => ({ date: d.date, balls: d.stars })),
        });
        let sourceName = 'real';
        const setSource = (name) => {
            const k = keysOf(name === 'real' ? real : real.map((d) => ({ date: d.date, nums: pick(50, 5), stars: pick(12, 2) })));
            for (const m of maps) {
                m.steps = buildSteps(m.type, k[m.type.balls]);
                m.field.reset();
            }
            sourceName = name;
        };
        setSource('real');
        const main = maps.find((m) => !m.type.star) || maps[0];
        const starMap = maps.find((m) => m.type.star);

        const slider = $('.terrain-slider');
        const view = $('.terrain-view');
        const source = $('.terrain-source');
        const speed = $('.terrain-speed');
        const play = $('.terrain-play');
        const info = $('.terrain-info');
        slider.max = String(main.steps.length);
        slider.value = slider.max;
        let timer = null;

        const render = () => {
            const n = +slider.value;
            const last = main.steps[n - 1];
            const date = last ? last.date : '';
            const landing = view.value === 'landing' && sourceName === 'real';
            for (const m of maps) {
                const count = m === main ? n : m.steps.filter((s) => s.date <= date).length;
                m.field.advanceTo(m.steps, count);
                const D = m.type.display;
                if (landing && m.server) {
                    drawLanding(m.ctx, m, m.server);
                    drawEmpty(m.ctx, m);
                    drawMine(m.ctx, m);
                    drawPicked(m.ctx, m);
                    if (timer) {
                        const recent = m.steps.slice(Math.max(0, count - 5), count);
                        const lastStep = recent[recent.length - 1];
                        drawImpacts(m.ctx, m, lastStep && lastStep.date === date ? recent : []);
                        drawYear(m.ctx, m, date.slice(0, 4));
                    }
                    continue;
                }
                if (view.value === 'hits' && m.type.kind === 'rank' && !m.type.star) { // 2 milhões de chaves: um ponto por sorteio
                    drawHitDots(m.ctx, m, m.steps, count);
                } else {
                    view.value === 'hits' ? drawHitCells(m.offCtx, m.field) : drawRelief(m.offCtx, m.field);
                    m.ctx.imageSmoothingEnabled = view.value !== 'hits';
                    m.ctx.drawImage(m.off, 0, 0, D, D);
                }
                drawEmpty(m.ctx, m);
                if (view.value === 'hits') drawBands(m.ctx, m);
                const recent = m.steps.slice(Math.max(0, count - 5), count);
                const lastStep = recent[recent.length - 1];
                drawMine(m.ctx, m);
                drawPicked(m.ctx, m);
                drawImpacts(m.ctx, m, lastStep && lastStep.date === date ? recent : []);
                drawYear(m.ctx, m, timer && date ? date.slice(0, 4) : '');
            }
            if (landing && timer && last) {
                info.innerHTML = `<strong>Calm vs expected</strong> (final map, all draws) · impacts falling: <strong>${dateText(date)}</strong> · `
                    + last.balls.map((b) => ball(b)).join('');
                return;
            }
            if (landing) {
                info.innerHTML = '<strong>Calm vs expected</strong> (all draws): green = hit less than chance predicts, red = more. '
                    + 'White boxes mark the landing sites.';
                return;
            }
            const starStep = starMap && starMap.steps.filter((s) => s.date <= date).pop();
            const starNow = starStep && starStep.date === date;
            const rankText = (s) => (s && s.rank !== undefined ? ` <span class="muted">#${s.rank.toLocaleString('en')}</span>` : '');
            info.innerHTML = last
                ? `<strong>${sourceName === 'real' ? dateText(date) : 'Simulated draw ' + n}</strong> · draw ${n} of ${main.steps.length} · `
                + last.balls.map((b) => ball(b)).join('') + rankText(last)
                + (starNow ? ' ' + starStep.balls.map((b) => ball(b, true)).join('') + rankText(starStep) : '')
                + ` · impact radius <b>${fmt(last.r)}</b>` + (starNow ? ` / stars <b>${fmt(starStep.r)}</b>` : '')
                : 'Flat terrain: no draws yet.';
        };

        const stop = () => {
            cancelAnimationFrame(timer);
            timer = null;
            play.textContent = '▶ Replay';
            render();
        };
        const tick = () => {
            const n = Math.min(+slider.max, +slider.value + +speed.value);
            slider.value = String(n);
            render();
            if (n >= +slider.max) stop();
            else timer = requestAnimationFrame(tick);
        };
        const start = () => {
            if (+slider.value >= +slider.max) slider.value = '0';
            play.textContent = '❚❚ Pause';
            timer = requestAnimationFrame(tick);
        };
        play.addEventListener('click', () => (timer ? stop() : start()));
        slider.addEventListener('input', () => (timer ? stop() : render()));
        view.addEventListener('change', () => render());
        source.addEventListener('change', () => {
            if (timer) stop();
            setSource(source.value);
            render();
        });
        $('.terrain-reroll').addEventListener('click', () => {
            source.value = 'random';
            source.dispatchEvent(new Event('change'));
        });
        MINE.listeners.push(() => { if (!timer) render(); });
        const mineBox = $('.mykeys');
        if (mineBox) {
            const input = mineBox.querySelector('.mykeys-input'), err = mineBox.querySelector('.mykeys-error'), out = mineBox.querySelector('.mykeys-result');
            const show = () => {
                err.hidden = !MINE.errors.length;
                err.textContent = MINE.errors.join(' ');
                out.innerHTML = MINE.keys.length ? mineReport(real, starFrom, server.maps) : '';
            };
            MINE.listeners.push(show);
            input.value = MINE.text;
            let wait;
            input.addEventListener('input', () => { clearTimeout(wait); wait = setTimeout(() => setMine(input.value), 400); });
            out.addEventListener('click', (ev) => {
                const box = ev.target.closest('.mykeys-pick');
                if (box) {
                    const text = box.closest('tr').dataset.key;
                    MINE.picked = MINE.picked.filter((k) => k.text !== text);
                    if (box.checked) {
                        const [a, b] = text.split('+');
                        MINE.picked.push({ text, nums: a.trim().split(' ').map(Number), stars: b.trim().split(' ').map(Number) });
                    }
                    box.closest('tr').classList.toggle('on', box.checked);
                    out.querySelector('.mykeys-picked').innerHTML = pickedText();
                    MINE.listeners.forEach((f) => f !== show && f());
                }
                if (ev.target.closest('.mykeys-copy')) navigator.clipboard?.writeText(MINE.picked.map((k) => k.text).join('\n'));
            });
        }
        if (MINE.text && !MINE.keys.length && !MINE.errors.length) setMine(MINE.text);
        else if (mineBox) MINE.listeners.at(-1)();
        $('.terrain-status').hidden = true;
        $('.terrain-body').hidden = false;

        // A animação arranca sozinha a primeira vez que os mapas ficam visíveis (salvo quem pediu menos movimento).
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
            render();
        } else {
            slider.value = '0';
            render();
            const seen = new IntersectionObserver((entries) => {
                if (entries.some((e) => e.isIntersecting)) {
                    seen.disconnect();
                    if (!timer && +slider.value === 0) start();
                }
            }, { threshold: 0.4 });
            seen.observe($('.terrain-maps'));
        }
    }

    // Cada secção só carrega quando se aproxima do ecrã.
    for (const root of sections) {
        const io = new IntersectionObserver((entries) => {
            if (entries.some((e) => e.isIntersecting)) {
                io.disconnect();
                setup(root);
            }
        }, { rootMargin: '400px' });
        io.observe(root);
    }
})();
