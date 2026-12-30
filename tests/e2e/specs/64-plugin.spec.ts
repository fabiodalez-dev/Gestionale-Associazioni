import { expect, test } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, emailUnica, loginAdmin, nuovaSessione, SUPER_ADMIN } from '../helpers';

/**
 * Plugin della guida (docs/esempi/plugin/registro-visite): il super admin lo
 * accende, chi lavora in associazione lo usa dal menu, dalla scheda e
 * dall'elenco dei soci, poi si spegne e sparisce.
 */
test('un plugin si accende, si usa e si spegne', async ({ page }) => {
    test.setTimeout(120_000);
    azzeraThrottle();
    creaSocioConTessera(emailUnica('plugin-1'));
    page.on('dialog', (finestra) => void finestra.accept());

    await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
    await page.locator('#mainSidebar').getByRole('link', { name: 'Plugin' }).click();
    const scheda = page.getByTestId('plugin-registro-visite');
    await expect(scheda.getByText('Spento', { exact: true })).toBeVisible();
    await scheda.locator('summary', { hasText: 'Accendi' }).click();
    await scheda.getByLabel('La tua password').fill(SUPER_ADMIN.password);
    await scheda.getByRole('button', { name: 'Conferma: accendi' }).click();
    await expect(page.getByText('«Registro delle visite» è acceso.')).toBeVisible();
    await expect(scheda.getByRole('group', { name: 'Vedere e segnare le visite' }).getByLabel('Segretario')).toBeChecked();

    await nuovaSessione(page);
    await loginAdmin(page);
    await page.goto('/soci');
    await page.locator('.socio-check').first().check();
    await page.locator('#bulkBar').getByRole('button', { name: 'Segna una visita oggi' }).click();
    await expect(page.getByText('Visita segnata.')).toBeVisible();
    await expect(page).toHaveURL(/\/plugin\/registro-visite$/);
    await expect(page.locator('#mainSidebar').getByRole('link', { name: 'Visite' })).toHaveClass(/active/);

    // Dal nome alla pagina del socio, con una nota
    await page.locator('.visite a').first().click();
    await page.getByLabel('Nota').fill('Ritiro tessera');
    await page.getByRole('button', { name: 'Segna una visita oggi' }).click();
    await expect(page.locator('.visite li', { hasText: 'Ritiro tessera' }).first()).toBeVisible();
    await expect(page.locator('.visite').first()).toHaveCSS('list-style-type', 'none');

    await nuovaSessione(page);
    await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
    await page.goto('/gestione-plugin');
    await scheda.getByRole('button', { name: 'Spegni' }).click();
    await expect(page.getByText('Plugin spento. I suoi dati restano.')).toBeVisible();
    expect((await page.goto('/plugin/registro-visite'))?.status()).toBe(404);
});
