import { expect, test } from '@playwright/test';
import { azzeraThrottle, emailUnica, fixture, loginAdmin } from '../helpers';

/** Domande su carta: dalla scheda inserita a mano alla seduta, con la scelta sulla scheda di chi è respinto. */
test('una domanda su carta entra in seduta e la scheda di chi è respinto resta', async ({ page }) => {
    test.slow();
    azzeraThrottle();
    const scheda = () => fixture<{ socio_id: string }>('crea-socio-con-tessera', { email: emailUnica('carta'), 'senza-tessera': 1, 'in-attesa': 1 }).socio_id;
    const [ammesso, respinto] = [scheda(), scheda()];
    const { riunione_id: riunione } = fixture<{ riunione_id: string }>('crea-riunione', { titolo: `Carta ${Date.now()}`, svolta: 1 });
    const oggi = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Rome' });

    await loginAdmin(page);
    await page.goto('/richieste-iscrizione');
    await page.locator('summary', { hasText: 'Domande presentate su carta' }).click();
    for (const id of [ammesso, respinto]) {
        await page.locator(`#cartacea-${id}`).fill(oggi);
    }
    await page.getByRole('button', { name: 'Registra le domande' }).click();
    await expect(page.getByText('2 domande registrate')).toBeVisible();

    // Dalla scheda del socio non si decide più
    await page.goto(`/soci/${ammesso}/modifica`);
    await expect(page.getByText('C\'è una domanda di iscrizione da decidere')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Approva pre-iscrizione' })).toHaveCount(0);

    await page.goto('/richieste-iscrizione');
    await page.locator('#sedutaRiunione').selectOption(riunione);
    for (const id of [ammesso, respinto]) {
        await page.locator('tr', { has: page.locator(`a[href$="/soci/${id}"]`) }).getByLabel(/per la seduta/i).check();
    }
    await page.getByRole('button', { name: 'Porta in seduta' }).click();
    await expect(page.getByText('2 domande portate in seduta.')).toBeVisible();

    // Per chi è respinto compare la scelta; una scheda inserita a mano di partenza si conserva
    const righe = page.locator('#moduloDelibera li.list-group-item');
    const riga = righe.nth(1);
    await expect(riga.getByLabel('Scheda di chi è respinto')).toBeHidden();
    await righe.nth(0).locator('.esito-candidato').selectOption('ammesso');
    await riga.locator('.esito-candidato').selectOption('respinto');
    await expect(riga.getByLabel('Scheda di chi è respinto')).toHaveValue('1');
    await riga.getByLabel(/Motivo del rifiuto/).fill('Domanda incompleta');
    await riga.getByLabel('Favorevoli').fill('0');
    await riga.getByLabel('Contrari').fill('1');
    await riga.getByLabel('Astenuti').fill('0');
    await page.locator('#deliberaNumero').fill('8/E2E');
    await page.locator('#deliberaData').fill(oggi);

    // La conferma avverte solo se una scheda si elimina
    const messaggi: string[] = [];
    let accetta = false;
    page.on('dialog', async (finestra) => {
        messaggi.push(finestra.message());
        await (accetta ? finestra.accept() : finestra.dismiss());
    });
    await riga.getByLabel('Scheda di chi è respinto').selectOption('0');
    await page.getByRole('button', { name: 'Registra la delibera' }).click();
    await expect.poll(() => messaggi.length).toBe(1);
    expect(messaggi[0]).toContain('una scheda verrà eliminata definitivamente');
    await riga.getByLabel('Scheda di chi è respinto').selectOption('1');
    accetta = true;
    await page.getByRole('button', { name: 'Registra la delibera' }).click();
    await expect(page.getByText('Delibera registrata.')).toBeVisible();
    expect(messaggi[1]).not.toContain('ATTENZIONE');
    await expect(page.getByText('Scheda conservata come «Non ammesso».')).toBeVisible();

    // Fuori dall'elenco dei soci, ma si ritrova con il suo stato
    await page.goto('/soci?status=Non%20ammesso');
    await expect(page.locator('#sociResults tbody .badge', { hasText: 'Non ammesso' }).first()).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
});
