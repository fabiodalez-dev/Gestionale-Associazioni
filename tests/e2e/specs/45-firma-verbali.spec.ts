import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, giornoItaliano, emailUnica, fixture, loginAdmin, nuovaSessione } from '../helpers';

/** Firma dei verbali con codice: invito, firma dal link, blocco del testo, «Riapri» e libro. */

type FirmaVerbale = { url: string; codice: string | null };

async function senzaScorrimento(page: Page): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

async function percorso(page: Page, prefisso: string): Promise<void> {
    const { socio_id: socio } = creaSocioConTessera(emailUnica(prefisso));
    const titolo = `Seduta ${prefisso} ${Date.now()}`;
    const riga = page.locator('tr', { hasText: titolo });
    const finestra = page.locator('.modal.show', { hasText: titolo });
    const apri = async (): Promise<void> => {
        await page.goto(`/verbali?search=${encodeURIComponent(titolo)}`);
        await riga.getByTitle('Visualizza').click();
        await expect(finestra).toBeVisible();
    };
    page.on('dialog', (dialogo) => dialogo.accept());

    // Nuovo verbale con due firmatari: un socio con email e un ospite senza
    await loginAdmin(page);
    await page.goto('/verbali');
    await page.getByRole('button', { name: 'Nuovo Verbale' }).click();
    const nuovo = page.locator('#verbaleModal');
    await nuovo.locator('#titolo').fill(titolo);
    await nuovo.locator('#data_riunione').fill(giornoItaliano(0));
    await nuovo.locator('#tipo_riunione').selectOption('Consiglio Direttivo');
    await nuovo.locator('#deliberazioni').fill('Si approva il programma.');
    await nuovo.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText(/aggiunto con successo/)).toBeVisible();
    await apri();
    await finestra.locator('select[name="socio_id"]').selectOption(socio);
    await finestra.locator('input[name="ruolo"]').fill('Presidente');
    await finestra.getByRole('button', { name: 'Aggiungi' }).click();
    await expect(page.getByText('Firmatario aggiunto con successo!')).toBeVisible();
    await apri();
    await finestra.locator('input[name="nome"]').fill('Ospite senza email');
    await finestra.getByRole('button', { name: 'Aggiungi' }).click();
    await expect(page.getByText('Firmatario aggiunto con successo!')).toBeVisible();

    // Il link si manda solo a chi ha un'email; nel pannello non si può firmare al posto suo
    await apri();
    await expect(finestra.getByRole('button', { name: 'Manda il link per firmare' })).toHaveCount(1);
    await expect(finestra.getByRole('button', { name: 'Ha firmato su carta' })).toHaveCount(2);
    await finestra.getByRole('button', { name: 'Manda il link per firmare' }).click();
    await expect(page.locator('.alert-success').first()).toBeVisible();

    // Il socio firma dal suo link, senza entrare nel gestionale
    await nuovaSessione(page);
    const { url } = fixture<FirmaVerbale>('firma-verbale', { socio });
    await page.goto(url);
    await expect(page.getByText('Si approva il programma.')).toBeVisible();
    await senzaScorrimento(page);
    await page.getByRole('button', { name: 'Mandamelo via email' }).click();
    await expect(page.getByText('Codice inviato per email.')).toBeVisible();
    const { codice } = fixture<FirmaVerbale>('firma-verbale', { socio });
    const firma = async (cifre: string): Promise<void> => {
        await page.getByLabel('Codice di 6 cifre').fill(cifre);
        await page.getByLabel(/Ho letto il verbale/).check();
        await page.getByRole('button', { name: 'Firma', exact: true }).click();
    };
    await firma('000000');
    await expect(page.getByText('Codice sbagliato.')).toBeVisible();
    await firma(codice as string);
    await expect(page.getByText('Hai firmato il verbale.')).toBeVisible();
    await expect(page.getByLabel('Codice di 6 cifre')).toHaveCount(0);

    // Da qui il testo è bloccato
    await loginAdmin(page);
    await apri();
    await expect(finestra.getByText('Firma con codice il')).toBeVisible();
    await expect(finestra.getByText('testo e allegati non si cambiano')).toBeVisible();
    await expect(riga.getByTitle('Modifica')).toHaveCount(0);
    await expect(riga.getByTitle('Elimina')).toHaveCount(0);
    await finestra.getByRole('button', { name: 'Ha firmato su carta' }).click();
    await expect(page.getByText('Firma su carta registrata.')).toBeVisible();
    await expect(riga.getByText('2/2', { exact: true })).toBeVisible();

    // Il libro si prepara in coda e arriva con una notifica; senza cron, come nel server delle prove, la pagina lo dice subito
    await page.getByRole('button', { name: 'Libro dei verbali' }).click();
    await page.locator('#libro-organo').selectOption('Consiglio Direttivo');
    await page.locator('#libro-anno').selectOption(giornoItaliano(0).slice(0, 4));
    await page.getByRole('button', { name: 'Prepara il PDF' }).click();
    await expect(page.getByText(/Il libro dei verbali è in preparazione|Per preparare il libro serve il cron/)).toBeVisible();

    // «Riapri» annulla le firme e il testo torna modificabile
    await apri();
    await finestra.getByRole('button', { name: 'Riapri' }).click();
    await expect(page.locator('.alert-success').first()).toBeVisible();
    await apri();
    await expect(finestra.getByText('Da firmare')).toHaveCount(2);
    await expect(riga.getByTitle('Modifica')).toHaveCount(1);
    await senzaScorrimento(page);
}

test.describe('Firma dei verbali con codice', () => {
    test.slow();
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'verbale'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'verbale-tel');
    });
});
