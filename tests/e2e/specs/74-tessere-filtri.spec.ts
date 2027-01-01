import { expect, test } from '@playwright/test';
import { creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/** Stampa, esportazioni, titolo e vista da salvare seguono i filtri scelti senza ricaricare (#482). */
test('cambiando i filtri delle tessere cambiano anche i link e la vista da salvare', async ({ page }) => {
    creaSocioConTessera(emailUnica('filtri-oggi'));
    const vecchio = creaSocioConTessera(emailUnica('filtri-ieri'), { scaduta: 1 });
    await loginAdmin(page);
    await page.goto('/tessere');

    // Niente nome esatto: l'icona entra nel nome del link
    const csv = page.locator('a[data-link-filtrato]:not([target])');
    const filtri = async (link = csv) => Object.fromEntries(new URL((await link.getAttribute('href'))!, page.url()).searchParams);
    const annoIniziale = (await filtri()).anno;
    const altroAnno = (await page.locator('#filtroAnno option').evaluateAll((o) => o.map((x) => (x as HTMLOptionElement).value))).find((a) => a !== annoIniziale)!;

    await page.evaluate(() => { (window as unknown as { segno: boolean }).segno = true; });
    // La tabella dei dati aperta resta aperta, l'altra chiusa
    const tabelle = page.locator('#graficiTessere details');
    await tabelle.first().locator('summary').click();
    // La prima risposta arriva dopo la seconda: vale comunque l'ultima scelta
    let prima = true;
    await page.route('**/tessere?*ajax=1', async (r) => {
        if (prima) {
            prima = false;
            await new Promise((ok) => setTimeout(ok, 1500));
        }
        await r.continue().catch(() => undefined);
    });
    await page.locator('#filtroStato').selectOption('Sospesa');
    await page.locator('#filtroStato').selectOption('all');
    await page.locator('#filtroAnno').selectOption(altroAnno);
    await page.locator('#filtroSearch').fill('nessuna-tessera-cosi');
    await expect(page.locator('#countBadge')).toHaveText('0');
    await expect(tabelle).toHaveCount(0);
    await page.locator('#filtroSearch').fill(vecchio.numero_tessera!);
    await expect.poll(async () => (await filtri()).search).toBe(vecchio.numero_tessera);
    await expect(page.locator('#risultatiContainer')).toContainText(vecchio.numero_tessera!);
    await page.waitForTimeout(1700);

    // Nessuna ricarica: chi apre «Modifica» subito dopo una ricerca non se la vede chiudere
    expect(await page.evaluate(() => (window as unknown as { segno?: boolean }).segno === true)).toBe(true);
    expect(await filtri()).toEqual({ anno: altroAnno, search: vecchio.numero_tessera, stato: 'all' });
    await expect(page.locator('#annoTitolo')).toHaveText(altroAnno);
    await expect(page.locator('#countBadge')).toHaveText('1');
    await expect(page.locator('#chartTesserati')).toHaveAttribute('aria-label', new RegExp(`${altroAnno}: 1 in tutto`));
    await expect(page.locator('#chartRicavi')).toHaveAttribute('aria-label', new RegExp(altroAnno));
    await expect(tabelle.first()).toHaveAttribute('open', '');
    await expect(tabelle.last()).not.toHaveAttribute('open', '');
    // La stampa tiene il formato del foglio
    for (const link of await page.locator('a[data-link-filtrato][target="_blank"]').all()) {
        const scelti = await filtri(link);
        expect(scelti.formato).toBeTruthy();
        expect([scelti.anno, scelti.search]).toEqual([altroAnno, vecchio.numero_tessera]);
    }

    const nome = `Vista ${Date.now()}`;
    await page.getByLabel('Nome della vista da salvare').fill(nome);
    await page.getByLabel('Nome della vista da salvare').press('Enter');
    await page.getByRole('link', { name: nome }).click();
    await expect(page.locator('#filtroAnno')).toHaveValue(altroAnno);
    await expect(page.locator('#filtroSearch')).toHaveValue(vecchio.numero_tessera!);
    await expect(page.locator('#countBadge')).toHaveText('1');
});

test('se la ricerca delle tessere non riesce si ricarica la pagina, ma non mentre si va altrove', async ({ page }) => {
    await loginAdmin(page);
    await page.goto('/tessere');
    const segna = () => page.evaluate(() => { (window as unknown as { segno: boolean }).segno = true; });
    const segno = () => page.evaluate(() => (window as unknown as { segno?: boolean }).segno === true);

    // Come fa Firefox: la navigazione comincia e la ricerca in corso fallisce
    await segna();
    let cadute = 0;
    await page.route('**/tessere?*ajax=1', async (r) => {
        await page.evaluate(() => window.dispatchEvent(new Event('beforeunload')));
        await r.abort();
        cadute++;
    });
    await page.locator('#filtroStato').selectOption('Sospesa');
    await expect.poll(() => cadute).toBe(1);
    await page.waitForTimeout(500);
    expect(await segno()).toBe(true);

    // Un errore vero invece ricarica la pagina con i filtri scelti
    await page.unroute('**/tessere?*ajax=1');
    await page.route('**/tessere?*ajax=1', (r) => r.fulfill({ status: 500, body: '' }));
    await page.locator('#filtroStato').selectOption('Attiva');
    await expect(page).toHaveURL(/stato=Attiva/);
    expect(await segno()).toBe(false);
});
