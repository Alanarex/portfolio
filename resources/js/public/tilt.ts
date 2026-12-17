// Inclinaison 3D vers le curseur ([data-tilt]), avec reflet via --tilt-x / --tilt-y.
// Désactivée sur écran tactile et quand l'utilisateur réduit les animations.
const MAX_DEG = 10;

const canTilt = window.matchMedia('(hover: hover) and (pointer: fine)').matches
    && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;

if (canTilt) {
    document.querySelectorAll<HTMLElement>('[data-tilt]').forEach((el) => {
        let frame = 0;

        el.addEventListener('pointermove', (event) => {
            const rect = el.getBoundingClientRect();
            const x = (event.clientX - rect.left) / rect.width - 0.5;
            const y = (event.clientY - rect.top) / rect.height - 0.5;
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => {
                el.classList.add('is-tilting');
                el.style.setProperty('--tilt-rx', `${(-y * MAX_DEG * 2).toFixed(2)}deg`);
                el.style.setProperty('--tilt-ry', `${(x * MAX_DEG * 2).toFixed(2)}deg`);
                el.style.setProperty('--tilt-x', `${((x + 0.5) * 100).toFixed(1)}%`);
                el.style.setProperty('--tilt-y', `${((y + 0.5) * 100).toFixed(1)}%`);
            });
        });

        el.addEventListener('pointerleave', () => {
            cancelAnimationFrame(frame);
            el.classList.remove('is-tilting');
            el.style.setProperty('--tilt-rx', '0deg');
            el.style.setProperty('--tilt-ry', '0deg');
        });
    });
}
