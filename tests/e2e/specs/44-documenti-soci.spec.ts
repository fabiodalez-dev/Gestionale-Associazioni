import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, giornoItaliano, emailUnica, loginAdmin, loginSocio, SLUG, SOCIO_PASSWORD } from '../helpers';

/** Documento per i soci, richiesta di vedere un libro sociale e risposta. */

async function senzaScorrimento(page: Page): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

async function percorso(page: Page, prefisso: string): Promise<void> {
    page.on('dialog', (finestra) => finestra.accept());
    const email = emailUnica(prefisso);
    creaSocioConTessera(email, { password: SOCIO_PASSWORD });
    const nome = `${prefisso}-${Date.now()}.pdf`;

    // La segreteria carica un documento e lo mostra ai soci
    await loginAdmin(page);
    await page.goto('/documenti');
    await page.getByRole('button', { name: 'Carica Documento' }).click();
    const finestra = page.locator('#uploadModal');
    await expect(finestra).toBeVisible();
    await finestra.locator('#document_file').setInputFiles({ name: nome, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%prova\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF') });
    await finestra.locator('#categoria').fill('Regolamenti');
    await finestra.locator('button[type="submit"]', { hasText: 'Carica' }).click();
    const riga = page.locator('tbody tr', { hasText: nome });
    await expect(riga).toBeVisible();
    await expect(riga.getByText('Per i soci')).toHaveCount(0);
    await riga.getByRole('button', { name: 'Mostra ai soci' }).click();
    await expect(page.locator('tbody tr', { hasText: nome }).getByText('Per i soci')).toBeVisible();

    // Accende le richieste di consultazione
    await page.goto('/consultazioni');
    await page.locator('#attiva').check();
    await page.locator('#giorni_risposta').fill('15');
    await page.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText('Impostazioni salvate.')).toBeVisible();
    await senzaScorrimento(page);

    // Sul sito pubblico non c'è
    await page.goto(`/a/${SLUG}/trasparenza`);
    await expect(page.getByText(nome)).toHaveCount(0);

    // Il socio lo trova, lo scarica e chiede di vedere il libro dei soci
    await loginSocio(page, email);
    await page.goto('/area-soci/documenti');
    const scarico = page.waitForEvent('download');
    await page.getByRole('link', { name: nome }).click();
    expect((await scarico).suggestedFilename()).toBe(nome);
    await page.locator('#libro').selectOption('soci');
    await page.locator('#dettagli').fill(`Richiesta di ${prefisso}`);
    await page.getByRole('button', { name: 'Invia richiesta' }).click();
    await expect(page.getByText('In attesa di risposta')).toBeVisible();
    await senzaScorrimento(page);

    // La segreteria risponde con un appuntamento: per il libro dei soci non c'è la copia
    await page.goto('/consultazioni');
    await page.locator('tbody tr', { hasText: 'Socio E2E' }).filter({ hasText: 'Entro il' }).first().getByRole('link', { name: 'Apri' }).click();
    await expect(page.getByText(/^Richiesta di /)).toBeVisible();
    await expect(page.locator('#esito option')).toHaveText(['Appuntamento', 'Respinta']);
    await page.locator('#appuntamento_il').fill(`${giornoItaliano(7)}T17:30`);
    await page.locator('#risposta').fill('Ti aspettiamo in sede.');
    await senzaScorrimento(page);
    await page.getByRole('button', { name: 'Salva e avvisa' }).click();
    await expect(page.getByText(/Risposta salvata/)).toBeVisible();

    await page.goto('/area-soci/documenti');
    await expect(page.getByText('Ti aspettiamo in sede.')).toBeVisible();
    await expect(page.getByText(/alle 17:30/)).toBeVisible();
}

test.describe('Documenti per i soci e consultazione dei libri', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'doc-soci'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'doc-soci-tel');
    });
});
