import { expect, test } from '@playwright/test';
import { azzeraThrottle, giornoItaliano, emailUnica, loginAdmin, nuovaSessione, SUPER_ADMIN } from '../helpers';

/** Un revisore con una data di fine vede i conti e non i soci, e trova il fascicolo. */

test.describe('Revisore e fascicolo dell\'esercizio', () => {
    test.beforeEach(() => azzeraThrottle());

    for (const [nome, schermo] of Object.entries({ computer: { width: 1280, height: 800 }, telefono: { width: 390, height: 800 } })) {
        test(`carica a termine, pagine permesse e fascicolo: ${nome}`, async ({ page }) => {
            const email = emailUnica('conti');
            const password = 'BilancioInOrdine!2026';
            await page.setViewportSize(schermo);

            // La persona viene creata come operatore
            await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
            await page.goto('/amministratori');
            await page.getByRole('button', { name: 'Nuovo Utente' }).click();
            const finestra = page.locator('#modalAmministratore');
            await finestra.locator('[name="nome"]').fill('Rita');
            await finestra.locator('[name="cognome"]').fill(`Conti ${nome}`);
            await finestra.locator('[name="email"]').fill(email);
            await finestra.locator('[name="ruolo"]').selectOption('operatore');
            await finestra.locator('[name="associazione_id"]').selectOption({ label: 'Associazione E2E' });
            await finestra.locator('[name="password"]').fill(password);
            await finestra.getByRole('button', { name: 'Crea utente' }).click();
            await expect(page.getByText('Amministratore creato con successo.')).toBeVisible();

            // L'amministratore assegna la carica, con una data di fine
            await nuovaSessione(page);
            await loginAdmin(page);
            await page.goto('/ruoli');
            await page.locator('tr', { hasText: email }).getByRole('button', { name: 'Modifica ruoli e sedi' }).click();
            const modulo = page.locator('form', { has: page.locator('[name="accesso_fino_al"]:visible') });
            await modulo.locator('[value="operatore"]').uncheck();
            await modulo.locator('[value="revisore"]').check();
            await modulo.locator('[name="accesso_fino_al"]').fill(giornoItaliano(30));
            await modulo.getByRole('button', { name: 'Salva ruoli e sedi' }).click();
            await expect(page.locator('tr', { hasText: email }).getByText('Accesso fino al')).toBeVisible();

            // Il revisore vede i conti, non l'anagrafica
            await nuovaSessione(page);
            await loginAdmin(page, email, password);
            await expect(page.locator('a[href$="/soci"]')).toHaveCount(0);
            expect((await page.goto('/soci'))?.status()).toBe(403);
            expect((await page.goto('/prima-nota'))?.status()).toBe(200);
            await expect(page.locator('form[action$="/prima-nota"][method="POST"]')).toHaveCount(0);

            // Il fascicolo chiede prima la verifica in due passaggi
            expect((await page.goto('/fascicolo-esercizio'))?.status()).toBe(200);
            await expect(page.getByRole('heading', { name: 'Nuovo fascicolo' })).toBeVisible();
            await expect(page.locator('main').getByRole('link', { name: 'attivala dal tuo profilo' })).toBeVisible();
            await expect(page.getByRole('button', { name: 'Prepara il fascicolo' })).toHaveCount(0);
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        });
    }
});
