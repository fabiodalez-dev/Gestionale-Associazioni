import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, fixture, loginAdmin } from '../helpers';

/** I rimborsi online sono spenti in partenza e si accendono con l'avviso davanti. Nessun gateway viene chiamato. */

async function percorso(page: Page): Promise<void> {
    await loginAdmin(page);
    await page.goto('/impostazioni-pagamenti');
    const interruttore = page.locator('#rimborsiOnline');
    await expect(interruttore).not.toBeChecked();
    await expect(page.getByText('Non è ancora stato provato con conti veri.')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

    await interruttore.check();
    await page.getByRole('button', { name: 'Salva impostazioni' }).click();
    await expect(page.getByText('Impostazioni pagamenti salvate.')).toBeVisible();
    await expect(interruttore).toBeChecked();
    await page.goto('/rimborsi-eventi');
    await expect(page.getByText('oppure lo chiedi da qui al gateway')).toBeVisible();

    await page.goto('/impostazioni-pagamenti');
    await interruttore.uncheck();
    await page.getByRole('button', { name: 'Salva impostazioni' }).click();
    await expect(page.getByText('Impostazioni pagamenti salvate.')).toBeVisible();
    await expect(interruttore).not.toBeChecked();
    await page.goto('/rimborsi-eventi');
    await expect(page.getByText('oppure lo chiedi da qui al gateway')).toHaveCount(0);
}

test.describe('Rimborsi online', () => {
    test.beforeEach(() => {
        azzeraThrottle();
        fixture('configura-gateway');
    });

    test('da computer', async ({ page }) => percorso(page));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page);
    });
});
