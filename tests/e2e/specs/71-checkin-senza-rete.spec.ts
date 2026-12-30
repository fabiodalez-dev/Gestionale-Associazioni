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

    // La suite blocca i service worker: qui sono loro a tenere la pagina senza rete
    test.describe('con il service worker', () => {
        test.use({ serviceWorkers: 'allow' });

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

        test('la pagina resta disponibile senza rete anche se il service worker si aggiorna', async ({ page }) => {
            await page.goto('/checkin');
            const conservata = () => page.evaluate(async () => (await caches.match('/checkin')) !== undefined);
            await expect.poll(conservata, { timeout: 15_000 }).toBe(true);
            // Quello nuovo butta via la cache del vecchio e prende il controllo della pagina
            await page.evaluate(async () => {
                for (const nome of await caches.keys()) await caches.delete(nome);
                navigator.serviceWorker.dispatchEvent(new Event('controllerchange'));
            });
            await expect.poll(conservata, { timeout: 15_000 }).toBe(true);
        });
    });

    test('la lettura resta dell\'evento in cui è stata fatta, e senza rete si può cambiare evento o uscire', async ({ page, context }) => {
        const primo = creaEvento({ titolo: `Malga ${Date.now()}`, capienza: 50 });
        const secondo = creaEvento({ titolo: `Baita ${Date.now()}`, capienza: 50 });
        await apri(page, primo.titolo);

        // Il server tiene in sospeso la risposta mentre l'operatore cambia evento
        let rispondi = (): void => undefined;
        const attesa = new Promise<void>((fatto) => { rispondi = fatto; });
        await page.route('**/api/v1/eventi/*/checkin', async (r) => { await attesa; await r.fulfill({ status: 503, body: 'manutenzione' }); });
        await leggi(page, 'T-SOSPESO');
        // L'elenco si ricarica: si sceglie da quello nuovo, non da quello ancora a schermo
        const elenco = page.waitForResponse((r) => r.url().includes('/eventi?limit=100'));
        await page.locator('#btnChangeEvent').click();
        await (await elenco).finished();
        await page.locator('.event-card', { hasText: secondo.titolo }).click();
        rispondi();
        await expect(page.locator('#testo-coda')).toContainText('1 lettura da inviare');
        const coda = await page.evaluate(() => JSON.parse(localStorage.getItem('checkin_coda') ?? '[]'));
        expect(coda.map((r: { evento: string; titolo: string }) => [r.evento, r.titolo])).toEqual([[primo.evento_id, primo.titolo]]);
        await page.locator('#result-overlay').click();

        await context.setOffline(true);
        await page.locator('#btnChangeEvent').click();
        await expect(page.locator('#events-list')).toContainText('forse manca la rete');
        await page.locator('#btnTornaScanner').click();
        await expect(page.locator('#checkin-event-name')).toHaveText(secondo.titolo);
        await page.locator('#btnChangeEvent').click();
        page.once('dialog', (d) => d.accept());
        await page.locator('#btnLogout').click();
        await expect(page.locator('#screen-setup')).toBeVisible();
        expect(await page.evaluate(() => localStorage.getItem('checkin_coda'))).toBeNull();
        await context.setOffline(false);
    });

    test('se il controllo della chiave resta appeso si torna allo scanner', async ({ page }) => {
        const evento = creaEvento({ titolo: `Capanna ${Date.now()}`, capienza: 50 });
        await apri(page, evento.titolo);
        await page.route('**/api/v1/eventi/*/checkin', (r) => r.fulfill({ status: 503, body: 'manutenzione' }));
        await leggi(page, 'T-INESISTENTE');
        await expect(page.locator('#testo-coda')).toContainText('1 lettura da inviare');

        // Poco segnale: la richiesta parte ma la risposta non arriva mai
        let richieste = 0;
        await page.route('**/api/v1/', () => { richieste++; });
        await page.clock.install();
        await page.reload();
        await expect.poll(() => richieste).toBe(1);
        await expect(page.locator('#screen-checkin')).toBeHidden();
        await page.unroute('**/api/v1/eventi/*/checkin');
        await page.clock.runFor(15_000);
        await expect(page.locator('#checkin-event-name')).toHaveText(evento.titolo);
        await expect(page.locator('#screen-checkin')).toBeVisible();
        // Quello che aspettava parte da solo, senza toccare niente
        await expect(page.locator('#elenco-respinte')).toContainText('T-INESISTENTE');

        // Lo stesso con «Connetti», dopo aver chiuso la scheda
        await page.evaluate(() => sessionStorage.clear());
        await page.reload();
        await page.locator('#apiKeyInput').fill('una-chiave');
        await page.locator('#btnSetup').click();
        await expect.poll(() => richieste).toBe(2);
        await page.clock.runFor(15_000);
        await expect(page.locator('#setup-error')).toContainText('Errore di connessione');
        await page.locator('#btnSenzaRete').click();
        await expect(page.locator('#checkin-event-name')).toHaveText(evento.titolo);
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
