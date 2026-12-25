import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, emailUnica, loginAdmin, nuovaSessione, SLUG } from '../helpers';

/** «Diventa volontario»: posizione sul sito, candidatura di un minorenne, accoglienza in ufficio. */

const nessunoScorrimento = async (page: Page): Promise<void> => {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
};

async function percorso(page: Page, prefisso: string): Promise<void> {
    const codice = Date.now();
    const posizione = `Posizione ${prefisso} ${codice}`;
    const cognome = `Prova${codice}`;
    const email = emailUnica(prefisso);

    // L'ufficio crea la mansione e la mette sul sito
    await loginAdmin(page);
    await page.goto('/mansioni');
    await page.locator('#nome').fill(posizione);
    await page.getByRole('button', { name: 'Aggiungi' }).click();
    const riga = page.locator('tr', { hasText: posizione }).first();
    await riga.getByTitle('Modifica').click();
    const modulo = page.locator('form[action$="/sito"]:visible');
    await modulo.getByLabel('Mostrala sul sito come posizione aperta').check();
    await modulo.getByLabel('Impegno').fill('Due ore a settimana');
    await nessunoScorrimento(page);
    await modulo.getByRole('button', { name: 'Salva la posizione' }).click();
    await expect(page.getByText('La posizione è sul sito.')).toBeVisible();

    // Una persona minorenne si candida
    await nuovaSessione(page);
    await page.goto(`/a/${SLUG}/volontariato`);
    await nessunoScorrimento(page);
    await page.getByRole('link', { name: `Candidati: ${posizione}` }).click();
    await expect(page.getByText('Due ore a settimana')).toBeVisible();
    await expect(page.locator('#blocco-tutore')).toBeHidden();
    await page.locator('#campo-nome').fill('Luca');
    await page.locator('#campo-cognome').fill(cognome);
    await page.locator('#campo-email').fill(email);
    await page.locator('#campo-data_nascita').fill(`${new Date().getFullYear() - 15}-01-01`);
    await expect(page.locator('#blocco-tutore')).toBeVisible();
    await page.locator('#campo-tutore_nome').fill('Ada Prova');
    await page.locator('#campo-tutore_telefono').fill('3331234567');
    await page.locator('#campo-tutore_email').fill(emailUnica(`${prefisso}-tutore`));
    await page.locator('#campo-privacy').check();
    await nessunoScorrimento(page);
    await page.getByRole('button', { name: 'Invia la candidatura' }).click();
    await expect(page.getByText('Abbiamo ricevuto la tua candidatura')).toBeVisible();

    // L'ufficio la accoglie: nascono scheda e iscrizione nel registro
    await nuovaSessione(page);
    await loginAdmin(page);
    await page.goto('/volontari/candidature');
    await nessunoScorrimento(page);
    await page.locator('tr', { hasText: cognome }).getByRole('link', { name: 'Apri' }).click();
    await expect(page.getByText('Ada Prova')).toBeVisible();
    await page.locator('#registro').check();
    await page.locator('#nato_a').fill('Roma');
    await page.locator('#residenza').fill('Via Roma 1, Roma');
    await nessunoScorrimento(page);
    await page.getByRole('button', { name: 'Accogli la candidatura' }).click();
    await expect(page.getByText('Candidatura accolta.')).toBeVisible();
    await page.getByRole('link', { name: new RegExp(cognome) }).click();
    await expect(page).toHaveURL(/\/soci\//);
}

test.describe('Posizioni per volontari', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'volontario'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'volontario-tel');
    });
});
