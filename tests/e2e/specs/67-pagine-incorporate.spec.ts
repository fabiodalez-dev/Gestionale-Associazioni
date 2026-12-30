import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { expect, test } from '@playwright/test';
import { SLUG, loginAdmin, nuovaSessione } from '../helpers';

/**
 * Issue #289: il codice preso dalle impostazioni mostra gli eventi in una pagina del sito dell'associazione, con
 * l'altezza giusta; da un altro sito il browser non la mostra. «localhost» fa da sito, il gestionale è 127.0.0.1.
 * Il sito è un server vero: da una pagina simulata con route() Chrome blocca le cornici verso indirizzi locali.
 */
test("eventi dentro il sito dell'associazione", async ({ page }) => {
    let codice = '';
    const server = createServer((_, risposta) => risposta.writeHead(200, { 'Content-Type': 'text/html' }).end(`<!doctype html><h1>Sito</h1>${codice}`));
    await new Promise<void>((pronto) => server.listen(0, '127.0.0.1', pronto));
    const porta = (server.address() as AddressInfo).port;
    const sito = `http://localhost:${porta}`;
    await loginAdmin(page);
    await page.goto('/configurazioni?section=moduli');
    await page.locator('#mod_sito').fill(sito);
    await page.getByRole('button', { name: 'Salva moduli pubblici' }).click();
    // Si aspetta la pagina ricaricata: in quella di prima il codice è ancora vuoto
    await expect(page.locator('#codice_eventi')).toHaveValue(new RegExp(`/a/${SLUG}/eventi\\?incorporato=1`));
    codice = await page.locator('#codice_eventi').inputValue();
    await nuovaSessione(page);

    await page.goto(`${sito}/pagina-del-sito`);
    const dentro = page.frameLocator('#gestionale-eventi');
    await expect(dentro.getByRole('heading', { name: 'Eventi in programma' })).toBeVisible();
    await expect(dentro.locator('#navPubblico')).toHaveCount(0);
    await expect.poll(() => page.locator('#gestionale-eventi').evaluate((f) => (f as HTMLIFrameElement).style.height)).not.toBe('700px');
    // I filtri restano dentro la pagina del sito
    await dentro.locator('#filtro-q').fill('nessun evento con questo nome');
    await expect(dentro.getByText('Nessun evento corrisponde ai filtri scelti.')).toBeVisible();
    expect(page.url()).toBe(`${sito}/pagina-del-sito`);
    // Azzerandoli o tornando indietro resta la pagina incorporata, non quella con il menu
    const nascosto = dentro.locator('input[type="hidden"][name="incorporato"]');
    const ricarica = page.waitForResponse((r) => r.url().includes('/eventi?') && !new URL(r.url()).searchParams.get('q'));
    await dentro.locator('[data-azzera-filtri]:visible').first().click();
    expect(new URL((await ricarica).url()).searchParams.get('incorporato')).toBe('1');
    await expect(dentro.locator('#filtro-q')).toHaveValue('');
    await expect(nascosto).toHaveValue('1');
    // Non goBack(): aspetta la pagina principale, e qui cambia solo la cornice
    await page.evaluate(() => history.back());
    await expect(dentro.locator('#filtro-q')).toHaveValue('nessun evento con questo nome');
    await expect(nascosto).toHaveValue('1');
    await expect(dentro.locator('#navPubblico')).toHaveCount(0);

    const rifiutata = page.waitForEvent('requestfailed', (richiesta) => richiesta.url().includes('incorporato=1'));
    await page.goto(`http://altro.localhost:${porta}/pagina-del-sito`);
    expect((await rifiutata).failure()?.errorText).toContain('ERR_BLOCKED_BY_RESPONSE');
    await expect(dentro.getByRole('heading', { name: 'Eventi in programma' })).toHaveCount(0);
    server.closeAllConnections();
    server.close();
});
