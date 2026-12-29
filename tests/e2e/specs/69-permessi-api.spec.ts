import { expect, test } from '@playwright/test';
import { loginAdmin } from '../helpers';

/** La griglia dei permessi sta nella finestra: «Scrittura» si raggiunge senza scorrere di lato. */
test('i permessi di una chiave API si scelgono senza scorrere di lato', async ({ page }) => {
    await loginAdmin(page);
    await page.goto('/api-keys');
    await page.locator('[data-bs-target="#apiKeyModal"]').click();
    const finestra = page.locator('#apiKeyModal');
    await expect(finestra).toHaveClass(/\bshow\b/);

    const riquadro = finestra.locator('[data-permessi-api] .table-responsive');
    await expect(riquadro).toBeVisible();
    expect(await riquadro.evaluate((e) => e.scrollWidth - e.clientWidth)).toBeLessThanOrEqual(1);
    await expect(riquadro.locator('th[scope="row"]').first()).toHaveCSS('text-transform', 'none');

    const scrittura = finestra.getByRole('checkbox', { name: 'Soci, scrittura', exact: true });
    await scrittura.check();
    await expect(scrittura).toBeChecked();
});
