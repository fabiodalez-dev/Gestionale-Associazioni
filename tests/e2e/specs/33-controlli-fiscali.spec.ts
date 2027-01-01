import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, giornoItaliano, loginAdmin } from '../helpers';

/** Regime, natura delle entrate e segnali fiscali nella pagina delle soglie. */

async function scegliEnte(page: Page, tipo: string, regime: string): Promise<void> {
    await page.goto('/soglie');
    await page.locator('#tipo').selectOption(tipo);
    await page.locator('#regime_fiscale').selectOption(regime);
    await page.locator('form[action$="/soglie/ente"]').getByRole('button', { name: 'Salva' }).click();
}

async function scegliNatura(page: Page, natura: string): Promise<void> {
    await page.locator('#nature').getByLabel('Donazioni', { exact: true }).selectOption(natura);
    await page.getByRole('button', { name: 'Salva la natura' }).click();
    await expect(page.getByText('Natura delle categorie salvata.')).toBeVisible();
}

async function percorso(page: Page): Promise<void> {
    await loginAdmin(page);

    // Un'entrata grande in una categoria senza natura scelta
    await page.goto('/prima-nota');
    await page.locator('#btnNuovoMovimento').click();
    await expect(page.locator('#movimentoModal')).toBeVisible();
    await page.locator('#campoTipo').selectOption('entrata');
    await page.locator('#campoCategoria').selectOption({ label: 'Donazioni' });
    await page.locator('#campoImporto').fill('90000');
    await page.locator('#campoData').fill(giornoItaliano(0));
    await page.locator('#movimentoModal button[type="submit"]').click();
    await expect(page.locator('#movimentoModal')).toBeHidden();

    // Il forfettario dell'art. 86 non è per tutti gli enti
    await scegliEnte(page, 'ets', 'forfettario');
    await expect(page.locator('#regime_fiscale')).toHaveClass(/is-invalid/);

    await scegliEnte(page, 'aps', 'forfettario');
    await expect(page.getByText('Tipo di ente salvato.')).toBeVisible();
    await scegliNatura(page, '');
    const forfettario = page.locator('[data-soglia="forfettario"]');
    await expect(forfettario).toHaveAttribute('data-stato', 'dati_mancanti');
    await expect(forfettario).toContainText('senza una natura scelta');

    await scegliNatura(page, 'commerciale');
    await expect(forfettario).toHaveAttribute('data-stato', 'superata');
    await expect(forfettario).toContainText('È un segnale da portare al consulente');
    await expect(page.locator('[data-soglia="ente_commerciale"]')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    await page.goto('/dashboard');
    await expect(page.locator('[data-soglie]')).toContainText('Regime forfettario di ODV e APS');

    // Iscritto al RUNTS con la legge 398: un avviso al posto del conto
    await scegliEnte(page, 'aps', 'legge_398');
    await expect(page.locator('[data-soglia="legge_398_runts"]')).toHaveAttribute('data-stato', 'da_verificare');
    await expect(page.locator('[data-soglia="legge_398"]')).toHaveCount(0);

    // Le altre prove trovano un ente senza controlli fiscali
    await scegliNatura(page, '');
    await scegliEnte(page, 'altro', '');
    await expect(page.locator('[data-soglia="ente_commerciale"]')).toHaveCount(0);
}

test.describe('Controlli fiscali', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page);
    });
});
