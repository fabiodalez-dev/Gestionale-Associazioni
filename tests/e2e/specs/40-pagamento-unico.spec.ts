import { expect, test, type Page } from '@playwright/test';
import { SLUG, accountVerificatoLoggato, azzeraThrottle, fixture, loginAdmin, nuovaSessione } from '../helpers';

/** Più quote in un pagamento solo: il tutore dal sito, la segreteria allo sportello. */

async function percorso(page: Page, prefisso: string): Promise<void> {
    const email = await accountVerificatoLoggato(page, prefisso);
    const famiglia = fixture<{ socio_id: string }>('crea-famiglia-con-quote', { email });

    await page.goto(`/a/${SLUG}/account`);
    await page.getByRole('link', { name: 'Da pagare' }).click();
    const caselle = page.locator('[data-scelta-quote] input[type="checkbox"]');
    const paga = page.getByRole('button', { name: 'Paga insieme' });
    await expect(caselle).toHaveCount(3);
    await expect(page.locator('[data-totale]')).toHaveText('63,33');

    // Il totale segue la scelta e una quota sola non basta
    await caselle.nth(0).uncheck();
    await caselle.nth(1).uncheck();
    await expect(paga).toBeDisabled();
    await caselle.nth(0).check();
    await caselle.nth(1).check();
    await expect(page.locator('[data-totale]')).toHaveText('63,33');
    await paga.click();

    await expect(page).toHaveURL(/\/account\/da-pagare\/[0-9a-f-]{36}$/);
    await expect(page.locator('[data-totale-pagamento]')).toContainText('63,33');
    await expect(page.getByRole('button', { name: 'Paga con carta' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

    // Allo sportello: le quote della famiglia con un incasso solo
    await nuovaSessione(page);
    await loginAdmin(page);
    await page.goto(`/soci/${famiglia.socio_id}?tab=quote-tessere`);
    const blocco = page.locator('[data-incassa-insieme]');
    await blocco.locator('summary').click();
    const registra = blocco.getByRole('button', { name: 'Registra il pagamento' });
    await expect(registra).toBeDisabled();
    for (const casella of await blocco.locator('input[type="checkbox"]').all()) {
        await casella.check();
    }
    await expect(blocco.locator('[data-totale]')).toHaveText('63,33');
    page.once('dialog', (d) => d.accept());
    await registra.click();
    await expect(page.getByText('3 quote pagate, in tutto € 63,33.')).toBeVisible();
    await expect(page.locator('[data-incassa-insieme]')).toHaveCount(0);
}

test.describe('Pagamento unico di più quote', () => {
    test.beforeEach(() => {
        azzeraThrottle();
        // Chiavi finte: il pagamento non si avvia mai
        fixture('configura-gateway');
    });

    test('da computer', async ({ page }) => percorso(page, 'pagamento-unico'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'pagamento-unico-tel');
    });
});
