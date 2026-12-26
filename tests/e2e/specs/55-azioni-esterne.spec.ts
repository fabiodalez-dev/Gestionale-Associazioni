import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/**
 * Azioni esterne: creazione, pulsanti nel menu, nella scheda e nell'elenco,
 * esito. Nessun programma vero viene chiamato: l'indirizzo è multicast, il
 * collegamento fallisce subito e non esce dalla macchina. La risposta riuscita
 * e il collegamento da aprire sono nelle prove PHPUnit.
 */
const INDIRIZZO = 'https://239.255.255.250/azione';

async function creaAzione(page: Page, nome: string, posizioni: string[]): Promise<void> {
    await page.goto('/azioni-esterne');
    await page.getByLabel('Nome del pulsante *').fill(nome);
    await page.locator('label.btn', { hasText: 'Stampante' }).click();
    for (const posizione of posizioni) {
        await page.getByLabel(posizione).check();
    }

    // Un indirizzo interno non passa, e quello che è già scritto resta
    await page.getByLabel('Indirizzo del programma *').fill('https://127.0.0.1/azione');
    await page.locator('button[type="submit"]', { hasText: 'Aggiungi' }).click();
    await expect(page.getByText('Serve un indirizzo pubblico')).toBeVisible();
    await expect(page.getByLabel('Nome del pulsante *')).toHaveValue(nome);
    await expect(page.getByRole('radio', { name: 'Stampante' })).toBeChecked();

    await page.getByLabel('Indirizzo del programma *').fill(INDIRIZZO);
    await page.locator('button[type="submit"]', { hasText: 'Aggiungi' }).click();
    const segreto = page.locator('code', { hasText: /^azsec_/ });
    await expect(segreto).toBeVisible();
    await page.reload();
    await expect(segreto).toHaveCount(0);
}

async function eliminaAzione(page: Page, nome: string): Promise<void> {
    await page.goto('/azioni-esterne');
    await page.locator('main').getByRole('link', { name: nome }).click();
    await page.locator('button[type="submit"]', { hasText: 'Elimina' }).click();
    await expect(page.getByText('Azione eliminata.')).toBeVisible();
}

test.describe('Azioni esterne', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer: dal menu, dall\'elenco e nel registro', async ({ page }) => {
        const nome = `Buste ${Date.now()}`;
        const messaggi: string[] = [];
        page.on('dialog', (finestra) => {
            messaggi.push(finestra.message());
            void finestra.accept();
        });
        creaSocioConTessera(emailUnica('azioni-1'));
        creaSocioConTessera(emailUnica('azioni-2'));
        await loginAdmin(page);
        await creaAzione(page, nome, ['Menu laterale', 'Elenco dei soci, su quelli scelti']);

        await page.locator('#mainSidebar').getByRole('button', { name: nome }).click();
        await expect(page).toHaveURL(/\/azioni-esterne\/esito\//);
        await expect(page.getByText('La richiesta non è riuscita.')).toBeVisible();
        expect(messaggi[0]).toContain('239.255.255.250');

        // Nell'elenco il pulsante segue la selezione e non tocca le altre azioni in blocco
        await page.goto('/soci');
        const pulsante = page.locator('#bulkBar').getByRole('button', { name: nome });
        await expect(pulsante).toBeHidden();
        await page.locator('.socio-check').nth(0).check();
        await page.locator('.socio-check').nth(1).check();
        await expect(pulsante).toBeVisible();
        await expect(page.locator('#bulkApplica')).toBeVisible();
        await pulsante.click();
        await expect(page).toHaveURL(/\/azioni-esterne\/esito\//);
        await page.getByRole('link', { name: 'Torna al gestionale' }).click();
        await expect(page).toHaveURL(/\/soci$/);

        await page.goto('/azioni-esterne');
        const riga = page.locator('tr', { hasText: nome }).filter({ hasText: 'Elenco' }).filter({ hasText: 'Non riuscita' });
        await expect(riga.locator('td').nth(4)).toHaveText('2');
        await eliminaAzione(page, nome);
        await page.goto('/dashboard');
        await expect(page.locator('#mainSidebar').getByRole('button', { name: nome })).toHaveCount(0);
    });

    test('da telefono: dalla scheda del socio', async ({ page }) => {
        const nome = `Buste tel ${Date.now()}`;
        page.on('dialog', (finestra) => void finestra.accept());
        const { socio_id } = creaSocioConTessera(emailUnica('azioni-tel'));
        await page.setViewportSize({ width: 390, height: 780 });
        await loginAdmin(page);
        await creaAzione(page, nome, ['Scheda del socio']);

        await page.goto(`/soci/${socio_id}`);
        const pulsante = page.locator('.profile-actions').getByRole('button', { name: nome });
        expect((await pulsante.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(40);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        await pulsante.click();
        await expect(page.getByText('La richiesta non è riuscita.')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        await page.getByRole('link', { name: 'Torna al gestionale' }).click();
        await expect(page).toHaveURL(new RegExp(`/soci/${socio_id}$`));

        await eliminaAzione(page, nome);
    });
});
