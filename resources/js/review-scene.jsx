import { Card, Chip } from '@heroui/react';
import { useEffect, useRef } from 'preact/hooks';
import { FileCode2, GitMerge, ShieldCheck } from 'lucide-preact';

const width = 640;
const height = 500;
const duration = 4500;
const signals = [
    ['M20 128H119Q149 128 169 107L214 62H534Q555 62 569 46L595 18', '#bca3ff'],
    ['M95 474V435Q95 418 113 418H246Q276 418 296 440L327 472H469Q493 472 509 455L561 404H623', '#a38aff'],
    ['M7 337H56Q80 337 80 313V243Q80 219 61 200L30 169V151', '#83efd1'],
    ['M466 25H525Q546 25 546 46V97Q546 119 570 119H614V218Q614 243 590 252L569 262', '#83efd1'],
];

function animateSignals(stage, graph, canvas) {
    if (!window.IntersectionObserver || !window.ResizeObserver || navigator.connection?.saveData) return;

    const motion = matchMedia('(prefers-reduced-motion: reduce)');
    const frameInterval = 1000 / (navigator.hardwareConcurrency <= 4 ? 24 : 30);
    let visible = false;
    let frame = 0;
    let startedAt = 0;
    let drawnAt = 0;
    let context;
    let traces;

    function resize() {
        const ratio = Math.min(window.devicePixelRatio || 1, 1.5);
        canvas.width = Math.max(1, Math.round(stage.clientWidth * ratio));
        canvas.height = Math.max(1, Math.round(stage.clientHeight * ratio));
        context.setTransform(canvas.width / width, 0, 0, canvas.height / height, 0, 0);
    }

    function pause() {
        if (!frame) return;
        cancelAnimationFrame(frame);
        frame = 0;
        canvas.width = canvas.height = 1;
    }

    function draw(time) {
        if (!startedAt) startedAt = time;
        const elapsed = time - startedAt;
        if (elapsed >= duration) {
            pause();
            return;
        }
        frame = requestAnimationFrame(draw);
        if (time - drawnAt < frameInterval - 1) return;
        drawnAt = time;
        context.clearRect(0, 0, width, height);
        const fade = Math.min(1, elapsed / 350, (duration - elapsed) / 550);

        for (const { points, color, index } of traces) {
            const progress = (elapsed / (2800 + index * 260) + index * .22) % 1;
            const position = progress * (points.length - 1);
            const start = Math.floor(position);
            const fraction = position - start;
            const [x1, y1] = points[start];
            const [x2, y2] = points[start + 1];
            const x = x1 + (x2 - x1) * fraction;
            const y = y1 + (y2 - y1) * fraction;
            const opacity = fade * Math.min(1, progress * 12, (1 - progress) * 12);
            context.fillStyle = color;
            context.globalAlpha = opacity * .2;
            context.beginPath();
            context.arc(x, y, 8, 0, 2 * Math.PI);
            context.fill();
            context.globalAlpha = opacity;
            context.beginPath();
            context.arc(x, y, 3, 0, 2 * Math.PI);
            context.fill();
        }
    }

    function update() {
        if (!visible || document.hidden || motion.matches) {
            pause();
            return;
        }
        if (frame) return;
        context ??= canvas.getContext('2d');
        if (!context) return;
        traces ??= Array.from(graph.querySelectorAll('[data-signal]'), (path, index) => {
            const length = path.getTotalLength();
            const points = Array.from({ length: 72 }, (_, step) => {
                const { x, y } = path.getPointAtLength(length * step / 71);
                return [x, y];
            });
            return { points, index, color: signals[index][1] };
        });
        resize();
        startedAt = 0;
        drawnAt = 0;
        frame = requestAnimationFrame(draw);
    }

    const intersection = new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        update();
    });
    const sizing = new ResizeObserver(() => { if (frame) resize(); });
    intersection.observe(stage);
    sizing.observe(stage);
    document.addEventListener('visibilitychange', update);
    motion.addEventListener('change', update);

    return () => {
        pause();
        intersection.disconnect();
        sizing.disconnect();
        document.removeEventListener('visibilitychange', update);
        motion.removeEventListener('change', update);
    };
}

