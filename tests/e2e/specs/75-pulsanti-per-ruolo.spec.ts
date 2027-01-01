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

/** Il tesoriere incassa la quota di chi si iscrive, ma la scheda del socio resta in sola lettura. */
test('il tesoriere conferma il pagamento di un nuovo socio', async ({ page }) => {
    const password = 'Tesoriere-E2E-2027!';
    const { email } = fixture<{ email: string }>('crea-tesoriere', { email: emailUnica('tesoriere-incasso'), password, 'sola-carica': 1 });
    const socio = emailUnica('nuovo-socio');
    fixture('crea-socio-con-tessera', { email: socio, 'in-attesa': 1, 'senza-tessera': 1 });
    const elenco = `/soci?tessera_stato=all&search=${encodeURIComponent(socio)}`;
    await loginAdmin(page);
    await page.goto(elenco);
    await page.locator('#sociResults').getByRole('button', { name: 'Approva' }).filter({ visible: true }).first().click();
    await expect(page.locator('.alert-success').first()).toContainText('in attesa di pagamento');
    await page.context().clearCookies();

    await loginAdmin(page, email, password);
    await page.goto(elenco);
    await expect(page.getByTitle('Rifiuta')).toHaveCount(0);
    await page.getByRole('button', { name: 'Conferma pagamento' }).filter({ visible: true }).first().click();
    const modulo = page.locator('#confermaPagamentoModal');
    await modulo.locator('#cpImporto').fill('20');
    await modulo.locator('#cpMetodo').selectOption('contanti');
    await modulo.getByRole('button', { name: 'Conferma' }).click();
    await expect(page.locator('.alert-success').first()).toBeVisible();
    await page.goto(elenco);
    await expect(page.locator('#sociResults')).toContainText('Attivo');
});
