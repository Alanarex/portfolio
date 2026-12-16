import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import path from 'node:path';

const captureDirectory = path.resolve('storage/playwright/captures');

test.beforeAll(async () => {
    await mkdir(captureDirectory, { recursive: true });
});

test('essential landing and project content works without JavaScript', async ({ browser }) => {
    const context = await browser.newContext({
        javaScriptEnabled: false,
        viewport: { width: 1440, height: 1000 },
    });
    const page = await context.newPage();

    await page.goto('/fr');
    await expect(page.locator('h1')).toContainText('Développeur PHP / Laravel');
    await expect(page.getByRole('heading', { name: 'Projets à la une' })).toBeVisible();
    await expect(page.locator('a[href="#projets"]').first()).toBeVisible();
    await expect(page.getByRole('textbox', { name: 'Nom' })).toBeVisible();

    await page.goto('/fr/projects');
    await expect(page.getByRole('heading', { name: 'Projets', exact: true })).toBeVisible();
    const projectLink = page.getByRole('link', { name: 'Handicapacité' }).first();
    await expect(projectLink).toBeVisible();

    await projectLink.click();
    await expect(page).toHaveURL(/\/fr\/projects\/handicapacite$/);
    await expect(page.locator('h1')).toHaveText('Handicapacité');
    await expect(page.getByRole('heading', { name: 'Contexte' })).toBeVisible();

    await context.close();
});

test.describe('accessibility audit', () => {
    // Entry and scroll animations are mid-transition for axe otherwise; reduced motion shows the final state.
    test.use({ reducedMotion: 'reduce' });

test('keyboard flow and audited public pages meet WCAG A/AA rules', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });

    for (const url of ['/fr', '/fr/projects', '/fr/projects/handicapacite', '/fr/privacy', '/fr/legal']) {
        await page.goto(url);
        await page.keyboard.press('Tab');
        await expect(page.getByRole('link', { name: 'Aller au contenu principal' })).toBeFocused();

        const results = await new AxeBuilder({ page })
            .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
            .analyze();
        expect(results.violations, `${url} accessibility violations`).toEqual([]);
    }
});

});

test('contact submission and privacy information work without exposing the recipient', async ({ page }) => {
    await page.goto('/fr');
    await expect(page.locator('body')).not.toContainText('contact@example.test');
    await page.getByRole('textbox', { name: 'Nom' }).fill('Camille Martin');
    await page.getByRole('textbox', { name: 'E-mail' }).fill('camille@example.test');
    await page.getByRole('textbox', { name: 'Objet (facultatif)' }).fill('Projet Laravel');
    await page.getByRole('textbox', { name: 'Message' }).fill('Bonjour, je souhaite discuter d’un projet Laravel accessible.');
    await page.getByRole('button', { name: 'Envoyer le message' }).click();
    // Sent in place: the form gives way to a confirmation panel recapping the message, no reload.
    const sent = page.locator('[data-contact-sent]');
    await expect(sent).toBeVisible();
    await expect(sent).toContainText('bien été envoyé');
    await expect(sent).toContainText('Projet Laravel');
    await expect(page).toHaveURL(/\/fr$/);
    await expect(page.locator('body')).not.toContainText('contact@example.test');

    await page.getByRole('link', { name: 'Confidentialité' }).click();
    await expect(page).toHaveURL(/\/fr\/privacy$/);
    await expect(page.getByRole('heading', { name: 'Mesure d’audience' })).toBeVisible();
});

test('light, dark, desktop, and mobile implementation captures render', async ({ browser }) => {
    const desktopContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const desktop = await desktopContext.newPage();
    await desktop.goto('/fr');
    await desktop.screenshot({
        path: path.join(captureDirectory, 'home-light-desktop.png'),
        fullPage: true,
    });
    await desktop.locator('#contact').screenshot({
        path: path.join(captureDirectory, 'contact-light-desktop.png'),
    });
    await desktop.locator('[data-theme-toggle]').click();
    await expect(desktop.locator('html')).toHaveAttribute('data-theme', /^(dark|light)$/);
    await desktop.screenshot({
        path: path.join(captureDirectory, 'home-dark-desktop.png'),
        fullPage: true,
    });
    await desktop.goto('/fr/projects');
    await desktop.screenshot({
        path: path.join(captureDirectory, 'projects-dark-desktop.png'),
        fullPage: true,
    });
    await desktop.goto('/fr/projects/handicapacite');
    await desktop.screenshot({
        path: path.join(captureDirectory, 'case-study-dark-desktop.png'),
        fullPage: true,
    });
    await desktopContext.close();

    const mobileContext = await browser.newContext({ viewport: { width: 390, height: 844 } });
    const mobile = await mobileContext.newPage();
    await mobile.goto('/fr');
    // En mobile, la navigation passe dans la feuille ouverte par le bouton burger.
    await expect(mobile.getByRole('button', { name: 'Ouvrir le menu' })).toBeVisible();
    await mobile.getByRole('button', { name: 'Ouvrir le menu' }).click();
    await expect(mobile.getByRole('navigation', { name: 'Navigation principale' }).last()).toBeVisible();
    await mobile.keyboard.press('Escape');
    await mobile.screenshot({
        path: path.join(captureDirectory, 'home-light-mobile.png'),
        fullPage: true,
    });
    await mobile.goto('/fr/projects');
    await mobile.screenshot({
        path: path.join(captureDirectory, 'projects-light-mobile.png'),
        fullPage: true,
    });
    await mobile.goto('/fr/privacy');
    await mobile.screenshot({
        path: path.join(captureDirectory, 'privacy-light-mobile.png'),
        fullPage: true,
    });
    await mobileContext.close();
});

test('SEO markup: site name, icons and navigation structured data are served', async ({ page, request }) => {
    for (const locale of ['fr', 'en']) {
        await page.goto(`/${locale}`);
        const graph = JSON.parse((await page.locator('script[type="application/ld+json"]').first().textContent()) ?? '{}')['@graph'];
        const site = graph.find((node: { '@type': string }) => node['@type'] === 'WebSite');
        expect(site.name).toBe('Alaa Khalil');
        expect(site.alternateName).toContain('alaakhalil.dev');
        expect(graph.filter((node: { '@type': string }) => node['@type'] === 'SiteNavigationElement').length).toBeGreaterThanOrEqual(4);
        await expect(page.locator('meta[property="og:site_name"]')).toHaveAttribute('content', 'Alaa Khalil');
        await expect(page.locator('link[rel="icon"][sizes="48x48"]')).toHaveCount(1);
    }

    for (const path of ['/favicon.ico', '/favicons/favicon-48x48.png', '/robots.txt', '/sitemap.xml']) {
        const response = await request.get(path, { maxRedirects: 0 });
        expect(response.status(), path).toBe(200);
    }
    const sitemap = await (await request.get('/sitemap.xml')).text();
    expect(sitemap).toContain('/fr/projects/handicapacite');
});
