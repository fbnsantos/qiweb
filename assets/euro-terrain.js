/*
 * Euromilhões — terreno de impactos.
 * Cada chave é um conjunto de pontos num mapa 2D: nos números, cada par ordenado (a, b) de bolas diferentes
 * (20 pontos num mapa 50×50); nas estrelas, (s1, s2) e (s2, s1) num mapa 12×12. Cada sorteio atinge o terreno
 * nesses pontos com uma cratera cujo raio é a distância mínima entre os pontos da chave atual e os da anterior.
 */
(() => {
    'use strict';
    const root = document.getElementById('terrain');
    if (!root) return;
    const $ = (s) => root.querySelector(s);
    const css = getComputedStyle(document.documentElement);
    const VOLT = css.getPropertyValue('--volt').trim() || '#c6f432';
    const MUTED = css.getPropertyValue('--muted').trim() || '#8a8f8d';
    const LINE = css.getPropertyValue('--line').trim() || '#2a2f2d';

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
    // Tabela de 256 cores pré-calculada (o relevo é redesenhado a cada imagem da animação).
    const LUT = new Float32Array(256 * 3);
    for (let i = 0; i < 256; i++) LUT.set(ramp(i / 255), i * 3);

    const pairs = (balls) => {
        const out = [];
        for (const a of balls) for (const b of balls) if (a !== b) out.push([a, b]);
        return out;
    };
    const minDist = (A, B) => {
        let m = Infinity;
        for (const [ax, ay] of A) for (const [bx, by] of B) {
            const d = Math.hypot(ax - bx, ay - by);
            if (d < m) m = d;
        }
        return m;
    };
    const pick = (K, k) => {
        const s = new Set();
        while (s.size < k) s.add(1 + Math.floor(Math.random() * K));
        return [...s].sort((a, b) => a - b);
    };

    /** Transforma uma lista de chaves em impactos: pontos + raio. O primeiro sorteio não tem anterior (raio 1). */
    function buildSteps(keys, cap) {
        const steps = [];
        let prev = null;
        for (const k of keys) {
            const pts = pairs(k.balls);
            const r = prev ? Math.min(minDist(pts, prev), cap) : 1;
            steps.push({ date: k.date, balls: k.balls, pts, r });
            prev = pts;
        }
        return steps;
    }

    class Field {
        constructor(K, scale, cap) {
            Object.assign(this, { K, s: scale, cap, W: K * scale });
            this.h = new Float32Array(this.W * this.W);
            this.hits = new Uint16Array(K * K);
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
        /** Põe o terreno no estado depois de `n` impactos (incremental quando avança). */
        advanceTo(steps, n) {
            if (n < this.count) this.reset();
            while (this.count < n) this.impact(steps[this.count]);
        }
    }

    function drawRelief(ctx, f) {
        const { W, h } = f;
        let lo = 0, hi = 0;
        for (let i = 0; i < h.length; i++) {
            if (h[i] < lo) lo = h[i];
            if (h[i] > hi) hi = h[i];
        }
        const flat = hi - lo < 1e-6; // terreno ainda intacto: planície
        const span = flat ? 1 : hi - lo;
        const img = ctx.createImageData(W, W);
        const d = img.data;
        const gain = W * 0.3 / span; // relevo relativo à profundidade total, para não saturar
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

    function drawHits(ctx, f) {
        const { K, s, W, hits } = f;
        let max = 1;
        for (const v of hits) if (v > max) max = v;
        ctx.fillStyle = '#0b0f0e';
        ctx.fillRect(0, 0, W, W);
        for (let y = 0; y < K; y++) for (let x = 0; x < K; x++) {
            const v = hits[y * K + x];
            if (!v) continue;
            const c = ramp(Math.sqrt(v / max));
            ctx.fillStyle = `rgb(${c[0] | 0},${c[1] | 0},${c[2] | 0})`;
            ctx.fillRect(x * s, y * s, s - (s > 6 ? 1 : 0), s - (s > 6 ? 1 : 0));
        }
    }

    /** Anéis dos impactos recentes: o mais recente a cheio, os anteriores a desvanecer. */
    function drawImpacts(ctx, f, recent) {
        recent.forEach((step, i) => {
            const age = recent.length - 1 - i;
            const R = Math.max(step.r, 0.5) * f.s;
            ctx.globalAlpha = Math.max(0.12, 1 - age * 0.22);
            ctx.strokeStyle = VOLT;
            ctx.lineWidth = age ? 1.5 : 2.5;
            for (const [x, y] of step.pts) {
                ctx.beginPath();
                ctx.arc((x - 0.5) * f.s, (y - 0.5) * f.s, R, 0, Math.PI * 2);
                ctx.stroke();
            }
        });
        ctx.globalAlpha = 1;
    }

    /** Vista "calmo vs esperado" (calculada no backoffice): verde = menos atingido do que o acaso, vermelho = mais. */
    function drawLanding(ctx, f, anomaly, key) {
        const { K, s, W } = f;
        const max = Math.max(...anomaly.map(Math.abs)) || 1;
        ctx.fillStyle = '#0b0f0e';
        ctx.fillRect(0, 0, W, W);
        for (let y = 0; y < K; y++) for (let x = 0; x < K; x++) {
            if (x === y) continue;
            const v = anomaly[y * K + x] / max;
            ctx.fillStyle = v >= 0 ? `rgba(198,244,50,${Math.abs(v).toFixed(3)})` : `rgba(229,83,75,${Math.abs(v).toFixed(3)})`;
            ctx.fillRect(x * s, y * s, s - (s > 6 ? 1 : 0), s - (s > 6 ? 1 : 0));
        }
        ctx.strokeStyle = '#ffffff';
        ctx.lineWidth = 2;
        for (const a of key) for (const b of key) {
            if (a === b) continue;
            ctx.strokeRect((a - 1) * s + 1, (b - 1) * s + 1, s - 2, s - 2);
        }
    }

    function drawYear(ctx, f, text) {
        if (!text) return;
        const size = Math.round(f.W / 9);
        ctx.font = `700 ${size}px ui-monospace, monospace`;
        ctx.textAlign = 'right';
        ctx.textBaseline = 'bottom';
        ctx.fillStyle = 'rgba(0,0,0,0.45)';
        ctx.fillText(text, f.W - 8 + 2, f.W - 6 + 2);
        ctx.fillStyle = 'rgba(255,255,255,0.85)';
        ctx.fillText(text, f.W - 8, f.W - 6);
    }

    const fmt = (v) => (Math.round(v * 100) / 100).toLocaleString('en');
    const ball = (v, star) => `<span class="ball${star ? ' star' : ''}">${v}</span>`;
    const dateText = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

    async function init() {
        let data;
        try {
            data = await (await fetch(root.dataset.src)).json();
        } catch (e) {
            $('.terrain-status').textContent = 'Could not load the draws.';
            return;
        }
        const server = JSON.parse(root.dataset.maps || '{}');
        const real = data.draws.map((r) => ({ date: r[0], nums: r.slice(1, 6), stars: r.slice(6, 8) }));
        const starFrom = data.star_from;

        const maps = {
            nums: { K: 50, scale: 8, star: false, anomaly: server.nums, key: server.landing || [] },
            stars: { K: 12, scale: 20, star: true, anomaly: server.stars, key: server.landing_stars || [] },
        };
        for (const [key, m] of Object.entries(maps)) {
            m.canvas = $(`canvas[data-map="${key}"]`);
            m.field = new Field(m.K, m.scale, 99);
            m.canvas.width = m.canvas.height = m.field.W;
            m.ctx = m.canvas.getContext('2d');
            m.canvas.addEventListener('mousemove', (ev) => {
                const b = m.canvas.getBoundingClientRect();
                const x = Math.min(m.K, 1 + Math.floor((ev.clientX - b.left) / b.width * m.K));
                const y = Math.min(m.K, 1 + Math.floor((ev.clientY - b.top) / b.height * m.K));
                const i = (y - 1) * m.K + x - 1;
                const calm = m.anomaly ? ` · ${m.anomaly[i] >= 0 ? 'calmer' : 'more bombarded'} than chance` : '';
                m.canvas.title = `(${x}, ${y}) — ${m.field.hits[i]} hits${calm}`;
            });
        }

        const keysOf = (list) => ({
            nums: list.map((d) => ({ date: d.date, balls: d.nums })),
            stars: list.filter((d) => d.date >= starFrom).map((d) => ({ date: d.date, balls: d.stars })),
        });
        const sources = {};
        const setSource = (name) => {
            const list = name === 'real' ? real : real.map((d) => ({ date: d.date, nums: pick(50, 5), stars: pick(12, 2) }));
            const k = keysOf(list);
            sources.nums = buildSteps(k.nums, 99);
            sources.stars = buildSteps(k.stars, 99);
            sources.name = name;
        };
        setSource('real');

        const slider = $('.terrain-slider');
        const view = $('.terrain-view');
        const source = $('.terrain-source');
        const speed = $('.terrain-speed');
        const play = $('.terrain-play');
        const info = $('.terrain-info');
        slider.max = String(sources.nums.length);
        slider.value = slider.max;

        const render = () => {
            const n = +slider.value;
            const last = sources.nums[n - 1];
            const date = last ? last.date : '';
            const starN = sources.stars.filter((s) => s.date <= date).length;
            const counts = { nums: n, stars: starN };
            const landing = view.value === 'landing' && sources.name === 'real';
            for (const [key, m] of Object.entries(maps)) {
                m.field.advanceTo(sources[key], counts[key]);
                if (landing && m.anomaly) {
                    drawLanding(m.ctx, m.field, m.anomaly, m.key);
                    continue;
                }
                view.value === 'hits' ? drawHits(m.ctx, m.field) : drawRelief(m.ctx, m.field);
                const recent = sources[key].slice(Math.max(0, counts[key] - 5), counts[key]);
                const lastStep = recent[recent.length - 1];
                drawImpacts(m.ctx, m.field, lastStep && lastStep.date === date ? recent : []);
                drawYear(m.ctx, m.field, timer && date ? date.slice(0, 4) : '');
            }
            if (landing) {
                info.innerHTML = '<strong>Calm vs expected</strong> (all draws): green = hit less than chance predicts, red = more. '
                    + 'Boxes mark the calmest key ' + maps.nums.key.map((b) => ball(b)).join('') + maps.stars.key.map((b) => ball(b, true)).join('');
                return;
            }
            const starStep = sources.stars[starN - 1];
            const starNow = starStep && starStep.date === date;
            info.innerHTML = last
                ? `<strong>${sources.name === 'real' ? dateText(date) : 'Simulated draw ' + n}</strong> · draw ${n} of ${sources.nums.length} · `
                + last.balls.map((b) => ball(b)).join('') + (starNow ? starStep.balls.map((b) => ball(b, true)).join('') : '')
                + ` · impact radius <b>${fmt(last.r)}</b>` + (starNow ? ` / stars <b>${fmt(starStep.r)}</b>` : '')
                : 'Flat terrain: no draws yet.';
        };

        let timer = null;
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
        slider.addEventListener('input', () => { if (timer) stop(); else render(); });
        view.addEventListener('change', () => { if (timer && view.value === 'landing') stop(); else render(); });
        source.addEventListener('change', () => {
            if (timer) stop();
            setSource(source.value);
            for (const m of Object.values(maps)) m.field.reset();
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

    // Só carrega os sorteios quando a secção se aproxima do ecrã.
    const io = new IntersectionObserver((entries) => {
        if (entries.some((e) => e.isIntersecting)) {
            io.disconnect();
            init();
        }
    }, { rootMargin: '400px' });
    io.observe(root);
})();
