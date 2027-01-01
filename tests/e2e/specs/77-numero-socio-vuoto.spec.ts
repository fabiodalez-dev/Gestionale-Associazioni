import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { azzeraThrottle, giornoItaliano, loginAdmin } from '../helpers';

test.beforeEach(() => azzeraThrottle());

/** «N. socio» resta vuoto: prima la pagina ci scriveva un numero a caso (#511). */
test('nel registro dei volontari si iscrive chi non è socio senza toccare il numero', async ({ page }) => {
    const chiamate: string[] = [];
    page.on('request', (r) => { if (r.url().includes('notifications.php')) chiamate.push(r.url()); });
    await loginAdmin(page);

    await page.goto('/registro-volontari');
    await expect(page.locator('#numero_socio')).toHaveValue('');
    const cognome = `Senzascheda${Date.now()}`;
    await page.locator('#cognome').fill(cognome);
    await page.locator('#nome').fill('Ada');
    await page.locator('#nato_a').fill('Lecce');
    await page.locator('#nato_il').fill('1980-05-04');
    await page.locator('#residenza').fill('Via Roma 1, Lecce');
    await page.locator('#iniziato_il').fill(giornoItaliano(-1));
    await page.getByRole('button', { name: 'Iscrivi', exact: true }).click();
    await expect(page.locator('table').first()).toContainText(cognome);
    expect(chiamate).toEqual([]);
});

/** O chi ha il file vecchio nella cache del browser terrebbe il numero a caso. */
test('il service worker nuovo scarica i file dal server', async () => {
    const ascolti: Record<string, (evento: { waitUntil: (fine: Promise<unknown>) => void }) => void> = {};
    const chiesti: { url: string; cache?: string }[] = [];
    class Request { cache?: string; constructor(public url: string, opzioni?: { cache?: string }) { this.cache = opzioni?.cache; } }
    const caches = { open: async () => ({ addAll: async (richieste: Request[]) => { chiesti.push(...richieste); } }) };
    const self = { addEventListener: (nome: string, fai: (evento: { waitUntil: (fine: Promise<unknown>) => void }) => void) => { ascolti[nome] = fai; }, skipWaiting: () => undefined };
    runInContext(readFileSync('public/service-worker.js', 'utf8'), createContext({ self, caches, Request, URL }));

    let fine: Promise<unknown> = Promise.resolve();
    ascolti.install({ waitUntil: (p) => { fine = p; } });
    await fine;
    expect(chiesti.map((r) => r.url)).toContain('/assets/js/main.js');
    expect(chiesti.filter((r) => r.cache !== 'reload')).toEqual([]);
});
