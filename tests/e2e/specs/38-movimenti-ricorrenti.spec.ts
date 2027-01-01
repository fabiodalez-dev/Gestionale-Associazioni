import { expect, test } from '@playwright/test';
import { azzeraThrottle, giornoItaliano, loginAdmin } from '../helpers';

/** Un movimento ricorrente si scrive una volta e si registra con un clic quando arriva la data. */

test.describe('Movimenti ricorrenti', () => {
    test.beforeEach(() => azzeraThrottle());

    for (const [nome, schermo] of Object.entries({ computer: { width: 1280, height: 800 }, telefono: { width: 390, height: 800 } })) {
        test(`dalla voce al movimento in prima nota: ${nome}`, async ({ page }) => {
            const descrizione = `Canone ${nome} ${Date.now()}`;
            await page.setViewportSize(schermo);
            await loginAdmin(page);

            // La prima data è oggi: la proposta c'è subito
            await page.goto('/movimenti-ricorrenti');
            await page.locator('#descrizione').fill(descrizione);
            await page.locator('#importo').fill('120');
            await page.locator('#categoria_id').selectOption({ label: 'Utenze e affitti' });
            await page.locator('#prossima').fill(giornoItaliano(0));
            await page.locator('#metodo').fill('bonifico');
            await page.getByRole('button', { name: 'Aggiungi', exact: true }).click();
            await expect(page.getByText('Movimento ricorrente aggiunto.')).toBeVisible();
            await expect(page.locator('tr', { hasText: descrizione }).getByText('1 da registrare')).toBeVisible();

            // Si corregge l'importo e si registra
            await page.goto('/prima-nota');
            const proposta = page.locator('[data-da-registrare] li', { hasText: descrizione });
            await expect(proposta).toBeVisible();
            await proposta.getByLabel(/Importo/).fill('118.40');
            await proposta.getByRole('button', { name: 'Registra' }).click();
            await expect(page.getByText(`Movimento registrato: ${descrizione}.`)).toBeVisible();
            await expect(page.locator('[data-da-registrare] li', { hasText: descrizione })).toHaveCount(0);
            await expect(page.locator('tr', { hasText: descrizione }).getByText(/118,40/).first()).toBeVisible();
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

            // Eliminare la voce lascia il movimento
            await page.goto('/movimenti-ricorrenti');
            page.once('dialog', (dialog) => dialog.accept());
            await page.getByRole('button', { name: `Elimina ${descrizione}` }).click();
            await expect(page.getByText('Movimento ricorrente eliminato.')).toBeVisible();
            await page.goto('/prima-nota');
            await expect(page.locator('tr', { hasText: descrizione }).first()).toBeVisible();
        });
    }
});
