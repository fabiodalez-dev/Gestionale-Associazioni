import { expect, test, type Locator, type Page } from '@playwright/test';
import { SUPER_ADMIN, azzeraThrottle, fixture, loginAdmin } from '../helpers';

/** Il menu tiene la posizione (#155) e le finestre lunghe scorrono (#156). */

const posizioneMenu = (page: Page) => page.locator('#mainSidebar').evaluate((menu) => menu.scrollTop);

/** Dentro l'area visibile, senza farla scorrere come farebbe un click. */
async function dentro(elemento: Locator, area: { y: number; height: number }): Promise<void> {
    const box = await elemento.boundingBox();
    expect(box).not.toBeNull();
    expect(box!.y).toBeGreaterThanOrEqual(area.y - 1);
    expect(box!.y + box!.height).toBeLessThanOrEqual(area.y + area.height + 1);
}

async function voceAttivaVisibile(page: Page): Promise<void> {
    await dentro(page.locator('#mainSidebar .nav-link.active:visible').last(), (await page.locator('#mainSidebar').boundingBox())!);
}

async function finestraScorre(page: Page, id: string): Promise<void> {
    const finestra = page.locator(id);
    await expect(finestra).toBeVisible();
    // Fine dell'animazione di apertura
    await expect.poll(() => finestra.locator('.modal-dialog').evaluate((d) => getComputedStyle(d).transform)).toBe('none');
    const schermo = { y: 0, height: page.viewportSize()!.height };
    const corpo = finestra.locator('.modal-body');

    await dentro(finestra.locator('.modal-header'), schermo);
    await dentro(finestra.locator('.modal-footer button[type="submit"]'), schermo);
    const scorso = await corpo.evaluate((c) => {
        c.scrollTop = c.scrollHeight;
        return c.scrollTop;
    });
    expect(scorso).toBeGreaterThan(0);
    await dentro(finestra.locator('.modal-header'), schermo);
    await dentro(finestra.locator('.modal-footer button[type="submit"]'), schermo);
}

test.describe('Menu laterale e finestre', () => {
    test.beforeEach(() => azzeraThrottle());

    test('il menu resta dov\'era e mostra la voce attiva', async ({ page }) => {
        const violazioni: string[] = [];
        page.on('console', (m) => {
            if (/Content Security Policy/i.test(m.text())) violazioni.push(m.text());
        });
        await page.setViewportSize({ width: 1280, height: 500 });
        await loginAdmin(page);
        await page.goto('/quote');

        // Posizione intermedia: la voce Quote resta visibile ma non in cima
        const menu = page.locator('#mainSidebar');
        const prima = await menu.evaluate((m) => {
            const voce = m.querySelector<HTMLElement>('a.nav-link[href$="/quote"]')!;
            m.scrollTop += voce.getBoundingClientRect().top - m.getBoundingClientRect().top - 120;
            return m.scrollTop;
        });
        expect(prima).toBeGreaterThan(50);
        expect(prima).toBeLessThan(await menu.evaluate((m) => m.scrollHeight - m.clientHeight - 50));

        await menu.locator('a.nav-link[href$="/quote"]').click();
        await page.waitForLoadState('load');
        expect(Math.abs((await posizioneMenu(page)) - prima)).toBeLessThanOrEqual(3);
        await voceAttivaVisibile(page);

        // Arrivando da un indirizzo, con il menu in cima, la voce va in vista
        await menu.evaluate((m) => { m.scrollTop = 0; });
        await page.goto('/configurazioni');
        await voceAttivaVisibile(page);
        // Voce dentro un gruppo: il gruppo si apre da solo
        await page.goto('/modelli-delibera');
        await voceAttivaVisibile(page);
        expect(await page.evaluate(() => window.scrollY)).toBe(0);
        expect(violazioni).toEqual([]);
    });

    test('su telefono il menu si riapre sulla voce attiva', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 600 });
        await loginAdmin(page);
        await page.goto('/quote');
        await page.locator('#sidebarToggle').click();
        await expect(page.locator('#mainSidebar')).toHaveClass(/show/);
        await expect(page.locator('#mainSidebar .nav-link.active:visible').last()).toBeInViewport();
        await voceAttivaVisibile(page);
    });

    for (const [nome, schermo] of Object.entries({ basso: { width: 1280, height: 420 }, telefono: { width: 390, height: 560 } })) {
        test(`le finestre lunghe scorrono: schermo ${nome}`, async ({ page }) => {
            const riunione = fixture<{ riunione_id: string }>('crea-riunione', { titolo: `Finestra ${Date.now()}` });
            await page.setViewportSize(schermo);
            await loginAdmin(page);
            await page.goto('/riunioni');
            await page.locator('[data-bs-target="#riunioneModal"]').first().click();
            await finestraScorre(page, '#riunioneModal');
            await page.goto(`/riunioni/${riunione.riunione_id}`);
            await page.locator('[data-bs-target="#riunioneEditModal"]').first().click();
            await finestraScorre(page, '#riunioneEditModal');

            await page.context().clearCookies();
            await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
            await page.goto('/associazioni');
            await page.locator('article.assoc-card', { hasText: 'Associazione Spenta' }).locator('a[title="Modifica"]').click();
            await finestraScorre(page, '#modalAssociazione');
        });
    }
});
