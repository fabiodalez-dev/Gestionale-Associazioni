import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, giornoItaliano, emailUnica, fixture, loginAdmin } from '../helpers';

/** Controlli di un bene: scadenza, intervento con uscita e file, bene fermo che non si presta. */

const italiana = (iso: string): string => iso.split('-').reverse().join('/');

async function percorso(page: Page, nome: string): Promise<void> {
    const bene = `${nome} ${Date.now()}`;
    const { attrezzatura_id: id } = fixture<{ attrezzatura_id: string }>('crea-attrezzatura', { titolo: bene, quantita: 1 });
    creaSocioConTessera(emailUnica('controlli'));
    await loginAdmin(page);
    await page.goto(`/attrezzature/${id}`);

    // Nuovo controllo
    const controlli = page.locator('#controlli');
    await controlli.getByText('Nuovo controllo').click();
    const nuovo = controlli.locator('form[action$="/controlli"]');
    await nuovo.getByLabel('Controllo', { exact: true }).fill('Revisione');
    await nuovo.getByLabel('Ogni quanti mesi').fill('12');
    await nuovo.getByLabel('Prossima data').fill(giornoItaliano(20));
    await nuovo.getByLabel('Fornitore').fill('Officina Verdi');
    await nuovo.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText('Controllo aggiunto.')).toBeVisible();
    const scheda = controlli.locator('[data-controllo]', { hasText: 'Revisione' });
    await expect(scheda).toContainText(italiana(giornoItaliano(20)));

    // È nello scadenzario
    await page.goto('/scadenzario?tipo=attrezzatura');
    await expect(page.getByText(`Revisione — ${bene}`)).toBeVisible();
    await page.goto(`/attrezzature/${id}`);

    // Senza il costo l'uscita non parte, e il modulo resta aperto con i dati scritti
    await scheda.getByText('Registra intervento').click();
    const fatto = scheda.locator('form[action$="/interventi"]');
    await fatto.getByLabel('Nota', { exact: true }).fill('Tutto regolare');
    await fatto.getByLabel('Uscita in prima nota').selectOption('bonifico');
    await fatto.getByRole('button', { name: 'Registra', exact: true }).click();
    await expect(page.getByText('Per l\'uscita in prima nota serve il costo.')).toBeVisible();
    await expect(fatto.getByLabel('Nota', { exact: true })).toHaveValue('Tutto regolare');

    await fatto.getByLabel('Costo (€)').fill('79,50');
    await fatto.locator('input[name="file"]').setInputFiles({ name: 'verbale.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%%EOF\n') });
    await fatto.getByRole('button', { name: 'Registra', exact: true }).click();
    await expect(page.getByText('Intervento registrato, anche in prima nota.')).toBeVisible();
    await expect(scheda).not.toContainText(italiana(giornoItaliano(20)));
    const interventi = page.locator('#interventi');
    await expect(interventi.locator('.badge', { hasText: 'In prima nota' })).toBeVisible();
    await expect(interventi.getByText('File (1)')).toBeVisible();
    await expect(interventi.getByText('€ 79,50')).toBeVisible();

    // Niente scorrimento orizzontale della pagina
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

    // Fuori uso: nei prestiti non si può scegliere
    await page.goto(`/attrezzature?search=${encodeURIComponent(bene)}`);
    await page.locator('.btn-edit-attrezzatura').first().click();
    const finestra = page.locator('#attrezzaturaModal');
    await expect(finestra).toBeVisible();
    await finestra.locator('#attrezzatura_stato').selectOption('fuori_uso');
    await finestra.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText('Attrezzatura aggiornata con successo.')).toBeVisible();
    await page.goto('/prestiti');
    const opzione = page.locator(`#prestito_attrezzatura_id option[value="${id}"]`);
    await expect(opzione).toHaveText(/fuori uso/);
    await expect(opzione).toBeDisabled();
}

test.describe('Controlli e interventi delle attrezzature', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'Defibrillatore'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'Estintore');
    });
});
