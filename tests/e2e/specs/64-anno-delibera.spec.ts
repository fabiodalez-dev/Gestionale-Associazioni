import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, emailUnica, fixture, loginAdmin } from '../helpers';

/**
 * Issue #268: con una delibera di un anno già finito la pagina avvisa e chiede per quale anno creare quota e tessera.
 * Le domande sono su carta, così possono avere una data dell'anno scorso.
 */
const oggi = () => new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Rome' });

/** Una scheda in attesa con la domanda su carta del 20 dicembre scorso. */
async function domanda(page: Page, finito: number): Promise<string> {
    const { socio_id: socio } = fixture<{ socio_id: string }>('crea-socio-con-tessera', { email: emailUnica('anno-delibera'), 'senza-tessera': 1, 'in-attesa': 1 });
    await page.goto('/richieste-iscrizione');
    await page.locator('summary', { hasText: 'Domande presentate su carta' }).click();
    await page.locator(`#cartacea-${socio}`).fill(`${finito}-12-20`);
    await page.getByRole('button', { name: 'Registra le domande' }).click();
    await expect(page.getByText('Domanda registrata')).toBeVisible();
    return socio;
}

/** L'avviso segue la data, la scelta e la spunta sulla quota; alla fine resta scelto l'anno finito con la scadenza di oggi. */
async function scegliAnnoFinito(page: Page, modulo: string, finito: number): Promise<void> {
    const form = page.locator(modulo);
    const data = form.locator('[name="delibera_data"]');
    const avviso = form.locator('[data-anno-delibera]');
    const scadenza = form.getByLabel('La quota va pagata entro il');
    const quota = form.locator('[name="genera_quota"][type="checkbox"]');

    await data.fill(oggi());
    await expect(avviso).toBeHidden();
    // Per l'anno in corso la data è facoltativa: vuota, vale il termine dell'associazione
    await expect(scadenza).toBeVisible();
    await expect(scadenza).not.toHaveAttribute('required');
    await expect(form.getByText('Se la lasci vuota')).toBeVisible();
    // Verso la fine dell'anno si può scegliere il prossimo; con una delibera dell'anno finito no
    const prossimo = form.locator('#annoProssimo');
    const sceglibile = await prossimo.count() > 0;
    if (sceglibile) {
        await prossimo.check();
        await expect(form.getByText(`Genera la quota associativa ${finito + 2}`)).toBeVisible();
        await prossimo.uncheck();
    }
    await data.fill(`${finito}-12-30`);
    await expect(avviso).toBeVisible();
    if (sceglibile) await expect(prossimo).toBeHidden();
    await expect(avviso).toContainText(`Se scegli ${finito}`);
    await expect(avviso).toContainText('servirà un\'altra quota');
    // In partenza vale l'anno in corso
    await expect(avviso.getByLabel(`Anno ${finito + 1}, in corso`)).toBeChecked();
    await expect(scadenza).not.toHaveAttribute('required');
    await expect(form.getByText(`Genera la quota associativa ${finito + 1}`)).toBeVisible();

    await avviso.getByLabel(`Anno ${finito}`, { exact: true }).check();
    await expect(scadenza).toHaveAttribute('required');
    await expect(form.getByText('Se la lasci vuota')).toBeHidden();
    await expect(form.getByText(`Genera la quota associativa ${finito}`)).toBeVisible();
    await quota.uncheck();
    await expect(scadenza).toBeHidden();
    await quota.check();
    await scadenza.fill(oggi());
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test.describe('Delibera di un anno già finito', () => {
    test.slow();
    test.beforeEach(() => azzeraThrottle());

    test('nella seduta del direttivo', async ({ page }) => {
        const finito = Number(oggi().slice(0, 4)) - 1;
        const { riunione_id: riunione } = fixture<{ riunione_id: string }>('crea-riunione', { titolo: `Anno ${Date.now()}`, svolta: 1, anno: finito });
        await loginAdmin(page);
        const socio = await domanda(page, finito);
        await page.locator('#sedutaRiunione').selectOption(riunione);
        await page.locator('tr', { has: page.locator(`a[href$="/soci/${socio}"]`) }).getByLabel(/per la seduta/i).check();
        await page.getByRole('button', { name: 'Porta in seduta' }).click();
        await page.getByRole('button', { name: 'Segna tutti ammessi' }).click();
        await page.locator('#deliberaNumero').fill('9/E2E');

        await scegliAnnoFinito(page, '#moduloDelibera', finito);
        page.on('dialog', (finestra) => finestra.accept());
        await page.getByRole('button', { name: 'Registra la delibera' }).click();
        await expect(page.getByText('Delibera registrata.')).toBeVisible();
        await expect(page.getByText(`Quota per l'anno ${finito}, quota da pagare entro il`)).toBeVisible();
    });

    test('nell\'approvazione singola, da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const finito = Number(oggi().slice(0, 4)) - 1;
        await loginAdmin(page);
        const socio = await domanda(page, finito);
        await page.locator('tr', { has: page.locator(`a[href$="/soci/${socio}"]`) }).getByRole('button', { name: 'Approva' }).click();
        await expect(page.locator('#modalApprova')).toBeVisible();

        await scegliAnnoFinito(page, '#formApprova', finito);
        await page.locator('#formApprova').getByRole('button', { name: 'Approva' }).click();
        await expect(page.getByText('Richiesta approvata')).toBeVisible();
    });
});
