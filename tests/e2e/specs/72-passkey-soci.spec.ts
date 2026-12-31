import { expect, test } from '@playwright/test';
import { SOCIO_PASSWORD, azzeraThrottle, creaSocioConTessera, emailUnica, loginAdmin, loginSocio } from '../helpers';

/**
 * Issue #420: passkey dell'area soci con il browser vero e un sensore di
 * impronte simulato da Chromium. I casi rifiutati sono nelle prove PHPUnit.
 */
test.use({ baseURL: `http://localhost:${process.env.E2E_PORT ?? '8011'}`, viewport: { width: 390, height: 844 } });

test('dal profilo all\'ingresso senza password', async ({ page }) => {
    azzeraThrottle();
    const email = emailUnica('passkey');
    creaSocioConTessera(email, { password: SOCIO_PASSWORD });

    // In partenza è spenta
    await page.goto('/area-soci/login');
    await expect(page.getByRole('button', { name: 'Accedi con passkey' })).toHaveCount(0);
    await loginAdmin(page);
    await page.goto('/configurazioni?section=accesso');
    await page.getByLabel('Permetti ai soci di entrare con una passkey').check();
    await page.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByLabel('Permetti ai soci di entrare con una passkey')).toBeChecked();
    await page.context().clearCookies();

    const cdp = await page.context().newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
    });

    await loginSocio(page, email);
    await page.goto('/area-soci/profilo');
    await page.getByLabel('Nome del dispositivo').fill('Telefono di prova');
    const conferma = page.locator('#passkey-password');
    await conferma.fill('sbagliata');
    await page.getByRole('button', { name: 'Aggiungi una passkey' }).click();
    await expect(page.locator('#passkey-aggiungi [role="status"]')).toContainText('password attuale');
    await conferma.fill(SOCIO_PASSWORD);
    await page.getByRole('button', { name: 'Aggiungi una passkey' }).click();
    await expect(page.locator('#passkey')).toContainText('Telefono di prova');
    // La conferma scade mentre la pagina è aperta: il campo della password compare
    await expect(conferma).toBeHidden();
    await page.route('**/profilo/passkey/opzioni', (route) => route.fulfill({ status: 422, json: { errors: { passkey: ['Scrivi la tua password attuale per confermare che sei tu.'], passkey_password: ['Scrivi la tua password attuale per confermare che sei tu.'] } } }), { times: 1 });
    await page.getByRole('button', { name: 'Aggiungi una passkey' }).click();
    await expect(page.locator('#passkey-aggiungi [role="status"]')).toContainText('password attuale');
    await expect(conferma).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

    await page.context().clearCookies();
    await page.goto('/area-soci/login');
    await page.getByRole('button', { name: 'Accedi con passkey' }).click();
    await expect(page).toHaveURL(/area-soci\/?$/);

    // Appena entrato con la passkey, la può togliere senza riscrivere la password
    await page.goto('/area-soci/profilo');
    await page.getByRole('button', { name: 'Rimuovi Telefono di prova' }).click();
    await expect(page.locator('#passkey')).not.toContainText('Telefono di prova');
});
