import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaEvento, creaSocioConTessera, emailUnica, fixture } from '../helpers';

/**
 * Issue #417 — /checkin senza segnale: le letture restano sul telefono, la
 * pagina si riapre e al ritorno della rete partono da sole.
 */
test.describe('Check-in senza rete', () => {
    test.beforeEach(() => azzeraThrottle());

    async function apri(page: Page, titolo: string): Promise<void> {
        await page.goto('/checkin');
        await page.locator('#apiKeyInput').fill(fixture<{ chiave: string }>('crea-chiave-checkin').chiave);
        await page.locator('#btnSetup').click();
        await page.locator('.event-card', { hasText: titolo }).click();
        await expect(page.locator('#screen-checkin')).toBeVisible();
    }

    async function leggi(page: Page, codice: string): Promise<void> {
        await page.locator('#manualInput').fill(codice);
        await page.locator('#manualForm button[type="submit"]').click();
    }

    test('le letture aspettano, sopravvivono alla ricarica e partono al ritorno della rete', async ({ page, context }) => {
        const evento = creaEvento({ titolo: `Rifugio ${Date.now()}`, capienza: 50 });
        const soci = [1, 2].map((i) => creaSocioConTessera(emailUnica(`rifugio-${i}`)));
        await apri(page, evento.titolo);

        await leggi(page, soci[0].numero_tessera!);
        await expect(page.locator('#checkin-counter')).toHaveText('1');

        // La pagina è al sicuro nella cache prima di perdere il segnale
        await expect.poll(() => page.evaluate(async () => (await caches.match('/checkin')) !== undefined), { timeout: 15_000 }).toBe(true);
        await context.setOffline(true);
        await expect(page.locator('#testo-coda')).toContainText('Senza rete');

        await leggi(page, soci[1].numero_tessera!);
        await expect(page.locator('#result-overlay')).toContainText('non verificata');
        await page.locator('#result-overlay').click();
        await leggi(page, 'T-INESISTENTE');
        await page.locator('#result-overlay').click();
        // Lo stesso codice due volte aspetta una volta sola
        await leggi(page, 't-inesistente');
        await expect(page.locator('#result-overlay')).toContainText('Già in attesa');
        await expect(page.locator('#testo-coda')).toContainText('2 letture da inviare');
        await expect(page.locator('#checkin-counter')).toHaveText('1');

        // Ricaricata senza rete, la pagina riparte dallo stesso evento
        await page.reload();
        await expect(page.locator('#checkin-event-name')).toHaveText(evento.titolo);
        await expect(page.locator('#testo-coda')).toContainText('2 letture da inviare');

        await context.setOffline(false);
        await expect(page.locator('#checkin-counter')).toHaveText('2', { timeout: 15_000 });
        await expect(page.locator('#elenco-respinte')).toContainText('T-INESISTENTE');
        await expect(page.locator('#btnSincronizza')).toBeHidden();
        await page.locator('#btnRespinteViste').click();
        await expect(page.locator('#stato-coda')).toBeHidden();
    });

    test('uscire con letture in attesa chiede conferma', async ({ page, context }) => {
        const evento = creaEvento({ titolo: `Bivacco ${Date.now()}`, capienza: 50 });
        await apri(page, evento.titolo);
        // Il server non risponde ma la rete c'è: la lettura resta in coda
        await page.route('**/api/v1/eventi/*/checkin', (r) => r.fulfill({ status: 503, body: 'manutenzione' }));
        await leggi(page, 'T-1');
        await expect(page.locator('#testo-coda')).toContainText('1 lettura da inviare');
        await page.locator('#result-overlay').click();
        await page.locator('#btnChangeEvent').click();

        page.once('dialog', (d) => d.dismiss());
        await page.locator('#btnLogout').click();
        await expect(page.locator('#screen-events')).toBeVisible();
        page.once('dialog', (d) => d.accept());
        await page.locator('#btnLogout').click();
        await expect(page.locator('#screen-setup')).toBeVisible();
        await expect(page.locator('#stato-coda')).toBeHidden();
        expect(await page.evaluate(() => [localStorage.getItem('checkin_coda'), sessionStorage.getItem('checkin_api_key')])).toEqual([null, null]);
        await context.setOffline(false);
    });
});
