import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, configuraPosta, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/** Comunicazioni programmate: si scrivono, si modificano, si annullano e si inviano subito. */

/** Data e ora per il campo datetime-local, a N giorni da oggi. */
const traGiorni = (giorni: number, ora: string): string => `${new Date(Date.now() + giorni * 86_400_000).toISOString().slice(0, 10)}T${ora}`;

const testoEditor = (page: Page) => page.frameLocator('#gjs-editor iframe.gjs-frame').getByText('{NOME}').first();

async function programma(page: Page, oggetto: string): Promise<void> {
    await page.goto('/comunicazioni');
    // Il modello riempie l'editor e l'oggetto
    await page.locator('#template_select').selectOption('comunicazione');
    await page.locator('#subject').fill(oggetto);
    await expect(testoEditor(page)).toBeVisible();
    // Con una data il pulsante non parla più di invio immediato
    await expect(page.getByRole('button', { name: 'Accoda invio' })).toBeVisible();
    await page.locator('#invia_dal').fill(traGiorni(10, '09:00'));
    await expect(page.getByRole('button', { name: 'Accoda invio' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Programma invio' }).click();
    await expect(page).toHaveURL(/\/comunicazioni\/programmate$/);
}

async function percorso(page: Page, nome: string): Promise<void> {
    const oggetto = `Avviso ${nome} ${Date.now()}`;
    creaSocioConTessera(emailUnica(nome));
    await loginAdmin(page);
    page.on('dialog', (finestra) => finestra.accept());

    // La prima apertura crea i modelli dell'associazione
    await page.goto('/email/templates');
    await programma(page, oggetto);
    const scheda = page.locator('.card', { hasText: oggetto });
    await expect(scheda).toContainText('Programmata');
    await expect(scheda).toContainText('A partire dalle 09:00');
    await expect(scheda).toContainText('Tutti i soci attivi');

    // Modifica: il testo scritto torna nell'editor e l'ora cambia
    await scheda.getByRole('link', { name: 'Modifica' }).click();
    await expect(page.locator('#subject')).toHaveValue(oggetto);
    await expect(page.locator('#invia_dal')).toHaveValue(traGiorni(10, '09:00'));
    await expect(testoEditor(page)).toBeVisible();
    await page.locator('#subject').fill(`${oggetto} bis`);
    await page.locator('#invia_dal').fill(traGiorni(12, '18:30'));
    await page.locator('button[type="submit"]', { hasText: 'Salva' }).click();
    await expect(scheda).toContainText(`${oggetto} bis`);
    await expect(scheda).toContainText('A partire dalle 18:30');

    // Invia subito: finisce in coda e non si può più toccare
    await scheda.getByRole('button', { name: 'Invia subito' }).click();
    await expect(page.getByText(/\d+ email in coda di invio/)).toBeVisible();
    await expect(scheda).toContainText('Messa in coda');
    await expect(scheda.getByRole('button')).toHaveCount(0);

    // Annulla
    await programma(page, `${oggetto} annullato`);
    const annullata = page.locator('.card', { hasText: `${oggetto} annullato` });
    await annullata.getByRole('button', { name: 'Annulla' }).click();
    await expect(annullata).toContainText('Annullata');

    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test.describe('Invii programmati', () => {
    test.describe.configure({ timeout: 60_000 });
    test.beforeAll(() => configuraPosta(true));
    test.afterAll(() => configuraPosta(false));
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'pc'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'telefono');
    });
});
