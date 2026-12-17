import { expect, test, type Page } from '@playwright/test';

// Accordéon des compétences (mobile) : ouvrir une étape ne fait jamais sauter la page.
// Le bord haut de l'étape qui vient de s'ouvrir doit rester au même endroit à l'écran pendant toute l'animation.
test.use({ viewport: { width: 375, height: 812 }, hasTouch: true });

const TOLERANCE = 3;

async function prepare(page: Page, reducedMotion: 'reduce' | 'no-preference'): Promise<void> {
    await page.emulateMedia({ reducedMotion });
    // Le modèle 3D (chargé en arrière-plan) change la hauteur de la page en cours de route : hors sujet ici.
    await page.route('**/*.glb', (route) => route.abort());
    // Le chargeur plein écran (qui intercepte les touchers) ne doit jamais s'afficher.
    await page.addInitScript(() => sessionStorage.setItem('loaded', '1'));
    await page.goto('/fr');
    await page.waitForLoadState('load');
    // La page (sections chargées en différé) doit avoir fini de changer de hauteur avant de mesurer.
    await page.waitForFunction(
        () =>
            new Promise<boolean>((resolve) => {
                const height = document.documentElement.scrollHeight;
                setTimeout(() => resolve(document.documentElement.scrollHeight === height), 1500);
            }),
        undefined,
        { timeout: 30_000, polling: 'raf' },
    );
    await page.locator('.skillmap__panels').scrollIntoViewIfNeeded();
    // Les ouvertures automatiques déclenchées par ce premier défilement doivent être terminées.
    await page.waitForFunction(
        () =>
            new Promise<boolean>((resolve) => {
                const state = (): string => [...document.querySelectorAll('[data-map-panel]')].map((panel) => panel.className).join('|') + Math.round(window.scrollY);
                const before = state();
                setTimeout(() => resolve(state() === before), 1500);
            }),
        undefined,
        { timeout: 30_000, polling: 'raf' },
    );

    // À chaque ouverture, on suit le bord haut de la nouvelle étape ouverte pendant 700 ms et on garde le pire écart.
    await page.evaluate(() => {
        const panels = [...document.querySelectorAll<HTMLElement>('[data-map-panel]')];
        const w = window as unknown as { __opens: { index: number; drift: number }[] };
        w.__opens = [];
        let session = 0;
        const track = (panel: HTMLElement, index: number): void => {
            const current = ++session;
            const reference = panel.getBoundingClientRect().top;
            const record = { index, drift: 0 };
            w.__opens.push(record);
            const started = performance.now();
            const frame = (now: number): void => {
                if (current !== session) {
                    return;
                }
                record.drift = Math.max(record.drift, Math.abs(panel.getBoundingClientRect().top - reference));
                if (now - started < 700) {
                    requestAnimationFrame(frame);
                }
            };
            requestAnimationFrame(frame);
        };
        new MutationObserver((records) => {
            for (const record of records) {
                const target = record.target as HTMLElement;
                if (target.classList.contains('is-open') && !(record.oldValue ?? '').includes('is-open')) {
                    track(target, panels.indexOf(target));
                }
            }
        }).observe(document.querySelector('.skillmap__panels') as Element, { subtree: true, attributes: true, attributeFilter: ['class'], attributeOldValue: true });
    });
}

const opens = (page: Page): Promise<{ index: number; drift: number }[]> =>
    page.evaluate(() => (window as unknown as { __opens: { index: number; drift: number }[] }).__opens.map((open) => ({ ...open })));

for (const reducedMotion of ['no-preference', 'reduce'] as const) {
    test(`toucher une étape ne fait pas sauter la page (${reducedMotion})`, async ({ page }) => {
        await prepare(page, reducedMotion);
        // Une étape fermée visible à l'écran. Le défilement peut en avoir ouvert plusieurs : si aucune étape fermée
        // n'est visible, on referme d'abord une étape ouverte visible, puis on mesure sa réouverture.
        const pick = await page.evaluate(() => {
            const panels = [...document.querySelectorAll<HTMLElement>('[data-map-panel]')];
            const visible = (panel: HTMLElement): boolean => panel.getBoundingClientRect().top > 70 && panel.getBoundingClientRect().top < innerHeight - 120;
            const closed = panels.findIndex((panel) => !panel.classList.contains('is-open') && visible(panel));
            return closed >= 0 ? { index: closed, open: false } : { index: panels.findIndex(visible), open: true };
        });
        const index = pick.index;
        expect(index).toBeGreaterThanOrEqual(0);

        // locator.tap() attend que le bouton soit stable et visible avant de toucher : plus fiable qu'un tap par coordonnées calculées avant.
        const toggle = page.locator('[data-map-toggle]').nth(index);
        if (pick.open) {
            const openBox = await toggle.boundingBox();
            await toggle.tap({ position: { x: 24, y: Math.round((openBox?.height ?? 0) / 2) } });
            await expect(toggle).toHaveAttribute('aria-expanded', 'false');
            await page.waitForTimeout(800);
            await page.evaluate(() => {
                (window as unknown as { __opens: unknown[] }).__opens.length = 0;
            });
        }
        const box = await toggle.boundingBox();
        expect(box).not.toBeNull();
        await toggle.tap({ position: { x: 24, y: Math.round((box?.height ?? 0) / 2) } });
        await page.waitForTimeout(1000);

        const recorded = await opens(page);
        expect(recorded.map((open) => open.index)).toContain(index);
        for (const open of recorded) {
            expect(open.drift, `étape ${open.index}`).toBeLessThanOrEqual(TOLERANCE);
        }
    });
}