export function ReviewScene() {
    const stage = useRef(null);
    const graph = useRef(null);
    const canvas = useRef(null);
    useEffect(() => animateSignals(stage.current, graph.current, canvas.current), []);

    return <figure className="review-scene" data-theme="dark" ref={stage}>
        <figcaption className="scene-caption">
            <Chip size="sm" variant="secondary">
                <GitMerge size={15} aria-hidden="true" /><Chip.Label>Merge request !84</Chip.Label>
            </Chip>
            <span>Example review</span>
        </figcaption>
        <svg className="scene-network" ref={graph} viewBox={`0 0 ${width} ${height}`} preserveAspectRatio="none" fill="none" aria-hidden="true">
            <defs>
                <pattern id="scene-grid" width="24" height="24" patternUnits="userSpaceOnUse">
                    <circle cx="1" cy="1" r="1" fill="#b5a6ff" opacity=".27" />
                </pattern>
                <linearGradient id="scene-orbit" x2="1" y2="1">
                    <stop stopColor="#9671fa" stopOpacity=".12" /><stop offset=".5" stopColor="#ab8cfa" stopOpacity=".6" /><stop offset="1" stopColor="#66d9c3" stopOpacity=".23" />
                </linearGradient>
            </defs>
            <rect width={width} height={height} fill="url(#scene-grid)" />
            <g stroke="url(#scene-orbit)">
                <ellipse cx="320" cy="250" rx="287" ry="173" transform="rotate(-18 320 250)" />
                <ellipse cx="320" cy="250" rx="301" ry="163" transform="rotate(17 320 250)" strokeDasharray="3 8" />
                <ellipse cx="320" cy="250" rx="260" ry="204" transform="rotate(-35 320 250)" />
                <path d="M0 249H640M320 0V500" strokeDasharray="2 9" />
            </g>
            {signals.map(([path, color]) => <path key={path} d={path} data-signal="" stroke={color} strokeWidth="1.1" opacity=".43" />)}
            <g fill="#bba5fa">
                <circle cx="119" cy="128" r="3" /><circle cx="214" cy="62" r="3.5" /><circle cx="95" cy="435" r="4" />
                <circle cx="327" cy="472" r="3" /><circle cx="561" cy="404" r="3.5" />
            </g>
            <g fill="#83efd1">
                <circle cx="80" cy="243" r="3.5" /><circle cx="570" cy="119" r="3" /><circle cx="614" cy="218" r="3.5" />
            </g>
            <g stroke="#bba5fa" opacity=".64">
                <circle cx="214" cy="62" r="9" /><circle cx="561" cy="404" r="9" />
                <path d="M179 427v14m-7-7h14M442 81v14m-7-7h14M42 368v12m-6-6h12M594 316v14m-7-7h14" />
            </g>
        </svg>
        <canvas className="scene-signal-layer" ref={canvas} width="1" height="1" aria-hidden="true" />
        <Card className="scene-preview">
            <Card.Header className="scene-file"><FileCode2 size={16} aria-hidden="true" /><span>src/checkout.ts</span><small>Changed file</small></Card.Header>
            <pre className="scene-diff" aria-label="Example diff: the order ID was removed from a charge call"><code>
                <span className="scene-removed"><i aria-hidden="true">41</i><b>−</b> charge(order, order.id)</span>
                <span className="scene-added"><i aria-hidden="true">41</i><b>+</b> charge(order)</span>
            </code></pre>
            <Card.Footer className="scene-finding">
                <span className="scene-finding-icon"><ShieldCheck size={21} aria-hidden="true" /></span>
                <div><p>Verified finding</p><strong>A retry can charge an order twice.</strong><small>Evidence: retry handler and payment contract</small></div>
            </Card.Footer>
        </Card>
        <div className="scene-legend" aria-hidden="true"><span>01 / Pin</span><span>02 / Trace</span><span>03 / Verify</span></div>
    </figure>;
}
