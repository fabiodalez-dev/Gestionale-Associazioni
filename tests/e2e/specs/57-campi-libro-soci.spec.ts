import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, emailUnica, fixture, loginAdmin } from '../helpers';

/** «Scegli i campi» per l'export del libro soci (#207). */

async function percorso(page: Page, prefisso: string): Promise<void> {
    fixture('crea-socio-con-tessera', { email: emailUnica(prefisso) });
    await loginAdmin(page);
    await page.goto('/libro-soci');

    await page.getByRole('button', { name: 'Scegli i campi' }).click();
    const pannello = page.locator('#campiLibro');
    await expect(pannello).toBeVisible();
    const avviso = pannello.locator('#avvisoCessati');

    // L'avviso compare solo quando mancano tutti e due
    await pannello.getByLabel('Stato', { exact: true }).uncheck();
    await expect(avviso).toBeHidden();
    await pannello.getByLabel('Data e tipo di cessazione').uncheck();
    await expect(avviso).toBeVisible();

    for (const [pulsante, estensione] of [['PDF con questi campi', 'pdf|zip'], ['Excel con questi campi', 'xlsx']]) {
        const scaricamento = page.waitForEvent('download');
        await pannello.getByRole('button', { name: pulsante }).click();
        expect((await scaricamento).suggestedFilename()).toMatch(new RegExp(`^libro-soci-estratto-\\d{8}\\.(${estensione})$`));
    }

    // La scelta non si ricorda
    await page.reload();
    await page.getByRole('button', { name: 'Scegli i campi' }).click();
    await expect(pannello.getByLabel('Stato', { exact: true })).toBeChecked();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test.describe('Campi dell\'export del libro soci', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'campi-libro'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'campi-libro-tel');
    });
});
