import { expect, test, type Page } from '@playwright/test';
import { SLUG, accountVerificatoLoggato, azzeraThrottle, creaEvento, fixture, loginAccount, loginAdmin, nuovaSessione, prenota } from '../helpers';

/** Un evento pagato si rinvia, chi ha prenotato conferma, poi si annulla e si rimborsa. */

function giorno(fra: number): string {
    const data = new Date();
    data.setDate(data.getDate() + fra);
    return data.toISOString().slice(0, 10);
}

const senzaScorrimento = async (page: Page): Promise<void> => {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
};

async function percorso(page: Page, prefisso: string): Promise<void> {
    const titolo = `Rinvio ${prefisso} ${Date.now()}`;
    const evento = creaEvento({ titolo, prezzo: 10 });
    const email = await accountVerificatoLoggato(page, prefisso);
    await prenota(page, evento.evento_id, 2);
    await expect(page).toHaveURL(/\/prenotazioni\//);

    // La segreteria registra il pagamento e rinvia
    await nuovaSessione(page);
    await loginAdmin(page);
    page.on('dialog', (d) => d.accept());
    await page.goto(`/eventi/${evento.evento_id}/prenotazioni`);
    await page.getByTitle('Conferma pagamento offline').click();
    await expect(page.getByRole('cell', { name: 'Confermata' }).getByText('Confermata', { exact: true })).toBeVisible();
    await page.getByRole('link', { name: 'Annulla o rinvia' }).click();
    await expect(page.getByText('con € 20,00 già versati')).toBeVisible();
    await senzaScorrimento(page);
    await page.getByLabel('Nuova data e ora *').fill(`${giorno(30)}T21:00`);
    await page.getByLabel('Rispondere entro il *').fill(giorno(15));
    await page.getByLabel('Messaggio').fill('Piove tutto il giorno');
    await page.getByRole('button', { name: "Rinvia l'evento" }).click();
    await expect(page.getByText('Prenotazioni in attesa di risposta: 1.')).toBeVisible();

    // Chi ha prenotato conferma dalla pagina del link personale
    await nuovaSessione(page);
    await loginAccount(page, email);
    await page.goto(`/a/${SLUG}/account/prenotazioni`);
    await page.getByRole('link', { name: 'Dettaglio' }).first().click();
    await page.getByRole('link', { name: 'Conferma o rinuncia' }).click();
    await expect(page.getByText('Piove tutto il giorno')).toBeVisible();
    await senzaScorrimento(page);
    await page.getByRole('button', { name: 'Confermo, ci sarò' }).click();
    await expect(page.getByText('Hai confermato: ti aspettiamo alla nuova data.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Rinuncio' })).toBeVisible();

    // Alla fine si annulla: l'evento resta sul sito e il rimborso si chiude una volta
    await nuovaSessione(page);
    await loginAdmin(page);
    await page.goto(`/eventi/${evento.evento_id}/annulla-o-rinvia`);
    await page.getByLabel('Motivo *').fill('Sala allagata');
    await page.getByRole('button', { name: "Annulla l'evento" }).click();
    await expect(page.getByText('Rimborsi da fare: 1.')).toBeVisible();
    await page.getByRole('link', { name: "Apri l'elenco dei rimborsi" }).click();
    const scheda = page.locator('[data-rimborso]').filter({ hasText: titolo });
    await expect(scheda).toContainText('€ 20,00');
    await scheda.getByText('Segna come fatto').click();
    await senzaScorrimento(page);
    await scheda.getByLabel('Come *').selectOption('contanti');
    await scheda.getByRole('button', { name: 'Registra il rimborso' }).click();
    await expect(page.getByText('Rimborso segnato come fatto')).toBeVisible();
    await expect(page.locator('[data-rimborso]').filter({ hasText: titolo })).toHaveCount(0);

    await page.goto(`/a/${SLUG}/eventi/${evento.evento_id}`);
    await expect(page.getByRole('alert').filter({ hasText: 'Sala allagata' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Prenota' })).toBeDisabled();
}

test.describe('Evento rinviato e poi annullato', () => {
    test.beforeEach(() => {
        azzeraThrottle();
        // Chiavi finte: il pagamento online non si avvia mai
        fixture('configura-gateway');
    });

    test('da computer', async ({ page }) => percorso(page, 'evento-annullato'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'evento-annullato-tel');
    });
});
