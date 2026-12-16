// Carte des compétences : la voiture suit le tracé au défilement, avec une inertie douce.
const skillmap = document.querySelector<HTMLElement>('[data-skillmap]');
const mapPath = skillmap?.querySelector<SVGPathElement>('[data-map-path]');

if (skillmap && mapPath) {
    const stops = [...skillmap.querySelectorAll<SVGAElement>('[data-map-stop]')];
    const panels = [...skillmap.querySelectorAll<HTMLElement>('[data-map-panel]')];
    const stage = window.matchMedia('(prefers-reduced-motion: no-preference) and (width > 45rem)');
    const mobile = window.matchMedia('(width <= 45rem)');
    const list = skillmap.querySelector<HTMLElement>('.skillmap__panels');
    const toggles = panels.map((panel) => panel.querySelector<HTMLButtonElement>('[data-map-toggle]'));
    const clamp = (value: number, min: number, max: number): number => Math.min(Math.max(value, min), max);
    // Le dernier domaine est atteint avant la fin de la section épinglée : la dernière carte reste affichée un moment
    // au lieu de n'apparaître qu'au moment où l'on quitte la section.
    const TRAVEL_SHARE = 0.8;

    // Position de chaque arrêt le long du tracé (0 à 1), par le point d'échantillonnage le plus proche.
    const total = mapPath.getTotalLength();
    const samples = Array.from({ length: 400 }, (_, index) => {
        const point = mapPath.getPointAtLength((total * index) / 399);
        return { x: point.x, y: point.y, at: index / 399 };
    });
    const fractions = stops.map((stop) => {
        const x = Number(stop.dataset.x);
        const y = Number(stop.dataset.y);
        return samples.reduce((best, sample) =>
            Math.hypot(sample.x - x, sample.y - y) < Math.hypot(best.x - x, best.y - y) ? sample : best,
        ).at;
    });
    const first = fractions[0] ?? 0;
    const last = fractions[fractions.length - 1] ?? 1;

    let smoothed = 0;
    let visible = false;
    let running = false;

    const apply = (progress: number): void => {
        const length = first + (last - first) * progress;
        skillmap.style.setProperty('--p', length.toFixed(4));
        let active = 0;
        fractions.forEach((fraction, index) => {
            if (fraction <= length + 0.003) {
                active = index;
            }
        });
        stops.forEach((stop, index) => {
            stop.classList.toggle('is-active', index === active);
            stop.classList.toggle('is-passed', index < active);
        });
        panels.forEach((panel, index) => {
            panel.classList.toggle('is-active', index === active);
            panel.classList.toggle('is-passed', index < active);
        });
    };

    const target = (): number => {
        const rect = skillmap.getBoundingClientRect();
        const range = (rect.height - window.innerHeight) * TRAVEL_SHARE;
        return range > 0 ? clamp(-rect.top / range, 0, 1) : 1;
    };

    const tick = (): void => {
        if (!visible || !stage.matches) {
            running = false;
            return;
        }
        smoothed += (target() - smoothed) * 0.12;
        apply(smoothed);
        requestAnimationFrame(tick);
    };

    const start = (): void => {
        if (!running && visible && stage.matches) {
            running = true;
            requestAnimationFrame(tick);
        }
    };

    // Mobile (≤ 45rem) : plus de scène épinglée. Une route verticale, une carte repliable par domaine ;
    // le tracé rouge avance avec le défilement et allume les étapes au passage (le pointillé gris continue après) ;
    // toucher une étape l'ouvre. Avec « réduire les animations », le tracé s'arrête à l'étape ouverte.
    let opened = 0;
    let lastDone = -1;
    let settling = false;
    let settleToken = 0;

    const fillRoute = (): void => {
        const last = panels[panels.length - 1];
        if (!list || !last) {
            return;
        }
        const node = parseFloat(getComputedStyle(document.documentElement).fontSize) * 2;
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const current = panels[opened];
        const probe = reduced ? (current ? current.offsetTop + node : 0) : window.innerHeight * 0.6 - list.getBoundingClientRect().top;
        const reach = clamp(probe, 0, last.offsetTop + node);
        list.style.setProperty('--route-fill', `${Math.max(reach - node, 0)}px`);
        panels.forEach((panel) => panel.classList.toggle('is-done', panel.offsetTop + node <= reach + 1));

        // Quand la route atteint un point en descendant, sa carte se déplie vers le bas. Les cartes déjà lues restent
        // ouvertes : rien ne se replie au-dessus, la page ne bouge pas sous le doigt et aucune correction de défilement
        // ne vient casser l'inertie du geste (c'était la cause des à-coups sur téléphone). En remontant, rien ne change.
        const doneIndex = panels.reduce((best, panel, index) => (panel.classList.contains('is-done') ? index : best), -1);
        if (doneIndex === lastDone) {
            return;
        }
        const reached = doneIndex > lastDone;
        lastDone = doneIndex;
        if (!settling && !reduced && reached && doneIndex >= 0 && !panels[doneIndex]?.classList.contains('is-open')) {
            revealPanel(doneIndex);
        }
    };

    // Déplie une carte sans refermer les autres (ouverture au défilement).
    const revealPanel = (index: number): void => {
        opened = index;
        panels[index]?.classList.add('is-open');
        toggles[index]?.setAttribute('aria-expanded', 'true');
    };

    // Ouvre une carte sans que la page saute : le bord haut de la carte courante reste fixe à l'écran pendant toute
    // l'animation (les cartes au-dessus se replient, la carte courante se déploie vers le bas), image après image.
    // Même avec « réduire les animations », la mise en page se met à jour une image plus tard : on garde la main quelques images.
    const SETTLE_MS = 450;
    const SETTLE_REDUCED_MS = 120;
    const openPanel = (index: number): void => settle(index >= 0 ? index : opened, () => setOpened(index));

    // Referme une seule carte (les autres, ouvertes au défilement, restent dépliées).
    const closePanel = (index: number): void =>
        settle(index, () => {
            panels[index]?.classList.remove('is-open');
            toggles[index]?.setAttribute('aria-expanded', 'false');
            if (opened === index) {
                opened = -1;
            }
            fillRoute();
        });

    const settle = (anchorIndex: number, change: () => void): void => {
        const anchor = panels[anchorIndex];
        const reference = anchor?.getBoundingClientRect().top ?? 0;
        const hold = (): void => {
            const shift = (anchor?.getBoundingClientRect().top ?? 0) - reference;
            if (Math.abs(shift) > 0.25) {
                window.scrollBy({ top: shift, behavior: 'instant' });
            }
        };
        settling = true;
        change();
        hold();
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const started = performance.now();
        const token = ++settleToken;
        const step = (now: number): void => {
            if (token !== settleToken) {
                return;
            }
            hold();
            if (now - started < (reduced ? SETTLE_REDUCED_MS : SETTLE_MS) && mobile.matches) {
                requestAnimationFrame(step);
                return;
            }
            settling = false;
            fillRoute();
        };
        requestAnimationFrame(step);
    };

    // En remontant, les cartes ouvertes qui sortent de l'écran par le bas se replient, de la dernière vers la première.
    // Elles sont entièrement sous l'écran : leur repli ne déplace rien de visible, donc ni saut ni correction de
    // défilement, et l'élan du geste est préservé. Avec « réduire les animations », rien ne s'ouvre ni ne se replie seul.
    let lastScrollY = window.scrollY;
    const foldBelow = (): void => {
        const y = window.scrollY;
        const goingUp = y < lastScrollY;
        lastScrollY = y;
        if (!goingUp || settling || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        for (let index = panels.length - 1; index >= 0; index -= 1) {
            const panel = panels[index];
            if (!panel || panel.getBoundingClientRect().top <= window.innerHeight) {
                break;
            }
            if (panel.classList.contains('is-open')) {
                panel.classList.remove('is-open');
                toggles[index]?.setAttribute('aria-expanded', 'false');
                if (opened === index) {
                    opened = -1;
                }
            }
        }
    };

    let routeFrame = false;
    const scheduleRoute = (): void => {
        if (routeFrame) {
            return;
        }
        routeFrame = true;
        requestAnimationFrame(() => {
            routeFrame = false;
            foldBelow();
            fillRoute();
        });
    };

    const setOpened = (index: number): void => {
        opened = index;
        panels.forEach((panel, position) => {
            panel.classList.toggle('is-open', position === index);
            toggles[position]?.setAttribute('aria-expanded', String(position === index));
        });
        fillRoute();
    };

    const enableRoute = (): void => {
        skillmap.dataset.accordion = 'true';
        skillmap.style.removeProperty('--p');
        panels.forEach((panel) => panel.classList.remove('is-active', 'is-passed'));
        toggles.forEach((toggle) => toggle?.removeAttribute('disabled'));
        setOpened(Math.min(opened, panels.length - 1));
        window.addEventListener('scroll', scheduleRoute, { passive: true });
    };

    const disableRoute = (): void => {
        delete skillmap.dataset.accordion;
        window.removeEventListener('scroll', scheduleRoute);
        list?.style.removeProperty('--route-fill');
        panels.forEach((panel, position) => {
            panel.classList.remove('is-open', 'is-done');
            toggles[position]?.setAttribute('aria-expanded', 'true');
        });
        toggles.forEach((toggle) => toggle?.setAttribute('disabled', ''));
    };

    list?.addEventListener('click', (event) => {
        const toggle = (event.target as HTMLElement).closest<HTMLButtonElement>('[data-map-toggle]');
        const index = toggle ? toggles.indexOf(toggle) : -1;
        if (!mobile.matches || index < 0) {
            return;
        }
        if (panels[index]?.classList.contains('is-open')) {
            closePanel(index);
        } else {
            openPanel(index);
        }
    });

    if (list && 'ResizeObserver' in window) {
        new ResizeObserver(() => {
            if (mobile.matches) {
                fillRoute();
            }
        }).observe(list);
    }

    const reset = (): void => {
        if (mobile.matches) {
            enableRoute();
            return;
        }
        disableRoute();
        if (stage.matches) {
            smoothed = target();
            apply(smoothed);
        } else {
            skillmap.style.removeProperty('--p');
            stops.forEach((stop, index) => {
                stop.classList.toggle('is-active', index === 0);
                stop.classList.remove('is-passed');
            });
            panels.forEach((panel) => {
                panel.classList.add('is-active');
                panel.classList.remove('is-passed');
            });
        }
        start();
    };

    new IntersectionObserver(
        (entries) => {
            visible = entries.some((entry) => entry.isIntersecting);
            start();
        },
        { rootMargin: '200px 0px' },
    ).observe(skillmap);
    stage.addEventListener('change', reset);
    mobile.addEventListener('change', reset);
    reset();

    // Un clic sur un arrêt fait défiler jusqu'au point où la voiture l'atteint.
    stops.forEach((stop, index) => {
        stop.addEventListener('click', (event) => {
            if (!stage.matches) {
                return;
            }
            event.preventDefault();
            const progress = last > first ? ((fractions[index] ?? first) - first) / (last - first) : 0;
            const top = window.scrollY + skillmap.getBoundingClientRect().top + progress * (skillmap.offsetHeight - window.innerHeight) * TRAVEL_SHARE;
            window.scrollTo({ top, behavior: 'smooth' });
        });
    });
}
