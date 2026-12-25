import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, emailUnica, loginAdmin, loginSocio, SOCIO_PASSWORD } from '../helpers';

/** Versione nuova del codice di condotta: pubblicazione, avviso, conferma e registro. */

async function senzaScorrimento(page: Page): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

async function percorso(page: Page, prefisso: string): Promise<void> {
    page.on('dialog', (finestra) => finestra.accept());
    const email = emailUnica(prefisso);
    creaSocioConTessera(email, { password: SOCIO_PASSWORD });
    const titolo = `Codice ${prefisso} ${Date.now()}`;

    await loginAdmin(page);
    await page.goto('/registri-privacy');
    await page.getByRole('link', { name: 'Testi e prese visione' }).click();
    await senzaScorrimento(page);
    await page.locator('.card', { has: page.getByRole('heading', { name: 'Codice di condotta' }) }).getByRole('button').click();
    await page.locator('#titolo').fill(titolo);
    await page.locator('#testo').fill('<p>Ci si tratta con rispetto.</p>');
    await page.locator('#novita').fill('Aggiunta la parte sugli allenamenti.');
    await page.getByRole('button', { name: 'Salva bozza' }).click();
    await expect(page.getByText('Bozza salvata.')).toBeVisible();
    await senzaScorrimento(page);
    await page.locator('#chiedi_presa_visione').check();
    await page.getByRole('button', { name: 'Pubblica', exact: true }).click();
    await expect(page.getByText(/Versione pubblicata/)).toBeVisible();
    await expect(page.locator('#testo')).toHaveCount(0);
    await senzaScorrimento(page);
    const registro = page.url();

    // Il socio vede l'avviso, legge e conferma: l'avviso sparisce
    await loginSocio(page, email);
    await page.locator('.alert', { hasText: 'da leggere e confermare' }).getByRole('link', { name: 'Leggi' }).click();
    await page.getByRole('link', { name: new RegExp(titolo) }).click();
    await expect(page.getByText('Ci si tratta con rispetto.')).toBeVisible();
    await expect(page.getByText(/non è un consenso/)).toBeVisible();
    await senzaScorrimento(page);
    await page.getByRole('button', { name: 'Ho letto il testo' }).click();
    await expect(page.getByRole('link', { name: new RegExp(titolo) }).getByText(/Letto il/)).toBeVisible();

    await page.goto(registro);
    await expect(page.getByRole('heading', { name: 'Conferme: 1' })).toBeVisible();
}

test.describe('Presa visione dei testi', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'visione'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'visione-tel');
    });
});
