import { expect, test } from '@playwright/test';
import { loginAdmin, SUPER_ADMIN } from '../helpers';

/** Il quadro sta nella pagina: le ultime colonne si leggono senza scorrere di lato. */
test('il quadro delle associazioni sta in una pagina da computer', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
    await page.goto('/associazioni/quadro');

    const tabella = page.getByRole('region', { name: 'Quadro delle associazioni' });
    await expect(tabella.getByRole('columnheader', { name: "Quote dell'anno da pagare" })).toBeVisible();
    expect(await tabella.evaluate((e) => e.scrollWidth - e.clientWidth)).toBeLessThanOrEqual(1);
});
