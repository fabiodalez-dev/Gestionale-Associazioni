import { expect, test } from '@playwright/test';
import { azzeraThrottle, giornoItaliano, loginAdmin } from '../helpers';

/** La previsione parte dal saldo dei conti, segue il periodo scelto e segnala la soglia. */

test.describe('Previsione di cassa', () => {
    test.beforeEach(() => azzeraThrottle());

    for (const [nome, schermo] of Object.entries({ computer: { width: 1280, height: 800 }, telefono: { width: 390, height: 800 } })) {
        test(`conto, uscita attesa, soglia ed export: ${nome}`, async ({ page }) => {
            const prova = `${nome} ${Date.now()}`;
            await page.setViewportSize(schermo);
            await loginAdmin(page);
            await page.goto('/conti');
            await page.locator('#nome').fill(`Banca ${prova}`);
            await page.locator('#tipo').selectOption('banca');
            await page.locator('#saldo_iniziale').fill('1000');
            await page.locator('#saldo_dal').fill(giornoItaliano(-1));
            await page.getByRole('button', { name: 'Aggiungi conto' }).click();
            await expect(page.getByText('Conto aggiunto.')).toBeVisible();

            await page.goto('/movimenti-ricorrenti');
            await page.locator('#descrizione').fill(`Affitto ${prova}`);
            await page.locator('#importo').fill('77.70');
            await page.locator('#categoria_id').selectOption({ label: 'Utenze e affitti' });
            await page.locator('#prossima').fill(giornoItaliano(35));
            await page.getByRole('button', { name: 'Aggiungi', exact: true }).click();
            await expect(page.getByText('Movimento ricorrente aggiunto.')).toBeVisible();

            // Il periodo si cambia dal menu e ricarica la pagina
            await page.goto('/previsione-cassa');
            await page.locator('#mesi').selectOption('3');
            await expect(page).toHaveURL(/mesi=3/);
            await expect(page.locator('main table').first().locator('tbody tr')).toHaveCount(4);
            await expect(page.getByText(`Banca ${prova}`)).toBeVisible();

            // La voce attesa è nel dettaglio di uno dei mesi
            const mese = page.locator('details', { hasText: `Affitto ${prova}` }).first();
            await mese.locator('summary').click();
            await expect(mese.locator('tr', { hasText: `Affitto ${prova}` }).first()).toBeVisible();
            await expect(mese.getByText('−€ 77,70').first()).toBeVisible();

            await page.locator('#soglia').fill('9000000');
            await page.getByRole('button', { name: 'Salva', exact: true }).click();
            await expect(page.getByText('Il saldo previsto scende sotto')).toBeVisible();
            await page.locator('#soglia').fill('0');
            await page.getByRole('button', { name: 'Salva', exact: true }).click();
            await expect(page.getByText('Soglia salvata.')).toBeVisible();

            const download = page.waitForEvent('download');
            await page.getByRole('link', { name: 'Esporta Excel' }).click();
            expect((await download).suggestedFilename()).toMatch(/^previsione-cassa-.*\.xlsx$/);
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        });
    }
});
