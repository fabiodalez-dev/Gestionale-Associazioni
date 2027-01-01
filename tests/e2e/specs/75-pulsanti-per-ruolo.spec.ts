import { expect, test } from '@playwright/test';
import { creaSocioConTessera, emailUnica, fixture, loginAdmin } from '../helpers';

/** Chi modifica le tessere ma non le crea non perde «Modifica» quando manca «Nuova Tessera» (#483). */
test('il tesoriere modifica una tessera e un modello senza i pulsanti per crearla o eliminarla', async ({ page }) => {
    const errori: string[] = [];
    page.on('pageerror', (e) => errori.push(e.message));
    const password = 'Tesoriere-E2E-2026!';
    const { email } = fixture<{ email: string }>('crea-tesoriere', { email: emailUnica('solo-tesoriere'), password, 'sola-carica': 1 });
    const socio = creaSocioConTessera(emailUnica('tessera-tesoriere'));

    await loginAdmin(page, email, password);
    await page.goto('/tessere');
    await expect(page.getByRole('button', { name: 'Nuova Tessera' })).toHaveCount(0);
    await expect(page.locator('#risultatiContainer').getByTitle('Elimina')).toHaveCount(0);

    // Anche dopo una ricerca, che riscrive l'elenco
    await page.locator('#filtroSearch').fill(socio.numero_tessera!);
    await expect(page).toHaveURL(/search=/);
    await expect(page.locator('#countBadge')).toHaveText('1');
    await page.locator('.btn-edit-tessera').click();
    const modulo = page.locator('#tesseraModal');
    await expect(modulo.getByText(`Modifica Tessera ${socio.numero_tessera}`)).toBeVisible();
    await modulo.locator('#campoStato').selectOption('Sospesa');
    await modulo.getByRole('button', { name: 'Salva' }).click();
    await page.goto(`/tessere?search=${socio.numero_tessera}`);
    await expect(page.locator('#risultatiContainer')).toContainText('Sospesa');

    await page.goto('/tessere/templates');
    await page.getByRole('button', { name: 'Nuovo Template' }).click();
    await expect(page.locator('#templateModal')).toBeVisible();

    // Chi guarda soltanto: la pagina funziona senza moduli
    await page.goto('/eventi');
    await expect(page.locator('#btnNuovoEvento, #eventoModal')).toHaveCount(0);
    expect(errori).toEqual([]);
});
