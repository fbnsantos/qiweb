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
            canvas.addEventListener('mousemove', (ev) => {
                const b = canvas.getBoundingClientRect();
                const x = Math.min(type.K, 1 + Math.floor((ev.clientX - b.left) / b.width * type.K));
                const y = Math.min(type.K, 1 + Math.floor((ev.clientY - b.top) / b.height * type.K));
                const hits = m.field.hits[(y - 1) * type.K + x - 1];
                if (type.kind === 'rank') {
                    const rank = (y - 1) * type.K + x - 1;
                    canvas.title = rank < type.total
                        ? `Key #${rank.toLocaleString('en')}: ${unrank(rank, type.n, type.k).join(' ')} — drawn ${hits}×`
                        : 'No key here (the square has more cells than keys)';
                } else {
                    canvas.title = `(${x}, ${y}) — ${hits} hits`;
                }
            });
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
                drawImpacts(m.ctx, m, lastStep && lastStep.date === date ? recent : []);
                drawYear(m.ctx, m, timer && date ? date.slice(0, 4) : '');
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
            if (view.value === 'landing') view.value = 'relief';
            if (+slider.value >= +slider.max) slider.value = '0';
            play.textContent = '❚❚ Pause';
            timer = requestAnimationFrame(tick);
        };
        play.addEventListener('click', () => (timer ? stop() : start()));
        slider.addEventListener('input', () => (timer ? stop() : render()));
        view.addEventListener('change', () => (timer && view.value === 'landing' ? stop() : render()));
        source.addEventListener('change', () => {
            if (timer) stop();
            setSource(source.value);
            render();
        });
        $('.terrain-reroll').addEventListener('click', () => {
            source.value = 'random';
            source.dispatchEvent(new Event('change'));
        });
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
