import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, giornoItaliano, emailUnica, fixture, loginAdmin } from '../helpers';

/** Le quote si gestiscono dalla scheda del socio, senza uscirne (#178). */

const TAB = /\/soci\/[^/?]+\?tab=quote-tessere$/;

async function percorso(page: Page, prefisso: string): Promise<void> {
    const socio = fixture<{ socio_id: string }>('crea-socio-con-tessera', { email: emailUnica(prefisso) });
    await loginAdmin(page);
    await page.goto(`/soci/${socio.socio_id}?tab=quote-tessere`);
    const tab = page.locator('#tab-quote-tessere');

    // Nuova quota: il socio è già scelto e non si cambia
    await tab.getByRole('button', { name: 'Nuova quota' }).click();
    const finestra = page.locator('#quotaModal');
    await expect(finestra).toBeVisible();
    await expect(finestra.locator('#socioSearch')).toHaveAttribute('readonly', '');
    await expect(finestra.locator('#socioSearch')).not.toHaveValue('');
    await expect(finestra.locator('#socioErrore')).toBeHidden();
    await finestra.locator('#quotaImporto').fill('37.50');
    await finestra.locator('#quotaScadenza').fill(giornoItaliano(90));
    await finestra.getByRole('button', { name: 'Salva' }).click();
    await expect(page).toHaveURL(TAB);
    await expect(page.getByText('Quota creata.')).toBeVisible();

    // Modifica
    await tab.locator('[data-quota-edit]:visible').first().click();
    await expect(finestra.locator('#quotaImporto')).toHaveValue('37.50');
    await finestra.locator('#quotaImporto').fill('40');
    await finestra.getByRole('button', { name: 'Salva' }).click();
    await expect(page).toHaveURL(TAB);
    await expect(tab.getByText('€ 40,00').locator('visible=true').first()).toBeVisible();

    // Pagamento in contanti
    await tab.locator('[data-quota-pay]:visible').first().click();
    await expect(page.locator('#pagamentoImporto')).toHaveText('40,00');
    await page.locator('#pagamentoForm').getByRole('button', { name: 'Conferma' }).click();
    await expect(page).toHaveURL(TAB);
    await expect(tab.locator('.badge:visible', { hasText: 'Pagata' })).toBeVisible();
    await expect(tab.locator('[data-riepilogo-quote]')).toContainText('€ 40,00');

    // Il filtro resta nel tab
    await tab.locator('#filtroQuoteStato').selectOption('Scaduta');
    await expect(page).toHaveURL(/tab=quote-tessere/);
    await expect(tab.getByText('Nessuna quota con questi filtri.')).toBeVisible();

    // Niente scorrimento orizzontale della pagina
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test.describe('Quote nella scheda del socio', () => {
    test.beforeEach(() => azzeraThrottle());

    test('nella pagina delle quote il messaggio sul socio compare solo se manca', async ({ page }) => {
        await loginAdmin(page);
        await page.goto('/quote');
        await page.getByRole('button', { name: 'Nuova quota' }).first().click();
        const finestra = page.locator('#quotaModal');
        await expect(finestra.locator('#socioSearch')).toBeVisible();
        await expect(finestra.locator('#socioErrore')).toBeHidden();
        await finestra.locator('#quotaImporto').fill('10');
        await finestra.locator('#quotaScadenza').fill(giornoItaliano(30));
        await finestra.getByRole('button', { name: 'Salva' }).click();
        await expect(finestra.locator('#socioErrore')).toBeVisible();
    });

    test('da computer', async ({ page }) => percorso(page, 'scheda-quote'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'scheda-quote-tel');
    });
});
