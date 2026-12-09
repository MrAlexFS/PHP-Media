'use strict';

/**
 * «Моя волна»: интерактивный 2D Canvas-визуализатор.
 *
 * 5 режимов: Pulse, Spectrum, Ghost, Grid, Chaos.
 * Подключается к существующему <audio> плеера, поэтому не создаёт
 * второй медиапоток и не ломает WaveSurfer/Range-стриминг.
 *
 * Публичный API (используется player.js):
 *   WaveVisualizer.attach(audioEl)
 *   WaveVisualizer.start()
 *   WaveVisualizer.stop()
 */
(function () {
    const MODES = ['pulse', 'spectrum', 'ghost', 'grid', 'chaos'];
    const STORAGE_KEY = 'mediateka_wave_vis_mode';
    const BANDS = 96;
    const WAVE_POINTS = 2048;
    const GRID_ROWS = 56;
    const GRID_COLS = 64;
    const ACCENT = '255,59,92';
    const CYAN = '63,208,255';
    const BACKGROUND = '#06060a';

    function isLightTheme() {
        return document.documentElement.getAttribute('data-theme') === 'light';
    }

    function clearCanvas(ctx, N, R) {
        if (isLightTheme()) {
            ctx.clearRect(0, 0, N, R);
            return;
        }

        ctx.fillStyle = BACKGROUND;
        ctx.fillRect(0, 0, N, R);
    }

    const state = {
        audio: null,
        canvas: null,
        ctx: null,
        container: null,

        audioCtx: null,
        source: null,
        analyser: null,
        splitter: null,
        analyserL: null,
        analyserR: null,
        stereoGain: null,
        graphAttempted: false,
        graphReady: false,
        fallback: false,
        silentFrames: 0,

        freq: null,
        timeBytes: null,
        timeBytesL: null,
        timeBytesR: null,

        v: new Float32Array(BANDS),
        x: new Float32Array(WAVE_POINTS),
        S: 0,
        T: 0,
        time: 0,

        mode: 'pulse',
        running: false,
        raf: 0,
        lastTs: 0,
        lightTheme: null,

        width: 0,
        height: 0,
        dpr: 1,

        grid: new Float32Array(GRID_ROWS * GRID_COLS),
        gridRow: 0,

        controlsBound: false,
        visibilityBound: false,
        resizeBound: false,
        resumeBound: false,
        resizeObserver: null
    };

    function loadMode() {        try {
            const stored = localStorage.getItem(STORAGE_KEY);

            if (stored && MODES.indexOf(stored) !== -1) {
                return stored;
            }
        } catch (error) {
            // localStorage может быть недоступен
        }

        return 'pulse';
    }

    function saveMode(mode) {
        try {
            localStorage.setItem(STORAGE_KEY, mode);
        } catch (error) {
            // ignore
        }
    }

    function updateButtons() {
        document.querySelectorAll('.vis-btn[data-vis]').forEach(function (button) {
            button.classList.toggle('active', button.dataset.vis === state.mode);
        });
    }

    function bindControls() {
        const controls = document.getElementById('waveVisControls');

        if (!controls) return;

        if (!state.controlsBound) {
            controls.addEventListener('click', function (event) {
                const button = event.target.closest('.vis-btn[data-vis]');

                if (!button) return;

                const mode = button.dataset.vis;

                if (MODES.indexOf(mode) === -1) return;

                state.mode = mode;
                saveMode(mode);
                updateButtons();

                if (state.ctx) {
                    state.ctx.clearRect(0, 0, state.width, state.height);
                }
            });

            state.controlsBound = true;
        }

        updateButtons();
    }

    function resize() {
        const canvas = state.canvas;

        if (!canvas) return;

        const rect = canvas.getBoundingClientRect();
        const width = Math.max(1, Math.round(rect.width));
        const height = Math.max(1, Math.round(rect.height));

        if (width < 2 || height < 2) return;

        const dpr = Math.min(window.devicePixelRatio || 1, 2);

        if (width === state.width && height === state.height && dpr === state.dpr) {
            return;
        }

        state.width = width;
        state.height = height;
        state.dpr = dpr;

        canvas.width = Math.round(width * dpr);
        canvas.height = Math.round(height * dpr);

        const ctx = canvas.getContext('2d');

        if (ctx) {
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
        }

        state.ctx = ctx;
    }

    /**
     * Один AudioContext/MediaElementSource на <audio>.
     * Повторное подключение переиспользует уже созданный граф.
     */
    function ensureGraph() {
        if (state.graphAttempted) {
            if (state.audioCtx && state.audioCtx.state === 'suspended') {
                state.audioCtx.resume().catch(function () {});
            }

            return;
        }

        state.graphAttempted = true;

        const audio = state.audio;

        if (!audio) return;

        const shared = window.__waveAudioGraph;

        if (shared && shared.audio === audio) {
            state.audioCtx = shared.ctx;
            state.source = shared.source;
            state.analyser = shared.analyser;
            state.splitter = shared.splitter || null;
            state.analyserL = shared.analyserL || null;
            state.analyserR = shared.analyserR || null;
            state.stereoGain = shared.stereoGain || null;
            state.graphReady = true;
            prepareBuffers();

            if (state.audioCtx.state === 'suspended') {
                state.audioCtx.resume().catch(function () {});
            }

            return;
        }

        const Ctx = window.AudioContext || window.webkitAudioContext;

        if (!Ctx) {
            state.fallback = true;
            return;
        }

        try {
            const ctx = new Ctx();
            const source = ctx.createMediaElementSource(audio);
            const analyser = ctx.createAnalyser();

            analyser.fftSize = 4096;
            analyser.smoothingTimeConstant = 0.82;

            source.connect(analyser);
            analyser.connect(ctx.destination);

            let splitter = null;
            let analyserL = null;
            let analyserR = null;
            let stereoGain = null;

            // Для Chaos: раздельные L/R для векторскопа.
            try {
                splitter = ctx.createChannelSplitter(2);
                analyserL = ctx.createAnalyser();
                analyserR = ctx.createAnalyser();
                analyserL.fftSize = 2048;
                analyserR.fftSize = 2048;
                analyserL.smoothingTimeConstant = 0.8;
                analyserR.smoothingTimeConstant = 0.8;

                source.connect(splitter);
                splitter.connect(analyserL, 0);
                splitter.connect(analyserR, 1);

                // AnalyserNode обрабатывается только в активном пути
                // до destination. Нулевой gain исключает двойной звук.
                stereoGain = ctx.createGain();
                stereoGain.gain.value = 0;
                analyserL.connect(stereoGain);
                analyserR.connect(stereoGain);
                stereoGain.connect(ctx.destination);
            } catch (splitterError) {
                splitter = null;
                analyserL = null;
                analyserR = null;
                stereoGain = null;
            }

            state.audioCtx = ctx;
            state.source = source;
            state.analyser = analyser;
            state.splitter = splitter;
            state.analyserL = analyserL;
            state.analyserR = analyserR;
            state.stereoGain = stereoGain;
            state.graphReady = true;

            window.__waveAudioGraph = {
                audio: audio,
                ctx: ctx,
                source: source,
                analyser: analyser,
                splitter: splitter,
                analyserL: analyserL,
                analyserR: analyserR,
                stereoGain: stereoGain
            };

            prepareBuffers();

            if (ctx.state === 'suspended') {
                ctx.resume().catch(function () {});
            }
        } catch (error) {
            // Например, HTMLMediaElement already connected в другом месте
            // или браузер запретил CORS-чтение. Включаем мягкий fallback.
            console.warn('Wave visualizer audio graph:', error && error.message);
            state.fallback = true;
        }
    }

    function prepareBuffers() {
        if (!state.analyser) return;

        state.freq = new Uint8Array(state.analyser.frequencyBinCount);
        state.timeBytes = new Uint8Array(state.analyser.fftSize);

        if (state.analyserL) {
            state.timeBytesL = new Uint8Array(state.analyserL.fftSize);
        }

        if (state.analyserR) {
            state.timeBytesR = new Uint8Array(state.analyserR.fftSize);
        }
    }

    function isPaused() {
        const audio = state.audio;

        return !audio || audio.paused || audio.ended || audio.readyState < 2;
    }

    /**
     * Подготовка кадровых данных:
     *  v — 96 логарифмических полос 20 Гц…20 кГц, 0..1
     *  S — сглаженный бас (первые 18 полос)
     *  T — общая энергия
     *  x — нормализованная осциллограмма -1..1
     */
    function readAudio() {
        const paused = isPaused();
        const audio = state.audio;

        state.time += 1 / 60;

        if (state.analyser && !state.fallback) {
            if (!paused) {
                state.analyser.getByteFrequencyData(state.freq);
                state.analyser.getByteTimeDomainData(state.timeBytes);

                if (state.analyserL && state.timeBytesL) {
                    state.analyserL.getByteTimeDomainData(state.timeBytesL);
                }

                if (state.analyserR && state.timeBytesR) {
                    state.analyserR.getByteTimeDomainData(state.timeBytesR);
                }
            } else {
                state.freq.fill(0);
                state.timeBytes.fill(128);

                if (state.timeBytesL) state.timeBytesL.fill(128);
                if (state.timeBytesR) state.timeBytesR.fill(128);
            }
        }

        if (!paused && state.analyser && !state.fallback) {
            const nyquist = state.audioCtx.sampleRate / 2;
            const maxFreq = Math.min(20000, nyquist);
            const minFreq = 20;
            const binCount = state.analyser.frequencyBinCount;
            const ratio = maxFreq / minFreq;

            for (let i = 0; i < BANDS; i += 1) {
                const f0 = minFreq * Math.pow(ratio, i / BANDS);
                const f1 = minFreq * Math.pow(ratio, (i + 1) / BANDS);
                const b0 = Math.max(1, Math.min(binCount - 1,
                    Math.floor((f0 / nyquist) * binCount)));
                const b1 = Math.max(b0 + 1, Math.min(binCount,
                    Math.ceil((f1 / nyquist) * binCount)));

                let sum = 0;

                for (let b = b0; b < b1; b += 1) {
                    sum += state.freq[b];
                }

                const raw = (sum / Math.max(1, b1 - b0)) / 255;

                state.v[i] = 0.6 * state.v[i] + 0.4 * raw;
            }

            let bassRaw = 0;

            for (let i = 0; i < 18; i += 1) {
                bassRaw += state.v[i];
            }

            bassRaw /= 18;
            state.S = 0.8 * state.S + 0.2 * bassRaw;

            let total = 0;

            for (let i = 0; i < BANDS; i += 1) {
                total += state.v[i];
            }

            state.T = 0.8 * state.T + 0.2 * (total / BANDS);

            const source = state.timeBytes;

            for (let i = 0; i < WAVE_POINTS; i += 1) {
                state.x[i] = (source[i] - 128) / 128;
            }
        } else {
            // Пауза или недоступный анализ: плавное затухание.
            for (let i = 0; i < BANDS; i += 1) {
                state.v[i] *= 0.9;
            }

            state.S *= 0.9;
            state.T *= 0.9;

            for (let i = 0; i < WAVE_POINTS; i += 1) {
                state.x[i] *= 0.9;
            }

            // Fallback: лёгкая имитация волн, если браузер не дал доступ
            // к частотам (CORS) или граф не создался.
            if (!paused && state.fallback) {
                for (let i = 0; i < BANDS; i += 1) {
                    const raw = 0.08
                        + 0.07 * Math.sin(state.time * 1.2 + i * 0.24)
                        + 0.04 * Math.cos(state.time * 0.7 + i * 0.11);

                    state.v[i] = 0.6 * state.v[i] + 0.4 * Math.max(0, raw);
                }

                state.S = 0.8 * state.S + 0.2 * 0.18;
                state.T = 0.8 * state.T + 0.2 * 0.1;

                for (let i = 0; i < WAVE_POINTS; i += 1) {
                    state.x[i] = Math.sin(state.time * 2 + i * 0.06) * 0.12;
                }
            }
        }

        // Fallback-детект: играет, а анализатор молчит.
        if (!paused && state.analyser && !state.fallback) {
            let level = 0;

            for (let i = 0; i < BANDS; i += 1) {
                level += state.v[i];
            }

            if (level < 0.0001) {
                state.silentFrames += 1;

                if (state.silentFrames > 120) {
                    state.fallback = true;
                }
            } else {
                state.silentFrames = 0;
            }
        }

        // Обновляем историю для Grid (64 симметричные точки).
        const rowOffset = state.gridRow * GRID_COLS;

        for (let col = 0; col < GRID_COLS; col += 1) {
            const l = 2 * Math.abs(col / (GRID_COLS - 1) - 0.5);
            const smooth = l * l * (3 - 2 * l);
            const index = Math.min(BANDS - 1, Math.floor(l * (BANDS - 1)));

            state.grid[rowOffset + col] = state.v[index] * smooth;
        }

        state.gridRow = (state.gridRow + 1) % GRID_ROWS;
    }

    // ==================== РЕЖИМЫ ====================

    function drawPulse(ctx, N, R) {
        clearCanvas(ctx, N, R);

        const cx = N / 2;
        const cy = R / 2;
        const a = 0.16 * Math.min(N, R);
        const pulse = a * (1 + 1.4 * state.S);

        const glow = ctx.createRadialGradient(cx, cy, 0, cx, cy, 2.4 * pulse);
        glow.addColorStop(0, 'rgba(' + ACCENT + ',' + (0.28 + 0.5 * state.T) + ')');
        glow.addColorStop(0.5, 'rgba(' + ACCENT + ',' + (0.06 + 0.18 * state.S) + ')');
        glow.addColorStop(1, 'rgba(' + ACCENT + ',0)');

        ctx.fillStyle = glow;
        ctx.beginPath();
        ctx.arc(cx, cy, 2.4 * pulse, 0, Math.PI * 2);
        ctx.fill();

        // На светлом фоне добавляем деликатные «дышащие» кольца,
        // чтобы композиция оставалась живой даже в паузе/загрузке.
        if (isLightTheme()) {
            const idleAlpha = state.T < 0.03 ? 0.14 : 0.05;

            for (let ring = 0; ring < 5; ring += 1) {
                const radius = a * (1.22 + ring * 0.34)
                    + Math.sin(state.time * 0.7 + ring) * 6;

                ctx.beginPath();
                ctx.arc(cx, cy, Math.max(2, radius), 0, Math.PI * 2);
                ctx.lineWidth = 1.1;
                ctx.strokeStyle = 'rgba(225,29,72,' + idleAlpha + ')';
                ctx.stroke();
            }
        }

        ctx.lineWidth = 2;

        for (let r = 0; r < BANDS; r += 1) {
            const angle = (r / BANDS) * Math.PI * 2;
            const o = pulse + 6;
            const c = o + state.v[r] * a * 2.2;
            const hue = 348 - 40 * state.v[r];
            const lightness = 55 + 20 * state.v[r];
            const alpha = 0.35 + 0.6 * state.v[r];

            ctx.strokeStyle = 'hsla(' + hue + ',100%,' + lightness + '%,' + alpha + ')';
            ctx.beginPath();
            ctx.moveTo(cx + Math.cos(angle) * o, cy + Math.sin(angle) * o);
            ctx.lineTo(cx + Math.cos(angle) * c, cy + Math.sin(angle) * c);
            ctx.stroke();
        }
    }

    function drawSpectrum(ctx, N, R) {
        clearCanvas(ctx, N, R);

        const base = 0.82 * R;
        const step = N / BANDS;

        for (let e = 0; e < BANDS; e += 1) {
            const r = state.v[e];
            const n = r * R * 0.62;
            const x = e * step;
            const width = 0.76 * step;

            const gradient = ctx.createLinearGradient(0, base - n, 0, base);
            gradient.addColorStop(0, 'hsla(348,80%,20%,0.15)');
            gradient.addColorStop(1, 'hsla(348,100%,62%,0.95)');

            ctx.fillStyle = gradient;
            ctx.fillRect(x + 0.12 * step, base - n, width, n);

            ctx.fillStyle = 'hsla(348,100%,62%,' + (0.06 + 0.12 * r) + ')';
            ctx.fillRect(x + 0.12 * step, base, width, 0.4 * n);

            const peakColor = isLightTheme() ? '8,145,178' : CYAN;
            const peakAlpha = isLightTheme()
                ? 0.5 + 0.45 * r
                : 0.4 + 0.5 * r;
            ctx.fillStyle = 'rgba(' + peakColor + ',' + peakAlpha + ')';
            ctx.fillRect(x + 0.12 * step, base - n - 2, width, 2);
        }
    }

    function drawGhost(ctx, N, R) {
        ctx.fillStyle = isLightTheme()
            ? 'rgba(244,246,251,0.22)'
            : 'rgba(6,6,10,0.2)';
        ctx.fillRect(0, 0, N, R);

        for (let t = 0; t < 3; t += 1) {
            const offset = R / 2 + (t - 1) * 18 * (1 + state.S);
            const amplitude = R * 0.4;

            ctx.beginPath();

            for (let px = 0; px < N; px += 1) {
                const index = Math.min(
                    WAVE_POINTS - 1,
                    Math.floor((px / Math.max(1, N - 1)) * (WAVE_POINTS - 1))
                );
                const y = offset + state.x[index] * amplitude;

                if (px === 0) ctx.moveTo(px, y);
                else ctx.lineTo(px, y);
            }

            if (t === 1) {
                ctx.strokeStyle = 'rgba(' + ACCENT + ',0.38)';
                ctx.lineWidth = 2;
            } else {
                const light = isLightTheme();

                if (light) {
                    ctx.strokeStyle = 'rgba(8,145,178,' + (0.55 - 0.1 * t) + ')';
                    ctx.lineWidth = 1.2;
                } else {
                    ctx.strokeStyle = 'rgba(' + CYAN + ',' + (0.5 - 0.12 * t) + ')';
                    ctx.lineWidth = 1;
                }
            }

            ctx.stroke();
        }
    }

    function drawGrid(ctx, N, R) {
        clearCanvas(ctx, N, R);

        const horizon = 0.33 * R;
        const bottom = 1.08 * R;

        // Свечение горизонта, реагирующее на бас.
        const sky = ctx.createLinearGradient(0, horizon - 22, 0, horizon + 22);
        sky.addColorStop(0, 'rgba(' + ACCENT + ',0)');
        sky.addColorStop(0.5, 'rgba(' + ACCENT + ',' + (0.16 + 0.4 * state.S) + ')');
        sky.addColorStop(1, 'rgba(' + ACCENT + ',0)');

        ctx.fillStyle = sky;
        ctx.fillRect(0, horizon - 22, N, 44);

        for (let e = 0; e < GRID_ROWS; e += 1) {
            const p = e / (GRID_ROWS - 1);
            const perspective = Math.pow(p, 1.9);
            const y = horizon + (bottom - horizon) * perspective;
            const row = ((state.gridRow + e) % GRID_ROWS) * GRID_COLS;
            const points = [];

            for (let col = 0; col < GRID_COLS; col += 1) {
                const value = state.grid[row + col];
                const x = (col / (GRID_COLS - 1)) * N;
                const wave = value * R * 0.12 * (1 - perspective * 0.45);

                points.push([x, y - wave]);
            }

            if (!isLightTheme()) {
                const fade = ctx.createLinearGradient(0, y, 0, R);
                fade.addColorStop(0, 'rgba(6,6,10,0.05)');
                fade.addColorStop(1, 'rgba(6,6,10,0.86)');

                ctx.beginPath();
                points.forEach(function (point, index) {
                    if (index === 0) ctx.moveTo(point[0], point[1]);
                    else ctx.lineTo(point[0], point[1]);
                });
                ctx.lineTo(N, R);
                ctx.lineTo(0, R);
                ctx.closePath();
                ctx.fillStyle = fade;
                ctx.fill();
            }

            const valueAvg = state.grid[row + Math.floor(GRID_COLS / 2)];
            const hue = 348;
            const lightness = 45 + 40 * Math.min(1, valueAvg * 4);
            const alpha = 0.22 + 0.7 * Math.min(1, valueAvg * 5);
            const lineWidth = 0.8 + 1.9 * Math.min(1, valueAvg * 5);

            ctx.beginPath();
            points.forEach(function (point, index) {
                if (index === 0) ctx.moveTo(point[0], point[1]);
                else ctx.lineTo(point[0], point[1]);
            });
            ctx.strokeStyle = 'hsla(' + hue + ',100%,' + lightness + '%,' + alpha + ')';
            ctx.lineWidth = lineWidth;
            ctx.stroke();
        }
    }

    function drawChaos(ctx, N, R) {
        clearCanvas(ctx, N, R);

        const cx = N / 2;
        const cy = R / 2;
        const n = 0.42 * Math.min(N, R);

        ctx.strokeStyle = 'rgba(' + ACCENT + ',0.12)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(cx, cy - n);
        ctx.lineTo(cx + n, cy);
        ctx.lineTo(cx, cy + n);
        ctx.lineTo(cx - n, cy);
        ctx.closePath();
        ctx.stroke();

        const left = !state.fallback ? state.timeBytesL : null;
        const right = !state.fallback ? state.timeBytesR : null;
        const mono = !state.fallback ? state.timeBytes : null;
        const points = WAVE_POINTS;

        for (let i = 0; i < points; i += 1) {
            const l = left
                ? (left[i] - 128) / 128
                : (mono ? (mono[i] - 128) / 128 : state.x[i]);
            const r = right
                ? (right[i] - 128) / 128
                : (mono ? (mono[i] - 128) / 128 : state.x[i]);

            const dx = (l - r) * 0.75 * n;
            const dy = -(l + r) * 0.75 * n;
            const energy = Math.min(1, (Math.abs(l) + Math.abs(r)) * 0.8);
            const g = 2 + 3.2 * state.T;
            const lightness = 50 + 30 * energy;
            const alpha = 0.4 + 0.6 * energy;

            ctx.fillStyle = 'hsla(348,100%,' + lightness + '%,' + alpha + ')';
            ctx.fillRect(cx + dx - g / 2, cy + dy - g / 2, g, g);
        }
    }

    function draw() {
        const ctx = state.ctx;

        if (!ctx) return;

        const light = isLightTheme();

        if (state.lightTheme !== light) {
            ctx.clearRect(0, 0, state.width, state.height);
            state.lightTheme = light;
        }

        switch (state.mode) {
            case 'spectrum':
                drawSpectrum(ctx, state.width, state.height);
                break;
            case 'ghost':
                drawGhost(ctx, state.width, state.height);
                break;
            case 'grid':
                drawGrid(ctx, state.width, state.height);
                break;
            case 'chaos':
                drawChaos(ctx, state.width, state.height);
                break;
            default:
                drawPulse(ctx, state.width, state.height);
                break;
        }
    }

    function frame(timestamp) {
        if (!state.running) return;

        if (document.hidden) {
            state.raf = 0;
            return;
        }

        state.raf = window.requestAnimationFrame(frame);

        if (!state.ctx || state.width < 2 || state.height < 2) {
            return;
        }

        state.lastTs = timestamp;

        readAudio();
        draw();
    }

    function startLoop() {
        if (!state.running || document.hidden || state.raf) return;

        state.raf = window.requestAnimationFrame(frame);
    }

    function bindVisibility() {
        if (state.visibilityBound) return;

        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                if (state.raf) {
                    window.cancelAnimationFrame(state.raf);
                    state.raf = 0;
                }

                return;
            }

            if (state.running) {
                startLoop();
            }
        });

        state.visibilityBound = true;
    }

    function bindResize() {
        if (state.resizeBound) return;

        const target = state.container || state.canvas;

        if (!target) return;

        if (typeof window.ResizeObserver !== 'undefined') {
            state.resizeObserver = new window.ResizeObserver(function () {
                resize();
            });
            state.resizeObserver.observe(target);
        } else {
            window.addEventListener('resize', resize);
        }

        state.resizeBound = true;
    }

    const WaveVisualizer = {
        attach: function (audioElement) {
            if (!audioElement) return;

            state.audio = audioElement;
            state.mode = loadMode();

            if (!state.resumeBound) {
                const resume = function () {
                    if (state.audioCtx && state.audioCtx.state === 'suspended') {
                        state.audioCtx.resume().catch(function () {});
                    }
                };

                document.addEventListener('pointerdown', resume, { passive: true });
                state.resumeBound = true;
            }
        },

        start: function (canvasId) {
            state.canvas = document.getElementById(canvasId || 'myWaveVisualizer');

            if (!state.canvas || !state.audio) return;

            state.container = state.canvas.parentElement;
            state.ctx = state.canvas.getContext('2d');
            state.mode = loadMode();

            bindControls();
            bindVisibility();
            bindResize();

            resize();
            ensureGraph();

            saveMode(state.mode);

            state.running = true;
            startLoop();
        },

        stop: function () {
            state.running = false;

            if (state.raf) {
                window.cancelAnimationFrame(state.raf);
                state.raf = 0;
            }
        },

        getMode: function () {
            return state.mode;
        },

        setMode: function (mode) {
            if (MODES.indexOf(mode) === -1) return;

            state.mode = mode;
            saveMode(mode);
            updateButtons();

            if (state.ctx) {
                state.ctx.clearRect(0, 0, state.width, state.height);
            }
        }
    };

    window.WaveVisualizer = WaveVisualizer;
})();
