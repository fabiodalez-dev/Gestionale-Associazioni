import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaEvento, creaSocioConTessera, emailUnica, loginAdmin, loginSocio, nuovaSessione, SOCIO_PASSWORD } from '../helpers';

/** Attestato di partecipazione: dal modello allo scarico in area soci, fino all'annullo. */

const nessunoScorrimento = async (page: Page): Promise<void> => {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
};

async function percorso(page: Page, prefisso: string): Promise<void> {
    const email = emailUnica(prefisso);
    const socio = creaSocioConTessera(email, { password: SOCIO_PASSWORD });
    const evento = creaEvento({ passato: 1 });
    const titolo = `Laboratorio ${Date.now()}`;

    // Il socio risulta presente
    await loginAdmin(page);
    await page.goto(`/eventi/${evento.evento_id}/partecipanti`);
    await page.getByRole('button', { name: 'Aggiungi Socio' }).first().click();
    await page.locator('#socio_id').selectOption(socio.socio_id);
    await page.locator('#stato_partecipazione').selectOption('Confermato');
    await page.locator('.modal.show').getByRole('button', { name: 'Aggiungi' }).click();

    await page.getByRole('link', { name: 'Attestati' }).first().click();
    await expect(page).toHaveURL(/\/attestati$/);
    await page.locator('#titolo').fill(titolo);
    await page.locator('#ore').fill('4');
    await page.getByRole('button', { name: 'Salva il modello' }).click();
    await expect(page.getByText('Presenti senza attestato: 1')).toBeVisible();
    await nessunoScorrimento(page);
    await page.getByRole('button', { name: /Rilascia a tutti/ }).click();
    await expect(page.getByText('Attestato rilasciato.')).toBeVisible();
    await expect(page.getByText('Attestati validi: 1')).toBeVisible();
    await nessunoScorrimento(page);
    const pagina = page.url();

    // Il socio lo scarica
    await nuovaSessione(page);
    await loginSocio(page, email);
    await page.goto('/area-soci/attestati');
    await expect(page.getByText(titolo)).toBeVisible();
    await nessunoScorrimento(page);
    const scarico = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Scarica il PDF' }).click();
    expect((await scarico).suggestedFilename()).toBe('attestato.pdf');

    // Annullato, non si scarica più
    await nuovaSessione(page);
    await loginAdmin(page);
    await page.goto(pagina);
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: /Annulla l'attestato/ }).click();
    await expect(page.getByText('Attestato annullato.')).toBeVisible();
}

test.describe('Attestati di partecipazione', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'attestati'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'attestati-tel');
    });
});