test("l'ouverture automatique au défilement ne fait pas sauter la page", async ({ page }) => {
    await prepare(page, 'no-preference');
    // Défilement vers le bas par paliers (instantanés, pour ne pas mélanger le mouvement du doigt avec la mesure) :
    // plusieurs étapes s'ouvrent l'une après l'autre ; on attend la fin de chaque animation.
    for (let step = 0; step < 12; step += 1) {
        await page.evaluate(() => window.scrollBy({ top: 200, behavior: 'instant' }));
        await page.waitForTimeout(850);
    }

    const recorded = await opens(page);
    expect(recorded.length).toBeGreaterThanOrEqual(1);
    for (const open of recorded) {
        expect(open.drift, `étape ${open.index}`).toBeLessThanOrEqual(TOLERANCE);
    }
});

// En remontant, les cartes qui sortent par le bas se replient (de la dernière à la première) sans faire sauter
// ce qui est à l'écran : un élément visible ne bouge que du pas de défilement demandé, à 375 et à 320 px.
for (const width of [375, 320]) {
    test(`descendre puis remonter replie les cartes sans saut (${width} px)`, async ({ page }) => {
        await page.setViewportSize({ width, height: width === 320 ? 640 : 812 });
        await prepare(page, 'no-preference');
        const result = await page.evaluate(async () => {
            const list = document.querySelector('.skillmap__panels') as HTMLElement;
            const panels = [...list.querySelectorAll<HTMLElement>('[data-map-panel]')];
            const openCount = (): number => panels.filter((panel) => panel.classList.contains('is-open')).length;
            const frame = (): Promise<number> => new Promise((resolve) => requestAnimationFrame(resolve));
            const visible = (): HTMLElement | undefined =>
                [...list.querySelectorAll<HTMLElement>('h3')].find((el) => {
                    const top = el.getBoundingClientRect().top;
                    return top > 60 && top < innerHeight - 60;
                });
            let worst = 0;
            const move = async (delta: number): Promise<void> => {
                const el = visible();
                const before = el?.getBoundingClientRect().top ?? 0;
                const y0 = window.scrollY;
                window.scrollBy({ top: delta, behavior: 'instant' });
                const started = performance.now();
                while (performance.now() - started < 600) {
                    await frame();
                    if (el) {
                        worst = Math.max(worst, Math.abs(el.getBoundingClientRect().top - before - (y0 - window.scrollY)));
                    }
                }
            };
            for (let step = 0; step < 14; step += 1) {
                await move(200);
            }
            const openedDown = openCount();
            const folds: number[] = [];
            new MutationObserver((records) => {
                for (const record of records) {
                    const target = record.target as HTMLElement;
                    if ((record.oldValue ?? '').includes('is-open') && !target.classList.contains('is-open')) {
                        folds.push(panels.indexOf(target));
                    }
                }
            }).observe(list, { subtree: true, attributes: true, attributeFilter: ['class'], attributeOldValue: true });
            // Remonter jusqu'à ce que toute la liste soit passée sous l'écran (les cartes sont courtes avec peu de compétences).
            for (let step = 0; step < 40 && list.getBoundingClientRect().top <= innerHeight; step += 1) {
                await move(-200);
            }
            return { worst, openedDown, folds };
        });
        expect(result.openedDown).toBeGreaterThanOrEqual(2);
        expect(result.folds.length).toBeGreaterThanOrEqual(1);
        // De la dernière vers la première.
        expect(result.folds).toEqual([...result.folds].sort((a, b) => b - a));
        expect(result.worst).toBeLessThanOrEqual(TOLERANCE);
    });
}
