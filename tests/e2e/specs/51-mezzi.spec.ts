import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, fixture, loginAdmin } from '../helpers';

/** Un bene diventa un mezzo, parte e rientra: chilometri in ordine e un viaggio per volta. */

async function percorso(page: Page, nome: string): Promise<void> {
    const mezzo = `${nome} ${Date.now()}`;
    const targa = `T${Date.now().toString().slice(-8)}`;
    const { attrezzatura_id: id } = fixture<{ attrezzatura_id: string }>('crea-attrezzatura', { titolo: mezzo, quantita: 1 });
    await loginAdmin(page);

    await page.goto(`/attrezzature/${id}`);
    const dati = page.locator('#mezzo');
    await dati.getByText('È un mezzo?').click();
    await dati.getByLabel('Targa').fill(targa);
    await dati.getByLabel('Chilometri').fill('1000');
    await dati.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText('Dati del mezzo salvati.')).toBeVisible();
    await dati.getByRole('link', { name: 'Foglio di viaggio' }).click();

    // Partenza
    const partenza = page.locator('#partenza');
    await expect(partenza.getByLabel('Chilometri alla partenza')).toHaveValue('1000');
    await partenza.getByLabel('Nome, se non è un socio').fill('Bruno Esterno');
    await partenza.getByLabel('Motivo').fill('Consegna pacchi');
    await partenza.getByRole('button', { name: 'Registra la partenza' }).click();
    await expect(page.getByText('Partenza registrata.')).toBeVisible();
    await expect(page.locator('#partenza')).toHaveCount(0);

    // Rientro: il campo non accetta meno chilometri della partenza
    const viaggio = page.locator('#in-viaggio');
    await expect(viaggio).toContainText('Bruno Esterno');
    const km = viaggio.getByLabel('Chilometri al rientro');
    await km.fill('999');
    expect(await km.evaluate((c: HTMLInputElement) => c.checkValidity())).toBe(false);
    await km.fill('1042');
    // La pagina resta aperta tre ore: l'ora proposta segue l'orologio
    const ora = viaggio.getByLabel('Rientro', { exact: true });
    const allApertura = await ora.inputValue();
    const dopo = (ore: number) => page.evaluate((o) => {
        const w = window as unknown as { orologio?: () => number };
        const vero = (w.orologio ??= Date.now.bind(Date));
        Date.now = () => vero() + o * 3600_000;
        // Intanto si è lavorato in un'altra scheda, o la pagina si chiuderebbe per inattività
        document.cookie = `sessione_contatto=${Date.now()}; path=/`;
        window.dispatchEvent(new Event('focus'));
    }, ore);
    await dopo(3);
    const minuti = (Date.parse(`${await ora.inputValue()}Z`) - Date.parse(`${allApertura}Z`)) / 60_000;
    expect(minuti).toBeGreaterThanOrEqual(120); // 120 o 240 nelle notti del cambio d'ora
    await dopo(0);
    // Quella scritta a mano non si tocca
    await ora.fill(allApertura);
    await dopo(3);
    await expect(ora).toHaveValue(allApertura);
    await dopo(0);
    const bottone = viaggio.getByRole('button', { name: 'Registra il rientro' });
    expect((await bottone.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(40);
    await bottone.click();
    await expect(page.getByText('Rientro registrato.')).toBeVisible();
    await expect(page.locator('#viaggi')).toContainText('42 km');
    await expect(page.locator('#partenza').getByLabel('Chilometri alla partenza')).toHaveValue('1042');

    // Niente scorrimento orizzontale della pagina
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test.describe('Mezzi e fogli di viaggio', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'Furgone'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'Pulmino');
    });
});
