import { expect, test } from '@playwright/test';
import { ADMIN, azzeraThrottle, loginAdmin } from '../helpers';

/**
 * Issue #304: accesso con il provider OpenID Connect. Quello delle prove ha un
 * nome che non esiste: si controlla che chi entra riceva un messaggio e non
 * una pagina di errore. L'ingresso riuscito è nelle prove PHPUnit e il giro
 * con il cookie «strict», uguale per tutti i servizi, nella spec 60.
 */
const SCHERMI = { computer: { width: 1280, height: 800 }, telefono: { width: 390, height: 844 } };

test.describe('Accesso con SSO', () => {
    test.beforeEach(() => azzeraThrottle());

    for (const [nome, viewport] of Object.entries(SCHERMI)) {
        test(`provider che non risponde, da ${nome}`, async ({ page }) => {
            await page.setViewportSize(viewport);
            await page.goto('/login');
            const pulsante = page.getByRole('link', { name: 'Accedi con Faro ID' });
            expect((await pulsante.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(38);
            await pulsante.click();
            await expect(page).toHaveURL(/\/login$/);
            await expect(page.getByRole('alert')).toContainText('Faro ID non risponde');

            await loginAdmin(page);
            await page.goto('/profilo');
            await page.getByRole('link', { name: 'Collega account Faro ID' }).click();
            await page.locator('#password').fill(ADMIN.password);
            await page.getByRole('button', { name: 'Conferma' }).click();
            await expect(page).toHaveURL(/\/profilo$/);
            await expect(page.getByText('Faro ID non risponde')).toBeVisible();
        });
    }
});
